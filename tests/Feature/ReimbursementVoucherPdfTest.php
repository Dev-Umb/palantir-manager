<?php

namespace Tests\Feature;

use App\Actions\ReimbursementService;
use App\Jobs\BuildReimbursementVoucherPdf;
use App\Models\ReimbursementUpload;
use App\Models\ReimbursementVersion;
use App\Models\ReimbursementVoucherPdf;
use App\Models\ReimbursementWorkflow;
use App\Models\Role;
use App\Models\StoredAttachment;
use App\Models\User;
use App\Support\BusinessFileStorage;
use App\Support\VoucherPdfMerger;
use Database\Seeders\ReimbursementVoucherPdfSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use RuntimeException;
use Tests\ReimbursementVoucherFixtures;
use Tests\TestCase;
use ZipArchive;

class ReimbursementVoucherPdfTest extends TestCase
{
    use RefreshDatabase, ReimbursementVoucherFixtures;

    private User $owner;

    private User $approver;

    private Role $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake([BuildReimbursementVoucherPdf::class]);
        config(['services.business_files.disk' => 'local']);
        $this->owner = User::factory()->create();
        $this->approver = User::factory()->create();
        $this->admin = $this->role('admin', 'manage');
        $this->approver->roles()->attach($this->admin);
        $this->owner->roles()->attach($this->role('business', 'submit'));
        ReimbursementWorkflow::findOrFail(1)->update(['definition' => [
            'nodes' => [['name' => '审批', 'mode' => 'any', 'people' => [$this->approver->id]]],
            'cc' => [], 'triggers' => [],
        ]]);
    }

    private function input(array $items): array
    {
        return [
            'submission_key' => (string) Str::uuid(), 'title' => '项目出差', 'type' => '差旅交通', 'note' => '出差费用',
            'items' => array_map(fn (array $item): array => $item + ['amount' => '1.20'], $items), 'cc' => [],
        ];
    }

    private function submit(array $input): array
    {
        return $this->actingAs($this->owner)->postJson('/reimbursements', $input)
            ->assertCreated()->assertJsonMissingPath('record.voucher_pdfs')->json('record');
    }

    public function test_only_committed_versions_enqueue_once_per_nonempty_category_and_replay_does_not_change_totals(): void
    {
        $first = $this->upload();
        $second = $this->upload();
        $third = $this->upload();
        $input = $this->input([
            ['description' => '汽油', 'attachments' => [$first->id]],
            ['description' => '汽油', 'category' => '住宿费', 'attachments' => [$second->id]],
            ['description' => '加油', 'attachments' => [$third->id]],
            ['description' => '铁路车票', 'attachments' => []],
        ]) + ['manual_submission' => true];

        DB::beginTransaction();
        app(ReimbursementService::class)->submit($this->owner, $input);
        Queue::assertNotPushed(BuildReimbursementVoucherPdf::class);
        DB::rollBack();
        Queue::assertNotPushed(BuildReimbursementVoucherPdf::class);
        $this->assertDatabaseCount('reimbursement_voucher_pdfs', 0);

        $record = $this->submit($input);
        $this->assertSame(480, $record['total_cents']);
        $this->assertSame($record['id'], $this->submit($input)['id']);
        $this->assertDatabaseCount('reimbursement_voucher_pdfs', 2);
        Queue::assertPushed(BuildReimbursementVoucherPdf::class, 2);
        $fuel = ReimbursementVoucherPdf::where('category', '加油费')->sole();
        $this->assertSame([0, 2], $fuel->item_indexes);
        $this->assertSame(2, $fuel->original_count);
        $this->assertSame('pending', $fuel->status);
        Queue::assertPushedOn('invoice-batches', BuildReimbursementVoucherPdf::class,
            fn (BuildReimbursementVoucherPdf $job): bool => $job->pdfId === $fuel->id && $job->connection === 'invoice_batches');
        $this->assertSame([1], ReimbursementVoucherPdf::where('category', '住宿费')->sole()->item_indexes);

        $this->actingAs($this->approver)->getJson($record['url'].'?approval=1')->assertOk()
            ->assertJsonCount(2, 'record.voucher_pdfs')->assertJsonMissingPath('record.voucher_pdfs.0.download_url')
            ->assertJsonPath('record.items.0.attachments.0.id', $first->id);
        $this->getJson($record['url'].'/voucher-pdfs/'.$fuel->id)->assertNotFound();
        $this->postJson($record['url'].'/decision', ['node_index' => 0, 'decision' => 'approve'])
            ->assertOk()->assertJsonPath('record.status', 'approved');
    }

    public function test_sources_are_unique_per_category_and_exact_recognition_hints_are_used_without_altering_items(): void
    {
        $upload = $this->upload();
        $upload->forceFill(['evidence_status' => 'reviewed', 'evidence_result' => ['items' => [
            ['id' => '1-1', 'description' => '95号', 'type' => '加油费'],
            ['id' => '1-2', 'description' => '汽油', 'type' => '加油费'],
            ['id' => '2-1', 'description' => '房费', 'type' => '住宿费'],
        ]]])->save();
        $line = fn (string $id, string $description): array => [
            'description' => $description, 'attachments' => [$upload->id],
            'evidence_source' => ['upload_id' => $upload->id, 'candidate_id' => $id],
        ];
        $record = $this->submit($this->input([$line('1-1', '95号'), $line('1-2', '汽油'), $line('2-1', '房费')]));
        $this->assertSame(360, $record['total_cents']);
        $this->assertSame('加油费', $record['items'][0]['recognized_expense']['type']);
        $this->assertArrayNotHasKey('recognized_expense', ReimbursementVersion::find($record['id'])->items[0]);
        $this->assertSame([0, 1], ReimbursementVoucherPdf::where('category', '加油费')->sole()->item_indexes);
        $this->assertSame([2], ReimbursementVoucherPdf::where('category', '住宿费')->sole()->item_indexes);
        $this->assertSame([1, 1], ReimbursementVoucherPdf::pluck('original_count')->all());
    }

    public function test_web_approval_detail_uses_the_same_vouchers_as_the_mini_program_and_retains_originals_and_legacy_access(): void
    {
        $this->withoutVite();
        $upload = $this->upload();
        $record = $this->submit($this->input([['description' => '房费', 'attachments' => [$upload->id]]]));
        $url = $record['url'];
        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('approval_ui', false)
            ->where('record.voucher_pdfs.0.status', 'pending')->where('record.voucher_pdfs_url', $url.'/voucher-pdfs')
            ->where('record.can_withdraw', true)->where('record.can_decide', false)
            ->where('record.items.0.attachments.0.id', $upload->id));
        $unassigned = User::factory()->create();
        $unassigned->roles()->attach($this->admin);
        $this->actingAs($unassigned)->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->where('approval_ui', true)->where('record.can_decide', false)
            ->where('record.voucher_pdfs.0.status', 'pending')->missing('record.voucher_pdfs.0.download_url')
            ->where('record.zip_url', $record['zip_url']));

        $this->actingAs($this->approver)->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->where('approval_ui', true)->where('record.can_decide', true)
            ->where('record.voucher_pdfs.0.status', 'pending')->where('record.voucher_pdfs.0.rows', [0])
            ->missing('record.voucher_pdfs.0.download_url'));
        $file = app(BusinessFileStorage::class)->storeBytes('test/ready.pdf', '%PDF-ready', '住宿费.pdf', 'application/pdf');
        ReimbursementVoucherPdf::sole()->forceFill(['stored_attachment_id' => $file->id, 'status' => 'ready', 'page_count' => 2])->save();
        $mini = $this->getJson($url.'?approval=1')->assertOk()->json('record');
        $this->get($url, ['X-Inertia' => 'true', 'X-Inertia-Version' => Inertia::getVersion()])->assertOk()
            ->assertJsonPath('component', 'Reimbursements/Show')
            ->assertJsonPath('props.record.voucher_pdfs', $mini['voucher_pdfs'])
            ->assertJsonPath('props.record.voucher_pdfs_url', $mini['voucher_pdfs_url'])
            ->assertJsonMissingPath('props.record.voucher_pdfs.0.object_key');
        $this->postJson($url.'/decision', ['node_index' => 0, 'decision' => 'approve'])->assertOk();
        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('record.can_decide', false)
            ->where('record.voucher_pdfs.0.status', 'ready')->where('record.voucher_pdfs.0.page_count', 2)
            ->where('record.items.0.attachments.0.id', $upload->id));
        $this->actingAs($this->owner)->getJson($url.'?vouchers=1')->assertOk()
            ->assertJsonPath('record.status', 'approved')->assertJsonPath('record.voucher_pdfs', $mini['voucher_pdfs'])
            ->assertJsonPath('record.can_decide', false)->assertJsonPath('record.can_withdraw', false);
        $this->approver->roles()->attach($this->role('cashier', 'manage'));
        $this->actingAs($this->approver->fresh())->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->where('approval_view', true)->missing('record.voucher_pdfs')->where('record.items.0.attachments.0.id', $upload->id));
        $this->getJson($mini['voucher_pdfs_url'])->assertForbidden();
        $this->get($mini['voucher_pdfs'][0]['download_url'])->assertForbidden();
    }

    public function test_owner_assigned_admin_and_authorized_web_readers_can_open_the_same_pdf_without_changing_decision_rights(): void
    {
        $this->withoutVite();
        $cc = User::factory()->create();
        $cc->roles()->attach($this->owner->roles()->firstOrFail());
        $input = $this->input([['description' => '住宿费', 'attachments' => [$this->upload()->id]]]);
        $input['cc'] = [$cc->id];
        $record = $this->submit($input);
        $pdf = ReimbursementVoucherPdf::sole();
        $file = app(BusinessFileStorage::class)->storeBytes('test/output.pdf', '%PDF-merged', '住宿费.pdf', 'application/pdf');
        $pdf->forceFill(['stored_attachment_id' => $file->id, 'status' => 'ready', 'page_count' => 2])->save();
        $status = $record['url'].'/voucher-pdfs';
        $url = $status.'/'.$pdf->id;
        $original = $record['items'][0]['attachments'][0]['download_url'];
        $this->getJson($record['url'])->assertOk()->assertJsonMissingPath('record.voucher_pdfs');
        $this->getJson($record['url'].'?vouchers=1')->assertOk()
            ->assertJsonPath('record.voucher_pdfs_url', $status)->assertJsonPath('record.voucher_pdfs.0.download_url', $url)
            ->assertJsonPath('record.voucher_pdfs.0.preview_url', $url.'?inline=1')->assertJsonPath('record.can_decide', false)
            ->assertJsonMissingPath('record.voucher_pdfs.0.object_key')->assertDontSee('test/output.pdf', false);
        $this->getJson($status)->assertOk()->assertJsonPath('voucher_pdfs.0.page_count', 2);
        $this->get($url)->assertOk()->assertStreamedContent('%PDF-merged');
        $this->get($url.'?inline=1')->assertOk()->assertStreamedContent('%PDF-merged');
        $this->get($original)->assertOk()->assertStreamedContent('%PDF-test');
        $this->postJson($record['url'].'/decision', ['node_index' => 0, 'decision' => 'approve'])->assertForbidden();
        $manager = User::factory()->create();
        $manager->roles()->attach($this->admin);
        foreach ([$cc, $manager] as $reader) {
            $this->actingAs($reader)->get($record['url'])->assertOk()->assertInertia(fn ($page) => $page
                ->where('approval_ui', $reader->is($manager))->where('record.can_decide', false)
                ->where('record.can_withdraw', false)->where('record.can_resubmit', false)
                ->where('record.voucher_pdfs_url', $status)->where('record.voucher_pdfs.0.page_count', 2)
                ->where('record.voucher_pdfs.0.preview_url', $url.'?inline=1')->where('record.voucher_pdfs.0.download_url', $url)
                ->where('record.items.0.attachments.0.download_url', $original)->where('record.zip_url', $record['zip_url']));
            $this->getJson($record['url'].'?vouchers=1&approval=1')->assertOk()
                ->assertJsonMissingPath('record.voucher_pdfs')->assertJsonMissingPath('record.voucher_pdfs_url');
            $this->getJson($status)->assertOk()->assertJsonPath('voucher_pdfs.0.download_url', $url)
                ->assertJsonMissingPath('voucher_pdfs.0.object_key');
            $this->get($url.'?inline=1')->assertOk()->assertStreamedContent('%PDF-merged');
            $this->get($url)->assertOk()->assertStreamedContent('%PDF-merged');
            $this->get($original)->assertOk()->assertStreamedContent('%PDF-test');
            $this->postJson($record['url'].'/decision', ['node_index' => 0, 'decision' => 'approve'])->assertForbidden();
            $this->postJson($record['url'].'/withdraw')->assertForbidden();
        }

        $this->actingAs($this->approver)->getJson('/reimbursements/approvals')->assertOk()
            ->assertJsonMissingPath('records.data.0.voucher_pdfs');
        $this->getJson($record['url'])->assertOk()->assertJsonMissingPath('record.voucher_pdfs');
        $this->getJson($record['url'].'?approval=1')->assertOk()
            ->assertJsonPath('record.voucher_pdfs_url', $status)
            ->assertJsonPath('record.voucher_pdfs.0.name', 'BX-'.$record['reimbursement_id'].'-V1-住宿费.pdf')
            ->assertJsonPath('record.voucher_pdfs.0.preview_url', $url.'?inline=1')
            ->assertJsonPath('record.voucher_pdfs.0.download_url', $url);
        $this->getJson($status)->assertOk()->assertJsonPath('version_id', $record['id'])->assertJsonPath('voucher_pdfs.0.page_count', 2)
            ->assertJsonMissingPath('voucher_pdfs.0.stored_attachment_id')->assertDontSee('test/output.pdf', false);
        foreach (['?inline=1' => 'inline', '' => 'attachment'] as $query => $disposition) {
            $response = $this->get($url.$query)->assertOk()->assertHeader('Content-Type', 'application/pdf')
                ->assertHeader('X-Content-Type-Options', 'nosniff')->assertStreamedContent('%PDF-merged');
            $this->assertStringStartsWith($disposition, $response->headers->get('Content-Disposition'));
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
        Storage::disk('local')->put('test/output.pdf', '%PDF-tamper');
        $this->getJson($url)->assertUnprocessable();
        $this->get($original)->assertOk()->assertStreamedContent('%PDF-test');
        $this->approver->roles()->detach($this->admin);
        $this->actingAs($this->approver->fresh())->getJson($status)->assertForbidden();
        $this->getJson($url)->assertForbidden();
        $this->get($original)->assertOk();
    }

    public function test_web_cc_access_follows_the_grant_for_each_version_and_stops_on_revocation(): void
    {
        $this->withoutVite();
        $finance = User::factory()->create();
        $finance->roles()->attach(Role::firstOrCreate(['name' => 'finance'], ['label' => '财务']));
        $onRejection = User::factory()->create();
        $workflow = ReimbursementWorkflow::findOrFail(1);
        $workflow->update(['definition' => [...$workflow->definition, 'cc' => [$onRejection->id], 'triggers' => ['rejected']]]);
        $input = $this->input([['description' => '住宿', 'attachments' => [$this->upload()->id]]]);
        $first = $this->submit($input);
        $status = $first['url'].'/voucher-pdfs';
        $pdf = ReimbursementVoucherPdf::sole();
        $url = $status.'/'.$pdf->id;
        $this->actingAs($finance)->get($first['url'], ['X-Inertia' => 'true', 'X-Inertia-Version' => Inertia::getVersion()])
            ->assertOk()->assertJsonPath('props.record.voucher_pdfs_url', $status)
            ->assertJsonPath('props.record.voucher_pdfs.0.status', 'pending')->assertJsonPath('props.record.can_decide', false);
        $this->actingAs($onRejection)->getJson($status)->assertForbidden();
        $this->get($url.'?inline=1')->assertForbidden();

        $this->actingAs($this->approver)->postJson($first['url'].'/decision',
            ['node_index' => 0, 'decision' => 'reject', 'note' => '补充凭证'])->assertOk();
        $second = $this->submit([...$input, 'submission_key' => (string) Str::uuid(),
            'reimbursement_id' => $first['reimbursement_id'], 'expected_version' => 1]);
        $secondStatus = $second['url'].'/voucher-pdfs';
        $file = app(BusinessFileStorage::class)->storeBytes('test/history.pdf', '%PDF-history', '住宿费.pdf', 'application/pdf');
        $pdf->forceFill(['stored_attachment_id' => $file->id, 'status' => 'ready', 'page_count' => 1])->save();

        $this->actingAs($finance)->getJson($secondStatus)->assertOk();
        $this->get($secondStatus.'/'.$pdf->id)->assertNotFound();
        $this->actingAs($onRejection)->get($first['url'])->assertOk()->assertInertia(fn ($page) => $page
            ->where('record.status', 'rejected')->where('record.voucher_pdfs.0.download_url', $url));
        $this->get($url)->assertOk()->assertStreamedContent('%PDF-history');
        $this->getJson($secondStatus)->assertForbidden();
        $this->get($secondStatus.'/'.$pdf->id)->assertForbidden();

        DB::table('reimbursement_access')->where('user_id', $onRejection->id)->where('version_id', $first['id'])->where('kind', 'cc')->delete();
        $this->getJson($status)->assertForbidden();
        $this->get($url.'?inline=1')->assertForbidden();
        $this->get($url)->assertForbidden();
        $this->actingAs($finance)->get($url)->assertOk()->assertStreamedContent('%PDF-history');
        $finance->roles()->attach(Role::firstOrCreate(['name' => 'timebook_operator'], ['label' => '计工']));
        $this->actingAs($finance->fresh())->getJson($status)->assertForbidden();
        $this->get($url)->assertForbidden();
    }

    public function test_only_eligible_readers_can_access_vouchers_even_when_originals_or_a_cc_grant_exist(): void
    {
        $this->withoutVite();
        $viewer = User::factory()->create();
        $viewer->roles()->attach($this->role('reporting', 'manage'));
        $cashier = User::factory()->create();
        $cashier->roles()->attach($this->role('cashier', 'manage'));
        $record = $this->submit($this->input([['description' => '加油', 'attachments' => [$this->upload()->id]]]));
        $status = $record['url'].'/voucher-pdfs';
        $url = $status.'/'.ReimbursementVoucherPdf::sole()->id;
        $this->actingAs($this->approver)->postJson($record['url'].'/decision', ['node_index' => 0, 'decision' => 'approve'])->assertOk();
        $this->assertDatabaseHas('reimbursement_access', ['user_id' => $cashier->id, 'version_id' => $record['id'], 'kind' => 'cc']);
        foreach ([$viewer, $cashier] as $reader) {
            $this->actingAs($reader)->get($record['url'])->assertOk()->assertInertia(fn ($page) => $page
                ->missing('record.voucher_pdfs')->missing('record.voucher_pdfs_url')->where('record.zip_url', $record['zip_url']));
            $this->get($record['items'][0]['attachments'][0]['download_url'])->assertOk();
            $this->getJson($status)->assertForbidden();
            $this->get($url)->assertForbidden();
        }

        $manager = User::factory()->create();
        $manager->roles()->attach($this->admin);
        $this->actingAs($manager)->getJson($status)->assertOk();
        $this->admin->permissions()->detach();
        $this->actingAs($manager->fresh())->get($record['url'])->assertForbidden();
        $this->getJson($status)->assertForbidden();
        $this->get($url)->assertForbidden();
        $this->actingAs($this->approver->fresh())->getJson($status)->assertOk();
    }

    public function test_owner_access_stops_if_the_version_is_no_longer_visible_or_the_role_is_restricted(): void
    {
        $record = $this->submit($this->input([['description' => '加油', 'attachments' => [$this->upload()->id]]]));
        $status = $record['url'].'/voucher-pdfs';
        $file = $status.'/'.ReimbursementVoucherPdf::sole()->id;
        $this->owner->roles()->attach($this->role('cashier', 'view'));
        $this->actingAs($this->owner->fresh())->getJson($record['url'].'?vouchers=1')->assertOk()
            ->assertJsonMissingPath('record.voucher_pdfs');
        $this->getJson($status)->assertForbidden();
        $this->get($file)->assertForbidden();
        $this->owner->roles()->detach(Role::where('name', 'cashier')->sole());
        DB::table('reimbursement_access')->where('user_id', $this->owner->id)->where('version_id', $record['id'])->delete();
        $this->actingAs($this->owner->fresh())->getJson($status)->assertForbidden();
        $this->get($file)->assertForbidden();
        $this->actingAs($this->approver)->getJson($status)->assertOk();
    }

    public function test_incomplete_publication_has_no_preview_or_download_even_if_marked_ready(): void
    {
        $source = $this->upload();
        $record = $this->submit($this->input([['description' => '发票', 'attachments' => [$source->id]]]));
        $pdf = ReimbursementVoucherPdf::sole();
        $status = $record['url'].'/voucher-pdfs';
        $image = app(BusinessFileStorage::class)->storeBytes('test/image.jpg', 'image', '不是合并件.jpg', 'image/jpeg');
        $this->actingAs($this->approver);
        foreach ([null, $image->id] as $attachment) {
            $pdf->forceFill(['status' => 'ready', 'page_count' => 1, 'stored_attachment_id' => $attachment])->save();
            $this->getJson($status)->assertOk()->assertJsonPath('voucher_pdfs.0.status', 'failed')
                ->assertJsonMissingPath('voucher_pdfs.0.preview_url')->assertJsonMissingPath('voucher_pdfs.0.download_url');
            $this->get($status.'/'.$pdf->id)->assertNotFound();
        }
        $this->get($record['items'][0]['attachments'][0]['download_url'])->assertOk()->assertStreamedContent('%PDF-test');
    }

    public function test_withdrawal_and_resubmission_do_not_mix_versions_or_serve_another_versions_pdf(): void
    {
        $first = $this->submit($this->input([['description' => '柴油', 'attachments' => [$this->upload()->id]]]));
        $this->postJson($first['url'].'/withdraw')->assertOk();
        $second = $this->submit($this->input([['description' => '房费', 'attachments' => [$this->upload()->id]]]) + [
            'reimbursement_id' => $first['reimbursement_id'], 'expected_version' => 1,
        ]);
        $this->assertSame(2, $second['number']);
        $file = app(BusinessFileStorage::class)->storeBytes('old.pdf', '%PDF-first', 'V1.pdf', 'application/pdf');
        $old = ReimbursementVoucherPdf::where('version_id', $first['id'])->sole();
        $old->forceFill(['stored_attachment_id' => $file->id, 'status' => 'ready', 'page_count' => 1])->save();
        $this->getJson($first['url'].'?vouchers=1')->assertOk()->assertJsonPath('record.status', 'withdrawn')
            ->assertJsonPath('record.voucher_pdfs.0.category', '加油费')->assertJsonPath('record.voucher_pdfs.0.status', 'ready');
        $this->get($first['url'].'/voucher-pdfs/'.$old->id)->assertOk()->assertStreamedContent('%PDF-first');
        $this->get($second['url'].'/voucher-pdfs/'.$old->id)->assertNotFound();
        $this->actingAs($this->approver)->getJson($second['url'].'/voucher-pdfs')->assertJsonCount(1, 'voucher_pdfs')
            ->assertJsonPath('voucher_pdfs.0.category', '住宿费')->assertJsonPath('voucher_pdfs.0.status', 'pending');
        $this->get($second['url'].'/voucher-pdfs/'.$old->id)->assertNotFound();
        $this->get($first['url'].'/voucher-pdfs/'.$old->id)->assertOk()->assertStreamedContent('%PDF-first');
        Queue::assertPushed(BuildReimbursementVoucherPdf::class, 2);
    }

    public function test_stalled_dispatch_is_recovered_only_if_a_pending_record_has_no_job(): void
    {
        $missing = ReimbursementVoucherPdf::factory()->create(['updated_at' => now()->subHour()]);
        $queued = ReimbursementVoucherPdf::factory()->create(['updated_at' => now()->subHour()]);
        ReimbursementVoucherPdf::factory()->create();
        ReimbursementVoucherPdf::factory()->create(['status' => 'failed', 'updated_at' => now()->subHour()]);
        DB::table('jobs')->insert([
            'queue' => 'invoice-batches', 'payload' => json_encode(['id' => $queued->id]),
            'attempts' => 0, 'available_at' => time(), 'created_at' => time(),
        ]);
        $this->artisan('reimbursements:reconcile-batches')->assertSuccessful();
        Queue::assertPushed(BuildReimbursementVoucherPdf::class, 1);
        Queue::assertPushed(BuildReimbursementVoucherPdf::class, fn ($job) => $job->pdfId === $missing->id);
    }

    public function test_demo_seeding_is_opt_in_and_old_records_do_not_generate_files_on_read(): void
    {
        $row = ['description' => '住宿', 'attachments' => [['id' => (string) Str::uuid()]]];
        $demo = ReimbursementVersion::factory()->create(['title' => ReimbursementVoucherPdfSeeder::PREFIX.'差旅', 'items' => [$row]]);
        $another = ReimbursementVersion::factory()->create(['title' => ReimbursementVoucherPdfSeeder::PREFIX.'住宿', 'items' => [$row]]);
        $old = ReimbursementVersion::factory()->create(['items' => [$row]]);
        foreach ([$demo, $old] as $version) {
            DB::table('reimbursement_access')->insert(['version_id' => $version->id, 'user_id' => $this->approver->id, 'kind' => 'approver']);
        }
        $this->actingAs($this->approver)->getJson('/reimbursements/versions/'.$old->id.'/voucher-pdfs')
            ->assertOk()->assertJsonCount(0, 'voucher_pdfs');
        Queue::assertNotPushed(BuildReimbursementVoucherPdf::class);
        $this->seed(ReimbursementVoucherPdfSeeder::class);
        $this->seed(ReimbursementVoucherPdfSeeder::class);
        $this->assertSame([$demo->id, $another->id], ReimbursementVoucherPdf::orderBy('version_id')->pluck('version_id')->all());
        Queue::assertPushed(BuildReimbursementVoucherPdf::class, 2);
    }

    public function test_unverified_sources_and_exhausted_retries_never_publish_partial_files_or_change_approval(): void
    {
        $this->useTemporaryWorkspace();
        $corrupt = $this->upload();
        $unavailable = $this->upload();
        $record = $this->submit($this->input([
            ['description' => '加油', 'attachments' => [$this->upload()->id, $corrupt->id]],
            ['description' => '住宿', 'attachments' => [$unavailable->id]],
        ]));
        $fuel = ReimbursementVoucherPdf::where('category', '加油费')->sole();
        $hotel = ReimbursementVoucherPdf::where('category', '住宿费')->sole();
        $disk = Storage::disk('local');
        $disk->put(StoredAttachment::find($corrupt->stored_attachment_id)->object_key, '%PDF-edit');
        $disk->delete(StoredAttachment::find($unavailable->stored_attachment_id)->object_key);
        $merger = app(VoucherPdfMerger::class);
        (new BuildReimbursementVoucherPdf($fuel->id))->handle($merger);
        $this->assertSame('failed', $fuel->fresh()->status);
        $job = new BuildReimbursementVoucherPdf($hotel->id);
        try {
            $job->handle($merger);
            $this->fail('A storage error should be retried.');
        } catch (RuntimeException $exception) {
            $this->assertSame('pending', $hotel->fresh()->status);
            $disk->put(ReimbursementVoucherPdf::storageKey($hotel->id), 'unfinished output');
            $job->failed($exception);
        }
        $this->assertSame('failed', $hotel->fresh()->status);
        $this->assertSame([], $disk->allFiles('reimbursement-vouchers'));
        $this->actingAs($this->approver)->getJson($record['url'].'/voucher-pdfs')->assertOk()
            ->assertJsonMissingPath('voucher_pdfs.0.preview_url')->assertJsonMissingPath('voucher_pdfs.1.download_url');
        $this->getJson($record['url'].'/voucher-pdfs/'.$fuel->id)->assertNotFound();
        $this->postJson($record['url'].'/decision', ['node_index' => 0, 'decision' => 'reject', 'note' => '核对原件'])
            ->assertOk()->assertJsonPath('record.status', 'rejected');
    }

    public function test_rejected_backfill_is_previewable_repeatable_and_only_fills_missing_categories_in_each_snapshot(): void
    {
        $this->prepareDocuments();
        $disk = Storage::disk('local');
        $fuel = $this->upload($disk->get('two.pdf'));
        $hotel = $this->upload($disk->get('photo.jpg'), 'image/jpeg');
        $record = $this->submit($this->input([
            ['description' => '燃油费', 'attachments' => [$fuel->id]],
            ['description' => '住宿费', 'attachments' => [$hotel->id]],
        ]));
        $version = ReimbursementVersion::findOrFail($record['id']);
        $this->actingAs($this->approver)->postJson($record['url'].'/decision',
            ['node_index' => 0, 'decision' => 'reject', 'note' => '请核对'])
            ->assertOk()->assertJsonPath('record.status', 'rejected');
        $version->refresh();
        $kept = ReimbursementVoucherPdf::where('category', '住宿费')->firstOrFail();
        ReimbursementVoucherPdf::where('category', '加油费')->delete();
        foreach (['pending', 'approved', 'withdrawn'] as $status) {
            ReimbursementVersion::factory()->create(['status' => $status, 'items' => $version->items]);
        }
        $second = ReimbursementVersion::factory()->create(['status' => 'rejected', 'items' => [
            ['description' => '交通费', 'attachments' => []],
            ['description' => '住宿费', 'attachments' => [['id' => (string) Str::uuid()]]],
        ]]);
        $before = $version->getRawOriginal();
        $notices = DB::table('reimbursement_notices')->count();
        Queue::fake([BuildReimbursementVoucherPdf::class]);
        $command = 'reimbursements:backfill-rejected-vouchers';
        $this->artisan($command)->expectsOutput('dry-run rejected=2 affected=2 missing=2')->assertSuccessful();
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('reimbursement_voucher_pdfs', 1);
        $this->artisan($command, ['--apply' => true])->expectsOutput('applied rejected=2 affected=2 missing=2')->assertSuccessful();
        $this->artisan($command, ['--apply' => true])->expectsOutput('applied rejected=2 affected=0 missing=0')->assertSuccessful();
        Queue::assertPushed(BuildReimbursementVoucherPdf::class, 2);
        $this->assertDatabaseCount('reimbursement_voucher_pdfs', 3);
        $this->assertSame($kept->getRawOriginal(), $kept->fresh()->getRawOriginal());
        $this->assertSame([1], ReimbursementVoucherPdf::where('version_id', $second->id)->sole()->item_indexes);
        $pdf = ReimbursementVoucherPdf::where('version_id', $version->id)->where('category', '加油费')->sole();
        app()->call([new BuildReimbursementVoucherPdf($pdf->id), 'handle']);
        foreach ([$this->owner, $this->approver] as $user) {
            $this->actingAs($user)->get($record['url'].'/voucher-pdfs/'.$pdf->id)->assertOk()->assertStreamedContent($disk->get('two.pdf'));
        }
        $this->assertSame($before, $version->fresh()->getRawOriginal());
        $this->assertDatabaseCount('reimbursement_notices', $notices);
    }

    public function test_rejecting_a_legacy_pending_version_prepares_its_missing_vouchers(): void
    {
        $upload = $this->upload();
        $record = $this->submit($this->input([['description' => '汽油', 'attachments' => [$upload->id]]]));
        ReimbursementVoucherPdf::where('version_id', $record['id'])->delete();
        Queue::fake([BuildReimbursementVoucherPdf::class]);
        $this->actingAs($this->approver)->postJson($record['url'].'/decision',
            ['node_index' => 0, 'decision' => 'reject', 'note' => '核对'])
            ->assertOk()->assertJsonPath('record.status', 'rejected');
        Queue::assertPushed(BuildReimbursementVoucherPdf::class, 1);
        $this->assertDatabaseHas('reimbursement_voucher_pdfs', ['version_id' => $record['id'], 'category' => '加油费']);
    }

    public function test_form_merge_conflicts_preserve_visible_fields_and_retry_only_once_without_changing_originals(): void
    {
        $this->prepareDocuments();
        $disk = Storage::disk('local');
        $disk->makeDirectory('mixed');
        $form = $this->voucherWithForm('0 0 1');
        $disk->put('mixed/0.pdf', $disk->get('two.pdf'));
        $disk->put('mixed/1.pdf', $form);
        $disk->put('mixed/2.pdf', $this->voucherWithForm('1 0 0'));
        $proof = Process::path($disk->path('mixed'))->run(['python3', '-B', '-c', <<<'PYTHON'
from pathlib import Path
from tempfile import TemporaryDirectory
from unittest.mock import patch
import os, sys
from PIL import Image
sys.path.insert(0, sys.argv[1])
import merge_reimbursement_vouchers as merger

poppler = merger.poppler
calls = 0
def conflicting_forms(*args):
    global calls
    if args[0] == 'pdfunite':
        calls += 1
    if calls == 1 and args[0] == 'pdfinfo' and str(args[-1]).startswith('part-'):
        raise ValueError('Invalid PDF')
    return poppler(*args)

with patch.object(merger, 'poppler', conflicting_forms):
    assert merger.merge([Path(f'{i}.pdf') for i in range(3)]) == 4
assert calls == 2
poppler('pdftoppm', '-scale-to', '80', '-png', 'merged.pdf', 'page')
for i, expected in enumerate([(255,0,0), (0,128,0), (0,0,255), (255,0,0)], 1):
    with Image.open(f'page-{i}.png') as image:
        assert image.size == (80, 50)
        assert all(abs(a-b) < 8 for a,b in zip(image.getpixel((40,25)), expected))

original = Path('1.pdf').read_bytes()
root = Path.cwd()
for count in (1, 2):
    with TemporaryDirectory() as tmp:
        os.chdir(tmp)
        paths = [Path(f'{i}.pdf') for i in range(count)]
        for path in paths:
            path.write_bytes(original)
        attempts = []
        def always_fails(*args):
            if args[0] == 'pdfunite':
                attempts.append(args[0])
                raise ValueError('Invalid PDF')
            return poppler(*args)
        with patch.object(merger, 'poppler', always_fails):
            if count == 1:
                assert merger.merge(paths) == 1
                assert Path('merged.pdf').read_bytes() == original and not attempts
            else:
                try:
                    merger.merge(paths)
                    raise AssertionError('Unexpected partial output')
                except ValueError:
                    assert len(attempts) == 2 and not Path('merged.pdf').exists()
        os.chdir(root)
PYTHON, base_path('scripts')]);

        $this->assertTrue($proof->successful(), $proof->errorOutput());
        $this->assertSame($form, $disk->get('mixed/1.pdf'));
        $this->assertSame($disk->get('two.pdf'), $disk->get('mixed/0.pdf'));
    }

    public function test_reconstructed_ticket_indexes_require_identical_text_and_rendering_and_clean_output(): void
    {
        $this->prepareDocuments();
        $disk = Storage::disk('local');
        $disk->makeDirectory('tickets');
        foreach (['1 0 0', '0 1 0', '0 0 1'] as $id => $color) {
            $disk->put("tickets/$id.pdf", $this->voucherWithForm($color));
        }
        $proof = Process::path($disk->path('tickets'))->run(['python3', '-B', '-c', <<<'PYTHON'
from pathlib import Path
from unittest.mock import patch
from subprocess import run
import sys
sys.path.insert(0, sys.argv[1])
import merge_reimbursement_vouchers as merger

paths = [Path(f'{i}.pdf') for i in range(3)]
originals = [p.read_bytes() for p in paths]
diagnostics = (b'Syntax Error: Invalid XRef entry 4\n'
               b'Internal Error: xref num 4 not found but needed, try to reconstruct\n'
               b'Syntax Error: Invalid XRef entry 4\nSyntax Error: Invalid XRef entry 30\n')

# Inject only the source diagnostics. Use real Poppler for rebuilding, text and page comparisons.
def ticket(args, **kwargs):
    result = run(args, **kwargs)
    if any(arg in paths for arg in args):
        result.stderr += diagnostics
        if fault == 'mixed':
            result.stderr += b'Syntax Error: Missing page\n'
        if fault == 'nonzero':
            result.returncode = 1
        if args[0] == 'pdfinfo' and fault == 'encrypted':
            result.stdout = b'Pages: 1\nEncrypted: yes\nForm: AcroForm\n'
        if args[0] == 'pdfinfo' and fault == 'multipage':
            result.stdout = b'Pages: 2\nEncrypted: no\nForm: AcroForm\n'
    if any(str(arg).startswith('part-') for arg in args):
        if args[0] == 'pdfinfo' and fault == 'invalid copy':
            result.stderr += diagnostics
        if args[0] == fault:
            result.stdout += b'changed'
    return result

for fault in ['mixed', 'nonzero', 'encrypted', 'multipage', 'invalid copy', 'pdftotext', 'pdftoppm', None]:
    with patch.object(merger.subprocess, 'run', ticket):
        try:
            pages = merger.merge(paths)
        except ValueError:
            assert fault and not Path('merged.pdf').exists()
        else:
            assert not fault and pages == 3
    if fault:
        for copy in Path().glob('part-*.pdf'):
            copy.unlink()
    assert [p.read_bytes() for p in paths] == originals

for i, path in enumerate(paths, 1):
    render = ('pdftoppm', '-singlefile', '-scale-to', '200')
    assert merger.poppler(*render, path) == merger.poppler(*render, '-f', str(i), '-l', str(i), 'merged.pdf')

Path('merged.pdf').unlink()
Path('part-0-0.pdf').unlink()
paths[1].unlink()
paths[2].unlink()
paths = paths[:1]
with patch.object(merger.subprocess, 'run', ticket):
    assert merger.merge(paths) == 1
assert Path('merged.pdf').read_bytes() == originals[0]
Path('merged.pdf').unlink()
Path('part-0-0.pdf').unlink()

# Check page offsets and the neighbouring two-page PDF independently.
paths[0].rename('1.pdf')
paths = [Path('1.pdf')]
Path('0.pdf').write_bytes(Path('../two.pdf').read_bytes())
with patch.object(merger.subprocess, 'run', ticket):
    assert merger.merge([Path('0.pdf'), *paths]) == 3
assert merger.poppler(*render, '1.pdf') == merger.poppler(*render, '-f', '3', '-l', '3', 'merged.pdf')
PYTHON, base_path('scripts')]);

        $this->assertTrue($proof->successful(), $proof->errorOutput());
    }

    private function voucherWithForm(string $color): string
    {
        $appearance = "$color rg 0 0 60 30 re f\n";
        $label = "BT /Helv 6 Tf 2 2 Td (Ticket) Tj ET\n";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R /AcroForm 4 0 R >>',
            '<< /Type /Pages /Count 1 /Kids [3 0 R] >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 80 50] /Resources << /Font << /Helv 7 0 R >> >> /Contents 8 0 R /Annots [5 0 R] >>',
            '<< /Fields [5 0 R] /DR << /Font << /Helv 7 0 R >> >> /DA (/Helv 12 Tf 0 g) >>',
            '<< /Type /Annot /Subtype /Widget /FT /Tx /Rect [10 10 70 40] /F 0 /T (Receipt) /V (42) /AP << /N 6 0 R >> /P 3 0 R >>',
            '<< /Type /XObject /Subtype /Form /BBox [0 0 60 30] /Resources << >> /Length '.strlen($appearance)." >>\nstream\n".$appearance.'endstream',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Length '.strlen($label)." >>\nstream\n".$label.'endstream',
        ];
        $pdf = "%PDF-1.4\n";
        $xref = "0000000000 65535 f \n";
        foreach ($objects as $index => $body) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($index + 1)." 0 obj\n".$body."\nendobj\n";
        }

        return $pdf."xref\n0 9\n".$xref."trailer\n<< /Size 9 /Root 1 0 R >>\nstartxref\n".strlen($pdf)."\n%%EOF\n";
    }

    public function test_five_hundred_originals_are_merged_in_bounded_groups_without_losing_pages(): void
    {
        $this->prepareDocuments();
        $disk = Storage::disk('local');
        $twoPages = $disk->get('two.pdf');
        $items = [];
        for ($i = 0; $i < 500; $i++) {
            $source = $i === 48 ? $this->upload($disk->get('photo.jpg'), 'image/jpeg') : $this->upload($twoPages);
            $items[] = ['description' => '住宿费', 'attachments' => [$source->id]];
        }
        $record = $this->submit($this->input($items));
        $pdf = ReimbursementVoucherPdf::sole();
        Queue::assertPushed(BuildReimbursementVoucherPdf::class, 1);
        (new BuildReimbursementVoucherPdf($pdf->id))->handle(app(VoucherPdfMerger::class));
        $this->assertSame('ready', $pdf->refresh()->status);
        $this->assertSame(500, $pdf->original_count);
        $this->assertSame(999, $pdf->page_count);
        $this->assertSame(60000, $record['total_cents']);
        $this->assertCount(1, $disk->allFiles('reimbursement-vouchers'));
        $this->assertEmpty(array_filter($disk->directories(), fn (string $path): bool => str_starts_with($path, 'job-')));
        $check = Process::path($disk->path(''))->run(['pdfinfo', '-f', '97', '-l', '97', $pdf->storedAttachment->object_key]);
        $this->assertTrue($check->successful(), $check->errorOutput());
        $this->assertMatchesRegularExpression('/Page\s+97 size:\s+[0-9.]+ x 842\b/', $check->output());
    }

    public function test_database_queue_serializes_and_runs_a_large_photo_task_after_submission_commits(): void
    {
        $this->prepareDocuments();
        $queue = Queue::fakeExcept(BuildReimbursementVoucherPdf::class)->queue->connection('invoice_batches');
        $disk = Storage::disk('local');
        $image = Process::path($disk->path(''))->run([
            'python3', '-c', "from PIL import Image; Image.new('RGB', (4100, 3100), 'green').save('large.png', compress_level=0)",
        ]);
        $this->assertTrue($image->successful(), $image->errorOutput());
        $stored = app(BusinessFileStorage::class)->upload(new UploadedFile($disk->path('large.png'), '凭证.png', test: true));
        $this->assertGreaterThan(32 * 1024 * 1024, $stored->size);
        $upload = ReimbursementUpload::factory()->create(['user_id' => $this->owner->id, 'stored_attachment_id' => $stored->id]);
        $record = $this->submit($this->input([['description' => '客房费', 'attachments' => [$upload->id]]]));
        $this->assertSame('pending', ReimbursementVoucherPdf::sole()->status);
        $this->assertSame(1, $queue->size());
        $queued = $queue->pop();
        $this->assertNotNull($queued);
        $queued->fire();
        $this->assertSame(0, $queue->size());
        $metadata = $this->actingAs($this->approver)->getJson($record['url'].'/voucher-pdfs')
            ->assertOk()->assertJsonPath('voucher_pdfs.0.status', 'ready')->assertJsonPath('voucher_pdfs.0.page_count', 1)
            ->json('voucher_pdfs.0');
        $output = $this->get($metadata['preview_url'])->assertOk()->streamedContent();
        $this->assertStringStartsWith('%PDF-', $output);
        $this->assertSame($metadata['size'], strlen($output));
        $this->assertSame($stored->sha256, hash_file('sha256', $disk->path($stored->object_key)));
    }

    public function test_single_original_retains_pdf_bytes_and_single_image_yields_one_page_without_altering_the_zip(): void
    {
        $this->prepareDocuments();
        $disk = Storage::disk('local');
        $pdf = $this->upload($disk->get('two.pdf'));
        $photo = $this->upload($disk->get('photo.jpg'), 'image/jpeg');
        $record = $this->submit($this->input([
            ['description' => '燃油费', 'attachments' => [$pdf->id]],
            ['description' => '客房费', 'attachments' => [$photo->id]],
        ]));
        $merger = app(VoucherPdfMerger::class);
        foreach (ReimbursementVoucherPdf::all() as $part) {
            (new BuildReimbursementVoucherPdf($part->id))->handle($merger);
        }
        $parts = ReimbursementVoucherPdf::all()->keyBy('category');
        $this->assertSame(1, $parts['住宿费']->page_count);
        $this->assertSame(2, $parts['加油费']->page_count);
        $this->assertSame($disk->get('two.pdf'), $disk->get($parts['加油费']->storedAttachment->object_key));
        $this->assertSame($disk->get('photo.jpg'), $disk->get(StoredAttachment::findOrFail($photo->stored_attachment_id)->object_key));
        $download = $this->actingAs($this->approver)->get($record['zip_url'])->assertOk();
        $archive = new ZipArchive;
        $path = $download->baseResponse->getFile()->getPathname();
        $this->assertTrue($archive->open($path));
        $this->assertSame(2, $archive->numFiles);
        $this->assertSame($disk->get('two.pdf'), $archive->getFromIndex(0));
        $this->assertSame($disk->get('photo.jpg'), $archive->getFromIndex(1));
        $archive->close();
        unlink($path);
    }

    public function test_real_pdf_and_photos_merge_in_order_while_an_invalid_category_is_isolated(): void
    {
        $this->prepareDocuments();
        $disk = Storage::disk('local');
        $multi = $this->upload($disk->get('two.pdf'));
        $photo = $this->upload($disk->get('photo.jpg'), 'image/jpeg');
        $png = $this->upload($disk->get('transparent.png'), 'image/png');
        $record = $this->submit($this->input([
            ['description' => '汽油', 'attachments' => [$multi->id, $photo->id]],
            ['description' => '住宿', 'attachments' => [$this->upload()->id]],
            ['description' => '柴油', 'attachments' => [$png->id]],
        ]));
        $merger = app(VoucherPdfMerger::class);
        $fuel = ReimbursementVoucherPdf::where('category', '加油费')->sole();
        $hotel = ReimbursementVoucherPdf::where('category', '住宿费')->sole();
        (new BuildReimbursementVoucherPdf($hotel->id))->handle($merger);
        $this->assertSame('failed', $hotel->fresh()->status);
        $job = new BuildReimbursementVoucherPdf($fuel->id);
        $job->handle($merger);
        $job->handle($merger);
        $job->failed(new RuntimeException('Late failure'));
        $this->assertSame('ready', $fuel->refresh()->status);
        $this->assertSame(4, $fuel->page_count);
        $this->assertSame(3, $fuel->original_count);
        $this->assertDatabaseCount('stored_attachments', 5);
        $this->assertCount(1, $disk->allFiles('reimbursement-vouchers'));
        $key = $fuel->storedAttachment->object_key;
        $this->assertSame('private', $disk->getVisibility($key));
        $this->assertSame($disk->get('two.pdf'), $disk->get(StoredAttachment::find($multi->stored_attachment_id)->object_key));
        $this->actingAs($this->approver)->get($record['url'].'/voucher-pdfs/'.$fuel->id)
            ->assertOk()->assertStreamedContent($disk->get($key));
        $render = Process::path($disk->path(''))->run(['pdftoppm', '-scale-to', '80', '-png', $key, 'page']);
        $this->assertTrue($render->successful(), $render->errorOutput());
        $proof = Process::path($disk->path(''))->run(['python3', '-c', <<<'PYTHON'
from PIL import Image
for i, expected in enumerate([(255,0,0), (0,128,0), (0,0,255), (255,255,255)], 1):
    page = Image.open(f'page-{i}.png').convert('RGB')
    assert (page.height > page.width) == (i > 2)
    actual = page.getpixel((page.width // 2, page.height // 2))
    assert all(abs(a - b) < 8 for a, b in zip(actual, expected))
PYTHON]);
        $this->assertTrue($proof->successful(), $proof->errorOutput());
    }
}
