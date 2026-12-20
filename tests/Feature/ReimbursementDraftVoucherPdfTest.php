<?php

namespace Tests\Feature;

use App\Jobs\BuildDraftVoucherPdf;
use App\Jobs\BuildReimbursementVoucherPdf;
use App\Models\ReimbursementDraft;
use App\Models\ReimbursementDraftVoucherPdf;
use App\Models\ReimbursementWorkflow;
use App\Models\StoredAttachment;
use App\Models\User;
use App\Support\VoucherPdfMerger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\ReimbursementVoucherFixtures;
use Tests\TestCase;

class ReimbursementDraftVoucherPdfTest extends TestCase
{
    use RefreshDatabase, ReimbursementVoucherFixtures;

    private User $owner;

    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        Queue::fake([BuildDraftVoucherPdf::class, BuildReimbursementVoucherPdf::class]);
        config(['services.business_files.disk' => 'local']);
        $this->owner = User::factory()->create();
        $this->owner->roles()->attach($this->role('business', 'submit'));
        $this->approver = User::factory()->create();
        $this->approver->roles()->attach($this->role('admin', 'manage'));
        ReimbursementWorkflow::findOrFail(1)->update(['definition' => [
            'nodes' => [['name' => '审批', 'mode' => 'any', 'people' => [$this->approver->id]]],
            'cc' => [], 'triggers' => [],
        ]]);
        $this->actingAs($this->owner);
    }

    private function draft(array $items, array $source = []): array
    {
        return $this->postJson('/reimbursements/drafts', [
            'id' => (string) Str::uuid(), 'revision' => 0,
            'payload' => $source + [
                'title' => '出差', 'type' => '差旅交通', 'note' => '拜访', 'cc' => [],
                'items' => array_map(fn (array $item): array => $item + ['amount' => '5.00'], $items),
            ],
        ])->assertCreated()->json('draft');
    }

    private function prepare(array $draft, bool $retry = false): array
    {
        return $this->postJson($draft['voucher_pdfs_url'], ['revision' => $draft['revision'], 'retry_failed' => $retry])
            ->assertOk()->assertJsonPath('revision', $draft['revision'])->json('voucher_pdfs');
    }

    private function runPending(): void
    {
        foreach (ReimbursementDraftVoucherPdf::where('status', 'pending')->get() as $pdf) {
            app()->call([new BuildDraftVoucherPdf($pdf->id), 'handle']);
        }
    }

    private function save(array $draft, array $patch): array
    {
        return $this->putJson($draft['url'], [
            'revision' => $draft['revision'], 'payload' => $patch + ReimbursementDraft::findOrFail($draft['id'])->payload,
        ])->assertOk()->json('draft');
    }

    public function test_personal_draft_prepares_verified_mixed_documents_before_submission_and_keeps_originals(): void
    {
        $this->prepareDocuments();
        $disk = Storage::disk('local');
        $multi = $this->upload($disk->get('two.pdf'));
        $photo = $this->upload($disk->get('photo.jpg'), 'image/jpeg');
        $other = $this->upload($disk->get('transparent.png'), 'image/png');
        $draft = $this->draft([
            ['description' => '燃油费', 'attachments' => [$multi->id]],
            ['description' => '住宿费', 'attachments' => [$other->id]],
            ['description' => '手填', 'category' => '加油费', 'attachments' => [$photo->id]],
            ['description' => '交通费', 'attachments' => []],
        ]);
        $before = ReimbursementDraft::findOrFail($draft['id'])->getRawOriginal();
        $this->getJson('/reimbursements/drafts')->assertOk()->assertJsonMissingPath('records.data.0.voucher_pdfs_url');
        $this->getJson($draft['url'])->assertOk()->assertJsonPath('draft.voucher_pdfs_url', $draft['voucher_pdfs_url']);
        $this->get('/reimbursements/create?draft='.$draft['id'])->assertOk()->assertInertia(fn ($page) => $page
            ->where('draft.voucher_pdfs_url', $draft['voucher_pdfs_url']));
        Queue::assertNotPushed(BuildDraftVoucherPdf::class);
        DB::beginTransaction();
        $this->prepare($draft);
        DB::rollBack();
        Queue::assertNotPushed(BuildDraftVoucherPdf::class);
        $pending = $this->prepare($draft);
        $this->assertSame($pending, $this->prepare($draft));
        $this->assertSame(['加油费', '住宿费'], array_column($pending, 'category'));
        $this->assertSame([0, 2], $pending[0]['rows']);
        $this->assertSame([2, 1], array_column($pending, 'original_count'));
        $this->assertSame(['pending', 'pending'], array_column($pending, 'status'));
        $this->assertArrayNotHasKey('download_url', $pending[0]);
        Queue::assertPushed(BuildDraftVoucherPdf::class, 2);
        $this->runPending();
        $pdfs = $this->prepare($draft);
        $this->assertSame([3, 1], array_column($pdfs, 'page_count'));
        $this->assertStringNotContainsString('tmp-draft-vouchers', json_encode($pdfs));
        $fuel = ReimbursementDraftVoucherPdf::where('category', '加油费')->sole();
        $this->assertSame(0640, fileperms($disk->path($fuel->key())) & 0777);
        $this->assertTrue(Process::run(['pdfinfo', $disk->path($fuel->key())])->successful());
        $preview = $this->get($pdfs[0]['preview_url'])->assertOk()->assertHeader('content-type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertStreamedContent($disk->get($fuel->key()));
        $this->assertStringStartsWith('inline', $preview->headers->get('content-disposition'));
        $this->assertStringContainsString('no-store', $preview->headers->get('cache-control'));
        $download = $this->get($pdfs[0]['download_url'])->assertOk()->assertDownload()->assertStreamedContent($disk->get($fuel->key()));
        $this->assertStringContainsString(rawurlencode($pdfs[0]['name']), $download->headers->get('content-disposition'));
        $this->get($draft['payload']['items'][0]['attachments'][0]['url'])->assertOk()->assertStreamedContent($disk->get('two.pdf'));
        $this->assertSame($before, ReimbursementDraft::findOrFail($draft['id'])->getRawOriginal());
        $this->assertDatabaseCount('stored_attachments', 3);
        $this->assertDatabaseCount('reimbursement_versions', 0);
        $this->assertDatabaseCount('reimbursement_notices', 0);
        $this->assertDatabaseCount('reimbursement_voucher_pdfs', 0);
    }

    public function test_revisions_invalidate_old_links_and_only_changed_categories_rebuild(): void
    {
        $this->prepareDocuments();
        $disk = Storage::disk('local');
        $one = $this->upload($disk->get('two.pdf'));
        $two = $this->upload($disk->get('photo.jpg'), 'image/jpeg');
        $three = $this->upload($disk->get('transparent.png'), 'image/png');
        $rows = [
            ['description' => '汽油', 'attachments' => [$one->id, $two->id]],
            ['description' => '住宿费', 'attachments' => [$three->id]],
        ];
        $draft = $this->draft($rows);
        $this->prepare($draft);
        $this->runPending();
        $links = $this->prepare($draft);
        $old = ReimbursementDraftVoucherPdf::all()->keyBy('category');
        $draft = $this->save($draft, ['title' => '新版标题']);
        $this->getJson($links[0]['preview_url'])->assertConflict();
        $this->postJson($draft['voucher_pdfs_url'], ['revision' => 1])->assertConflict();
        $refreshed = $this->prepare($draft);
        $this->assertSame(['ready', 'ready'], array_column($refreshed, 'status'));
        $this->get($refreshed[0]['preview_url'])->assertOk();
        Queue::assertPushed(BuildDraftVoucherPdf::class, 2);
        $rows[0]['attachments'] = [$two->id, $one->id];
        $draft = $this->save($draft, ['items' => $rows]);
        $this->getJson(str_replace('revision=2', 'revision=3', $refreshed[0]['preview_url']))->assertNotFound();
        $this->assertSame(['pending', 'ready'], array_column($this->prepare($draft), 'status'));
        $disk->assertMissing($old['加油费']->key());
        $disk->assertExists($old['住宿费']->key());
        Queue::assertPushed(BuildDraftVoucherPdf::class, 3);
        $obsolete = ReimbursementDraftVoucherPdf::where('category', '加油费')->sole();
        $rows[0]['category'] = '住宿费';
        $draft = $this->save($draft, ['items' => $rows]);
        app()->call([new BuildDraftVoucherPdf($obsolete->id), 'handle']);
        $this->assertDatabaseMissing('reimbursement_draft_voucher_pdfs', ['id' => $obsolete->id]);
        $this->assertSame(['住宿费'], array_column($this->prepare($draft), 'category'));
        $this->runPending();
        $this->assertSame(4, $this->prepare($draft)[0]['page_count']);
        $draft = $this->save($draft, ['items' => []]);
        $this->assertSame([], $this->prepare($draft));
        $this->assertDatabaseCount('reimbursement_draft_voucher_pdfs', 0);
        $this->assertDatabaseCount('stored_attachments', 3);
    }

    public function test_owner_boundary_lost_roles_cross_draft_deletion_expiry_and_corruption(): void
    {
        $this->prepareDocuments();
        $disk = Storage::disk('local');
        $file = $this->upload($disk->get('two.pdf'));
        $draft = $this->draft([['description' => '住宿费', 'attachments' => [$file->id]]]);
        $other = $this->draft([]);
        $url = $draft['voucher_pdfs_url'];
        $this->postJson($url)->assertUnprocessable();
        $this->prepare($draft);
        $this->runPending();
        $ready = $this->prepare($draft)[0];
        $pdf = ReimbursementDraftVoucherPdf::sole();
        $this->getJson(str_replace($draft['id'], $other['id'], $ready['download_url']))->assertNotFound();
        foreach ([$this->approver, User::factory()->create()] as $outsider) {
            $this->actingAs($outsider)->postJson($url, ['revision' => 1])->assertForbidden();
            $this->getJson($ready['download_url'])->assertForbidden();
        }
        foreach (['cashier', 'timebook_operator'] as $roleName) {
            $role = $this->role($roleName, 'submit');
            $this->owner->roles()->attach($role);
            $this->actingAs($this->owner->fresh())->postJson($url, ['revision' => 1])->assertForbidden();
            $this->getJson($ready['preview_url'])->assertForbidden();
            $this->owner->roles()->detach($role);
        }
        $this->actingAs($this->owner->fresh());
        $disk->put($pdf->key(), str_repeat('x', $pdf->size));
        $this->getJson($ready['preview_url'])->assertUnprocessable();
        $disk->assertMissing($pdf->key());
        $this->prepare($draft);
        $this->runPending();
        $ready = $this->prepare($draft)[0];
        $this->travel(121)->minutes();
        $this->getJson($ready['preview_url'])->assertNotFound();
        $this->artisan('reimbursements:reconcile-batches')->assertSuccessful();
        $this->assertDatabaseCount('reimbursement_draft_voucher_pdfs', 0);
        $this->assertSame([], $disk->files(ReimbursementDraftVoucherPdf::DIRECTORY));
        $this->prepare($draft);
        $this->runPending();
        $ready = $this->prepare($draft)[0];
        $this->deleteJson($draft['url'], ['revision' => 1])->assertOk();
        $this->postJson($url, ['revision' => 1])->assertNotFound();
        $this->getJson($ready['preview_url'])->assertNotFound();
        $this->artisan('reimbursements:reconcile-batches')->assertSuccessful();
        $this->assertDatabaseCount('reimbursement_draft_voucher_pdfs', 0);
        $disk->assertExists(StoredAttachment::findOrFail($file->stored_attachment_id)->object_key);
    }

    public function test_invalid_or_unlinked_originals_fail_closed_without_blocking_other_groups_or_submission(): void
    {
        $this->prepareDocuments();
        $disk = Storage::disk('local');
        $good = $this->upload($disk->get('two.pdf'));
        $bad = $this->upload('invalid pdf');
        $draft = $this->draft([
            ['description' => '汽油', 'attachments' => [$good->id]],
            ['description' => '住宿费', 'attachments' => [$bad->id]],
        ]);
        $this->prepare($draft);
        $this->runPending();
        $result = $this->prepare($draft);
        $this->assertSame(['ready', 'failed'], array_column($result, 'status'));
        $this->assertArrayNotHasKey('preview_url', $result[1]);
        $this->get($draft['payload']['items'][1]['attachments'][0]['url'])->assertOk()->assertStreamedContent('invalid pdf');
        $this->assertSame(['ready', 'pending'], array_column($this->prepare($draft, true), 'status'));
        $good->forceFill(['draft_id' => null])->save();
        $this->assertSame('failed', $this->prepare($draft)[0]['status']);
        $this->getJson($result[0]['download_url'])->assertNotFound();
        $good->forceFill(['draft_id' => $draft['id']])->save();
        $this->prepare($draft);
        $this->runPending();
        $link = $this->prepare($draft)[0]['download_url'];
        $record = $this->postJson('/reimbursements', [
            ...ReimbursementDraft::findOrFail($draft['id'])->payload, 'manual_submission' => true,
            'submission_key' => (string) Str::uuid(), 'draft_id' => $draft['id'], 'draft_revision' => 1,
        ])->assertCreated()->json('record');
        $this->getJson($link)->assertConflict();
        $this->postJson($draft['voucher_pdfs_url'], ['revision' => 1])->assertConflict();
        Queue::assertPushed(BuildReimbursementVoucherPdf::class, 2);
        $this->artisan('reimbursements:reconcile-batches')->assertSuccessful();
        $this->assertDatabaseCount('reimbursement_draft_voucher_pdfs', 0);
        $this->assertDatabaseCount('reimbursement_voucher_pdfs', 2);
        $this->postJson($record['url'].'/withdraw')->assertOk();
        $withdrawal = ReimbursementDraft::whereNull('version_id')->sole();
        $reopened = $this->getJson('/reimbursements/drafts/'.$withdrawal->id)->assertOk()->json('draft');
        $this->prepare($reopened);
        $this->runPending();
        $this->assertSame(['ready', 'failed'], array_column($this->prepare($reopened), 'status'));
        $this->getJson($link)->assertConflict();
    }

    public function test_rejected_originals_can_be_reclassified_in_a_private_draft_until_the_source_changes(): void
    {
        $this->prepareDocuments();
        $upload = $this->upload(Storage::disk('local')->get('two.pdf'));
        $item = ['description' => '出差', 'amount' => '15.00', 'category' => '住宿费', 'attachments' => [$upload->id]];
        $record = $this->postJson('/reimbursements', [
            'title' => '项目', 'type' => '差旅交通', 'note' => '拜访', 'cc' => [], 'items' => [$item],
            'submission_key' => (string) Str::uuid(),
        ])->assertCreated()->json('record');
        $this->actingAs($this->approver)->postJson($record['url'].'/decision',
            ['node_index' => 0, 'decision' => 'reject', 'note' => '核对分类'])->assertOk();
        $this->actingAs($this->owner);
        $draft = $this->draft([['category' => '交通费'] + $item], ['reimbursement_id' => $record['reimbursement_id'], 'expected_version' => 1]);
        $this->assertSame('交通费', $this->prepare($draft)[0]['category']);
        $this->runPending();
        $link = $this->prepare($draft)[0]['preview_url'];
        $this->get($link)->assertOk();
        $this->assertDatabaseHas('reimbursement_voucher_pdfs', ['version_id' => $record['id'], 'category' => '住宿费']);
        $this->actingAs($this->approver)->getJson($link)->assertForbidden();
        $this->actingAs($this->owner);
        DB::table('reimbursements')->where('id', $record['reimbursement_id'])->update(['latest_version' => 2]);
        $this->getJson($link)->assertConflict();
        $this->postJson($draft['voucher_pdfs_url'], ['revision' => 1])->assertConflict();
    }

    public function test_pending_job_recovery_and_edits_during_conversion_cannot_publish_superseded_files(): void
    {
        $upload = $this->upload();
        $draft = $this->draft([['description' => '交通费', 'attachments' => [$upload->id]]]);
        $this->prepare($draft);
        $pdf = ReimbursementDraftVoucherPdf::sole();
        $this->travel(15)->minutes();
        $this->artisan('reimbursements:reconcile-batches')->assertSuccessful();
        Queue::assertPushed(BuildDraftVoucherPdf::class, 2);
        $this->mock(VoucherPdfMerger::class)->shouldReceive('merge')->once()
            ->andReturnUsing(function (array $files, \Closure $publish) use ($draft): array {
                $file = $files[0];
                $result = $publish(Storage::disk('local')->path($file->object_key), 1, $file->size, $file->sha256);
                $this->save($draft, ['items' => []]);

                return $result;
            });
        $this->runPending();
        $this->assertDatabaseMissing('reimbursement_draft_voucher_pdfs', ['id' => $pdf->id]);
        Storage::disk('local')->assertMissing($pdf->key());
        $this->assertDatabaseCount('stored_attachments', 1);
    }

    public function test_recognized_source_is_used_once_per_category_and_keeps_draft_review_state(): void
    {
        $upload = $this->upload();
        $upload->forceFill(['evidence_status' => 'attention', 'evidence_result' => ['items' => [
            ['id' => '1-1', 'description' => '现场补充', 'type' => '加油费'],
            ['id' => '1-2', 'description' => '现场补充', 'type' => '加油费'],
            ['id' => '1-3', 'description' => '现场补充', 'type' => '住宿费'],
        ]]])->save();
        $draft = $this->draft(array_map(fn (int $n): array => [
            'description' => '现场补充', 'evidence_source' => ['upload_id' => $upload->id, 'candidate_id' => '1-'.$n],
            'attachments' => [$upload->id],
        ], [1, 2, 3]));
        $pdfs = $this->prepare($draft);
        $this->assertSame(['加油费', '住宿费'], array_column($pdfs, 'category'));
        $this->assertSame([[0, 1], [2]], array_column($pdfs, 'rows'));
        $this->assertSame([1, 1], array_column($pdfs, 'original_count'));
        $this->assertSame('attention', $upload->fresh()->evidence_status);
    }
}
