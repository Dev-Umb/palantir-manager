<?php

namespace Tests\Feature;

use App\Actions\RecoverReimbursementInvoice;
use App\Actions\ReimbursementBatchService;
use App\Exceptions\InvoiceRecognitionBusy;
use App\Integrations\Wechat\WechatClient;
use App\Jobs\NotifyReimbursementDraftsReady;
use App\Jobs\ProcessReimbursementInvoice;
use App\Jobs\ProcessReimbursementInvoiceGroup;
use App\Models\Permission;
use App\Models\ReimbursementBatch;
use App\Models\ReimbursementBatchFile;
use App\Models\ReimbursementDraft;
use App\Models\ReimbursementNotice;
use App\Models\ReimbursementUpload;
use App\Models\ReimbursementVersion;
use App\Models\ReimbursementWorkflow;
use App\Models\Role;
use App\Models\StoredAttachment;
use App\Models\User;
use App\Support\BusinessFileStorage;
use App\Support\ReimbursementEvidenceRecognition;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Ai\Exceptions\RateLimitedException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ReimbursementBatchTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['reimbursements.batch_enabled' => true, 'services.business_files.disk' => 'local']);
        Storage::fake('local');
        Queue::fake();
        $this->owner = User::factory()->create();
        $role = Role::create(['name' => 'batch-owner', 'label' => '测试']);
        $p = Permission::firstOrCreate(['key' => 'reimbursements.submit'], ['module' => 'reimbursements', 'action' => 'submit', 'label' => '提交']);
        $role->permissions()->attach($p);
        $this->owner->roles()->attach($role);
    }

    private function recognized(ReimbursementBatch $batch, string $type = '住宿费', bool $reviewed = true): ReimbursementBatchFile
    {
        $upload = ReimbursementUpload::factory()->create(['user_id' => $batch->user_id]);

        return ReimbursementBatchFile::factory()->create(['batch_id' => $batch->id, 'status' => 'recognized', 'upload_id' => $upload->id, 'reviewed' => $reviewed, 'result' => ['type' => $type, 'amount' => '100.01', 'invoice_date' => '2026-10-29', 'description' => '测试发票'], 'issues' => $reviewed ? [] : ['请核对']]);
    }

    public function test_batch_draft_vouchers_preserve_review_flags_and_include_saved_originals_only(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $first = $this->recognized($batch, reviewed: false);
        $this->recognized($batch);
        app(ReimbursementBatchService::class)->finish($batch);
        $draft = ReimbursementDraft::where('batch_id', $batch->id)->sole();
        $url = '/reimbursements/drafts/'.$draft->id;
        $before = $this->actingAs($this->owner)->getJson($url)->assertOk()->json('draft');
        $this->postJson($before['voucher_pdfs_url'], ['revision' => $draft->revision])->assertOk()
            ->assertJsonPath('voucher_pdfs.0.status', 'failed')->assertJsonMissingPath('voucher_pdfs.0.download_url');
        StoredAttachment::whereKey(ReimbursementUpload::whereKey($draft->attachmentIds())->pluck('stored_attachment_id')->all())
            ->update(['status' => StoredAttachment::STATUS_ATTACHED]);
        $this->postJson($before['voucher_pdfs_url'], ['revision' => $draft->revision])->assertOk()
            ->assertJsonCount(1, 'voucher_pdfs')->assertJsonPath('voucher_pdfs.0.original_count', 2)
            ->assertJsonPath('voucher_pdfs.0.status', 'pending');
        $this->assertSame($before, $this->getJson($url)->assertOk()->json('draft'));
        $this->assertFalse($first->refresh()->reviewed);
        $this->assertDatabaseCount('reimbursement_versions', 0);
    }

    public function test_deleted_batch_draft_stays_deleted_and_keeps_invoice_links(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $file = $this->recognized($batch, reviewed: false);
        $file->update(['status' => 'failed']);
        $service = app(ReimbursementBatchService::class);
        $service->finish($batch);
        $draft = ReimbursementDraft::where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('attention', $batch->fresh()->status);
        $this->actingAs($this->owner)->deleteJson('/reimbursements/drafts/'.$draft->id, ['revision' => $draft->revision])->assertOk();
        $this->assertSame('completed', $batch->fresh()->status);
        $this->getJson('/reimbursements/batches')->assertOk()->assertJsonPath('records.data.0.status', 'completed')
            ->assertJsonPath('records.data.0.draft_count', 0)->assertJsonPath('records.data.0.manual_names', []);
        $service->finish($batch);
        $this->assertSame('completed', $batch->fresh()->status);
        $this->getJson('/reimbursements/drafts')->assertJsonCount(0, 'records.data');
        $this->getJson('/reimbursements/notices')->assertJsonCount(0, 'aiDraftNotices.data');
        $this->assertSame(0, $service->present($batch)['draft_count']);
        $this->assertSame(1, ReimbursementDraft::withTrashed()->where('batch_id', $batch->id)->count());
        $this->assertSame($draft->id, $file->fresh()->draft_id);
        $this->assertSame($draft->id, ReimbursementUpload::findOrFail($file->upload_id)->draft_id);
    }

    public function test_reviewing_each_original_clears_the_draft_and_completes_the_batch(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $failed = $this->recognized($batch, '其他', false);
        $failed->update(['name' => '损坏.pdf', 'status' => 'failed']);
        $recognized = $this->recognized($batch, '其他', false);
        app(ReimbursementBatchService::class)->finish($batch);
        $draft = ReimbursementDraft::sole();
        $this->actingAs($this->owner)->getJson('/reimbursements/batches/'.$batch->id)
            ->assertJsonPath('batch.manual_names', ['损坏.pdf'])->assertJsonPath('batch.status', 'attention');
        $this->getJson('/reimbursements/drafts/'.$draft->id)->assertJsonPath('draft.batch_pending_review', 2);

        $this->postJson('/reimbursements/uploads/'.$failed->upload_id.'/evidence/review')->assertOk();
        $this->assertTrue($failed->fresh()->reviewed);
        $this->getJson('/reimbursements/batches/'.$batch->id)
            ->assertJsonPath('batch.manual_names', [])->assertJsonPath('batch.status', 'attention');
        $this->getJson('/reimbursements/drafts/'.$draft->id)->assertJsonPath('draft.batch_pending_review', 1)
            ->assertJsonPath('draft.batch_issues', [$recognized->name.'：请核对']);

        $this->postJson('/reimbursements/uploads/'.$recognized->upload_id.'/evidence/review')->assertOk();
        $this->postJson('/reimbursements/uploads/'.$recognized->upload_id.'/evidence/review')->assertOk();
        $this->assertTrue($recognized->fresh()->reviewed);
        $this->assertSame('completed', $batch->fresh()->status);
        $this->getJson('/reimbursements/drafts/'.$draft->id)->assertJsonPath('draft.batch_pending_review', 0)
            ->assertJsonPath('draft.batch_issues', []);
        $this->getJson('/reimbursements/batches')->assertJsonPath('records.data.0.status', 'completed')
            ->assertJsonPath('records.data.0.draft_count', 1)->assertJsonPath('records.data.0.manual_names', []);
    }

    public function test_removing_a_failed_original_clears_only_its_review_counts_and_preserves_the_rest_for_submission(): void
    {
        $reviewer = User::factory()->create();
        ReimbursementWorkflow::findOrFail(1)->update(['definition' => ['nodes' => [['name' => '审批', 'mode' => 'any', 'people' => [$reviewer->id]]], 'cc' => [], 'triggers' => []]]);
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $removed = $this->recognized($batch, reviewed: false);
        $removed->update(['status' => 'failed', 'name' => '同名.pdf']);
        $kept = $this->recognized($batch);
        $kept->update(['name' => '同名.pdf']);
        $stored = StoredAttachment::findOrFail($kept->upload->stored_attachment_id);
        $bytes = '%PDF retained';
        Storage::disk('local')->put('retained.pdf', $bytes);
        $stored->update(['disk' => 'local', 'object_key' => 'retained.pdf', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]);
        $service = app(ReimbursementBatchService::class);
        $service->finish($batch);
        $draft = ReimbursementDraft::findOrFail($removed->fresh()->draft_id);
        $url = '/reimbursements/drafts/'.$draft->id;
        $this->actingAs($this->owner)->getJson('/reimbursements/workspace')->assertJsonPath('manual_originals', 1);
        $this->getJson($url)->assertJsonPath('draft.batch_pending_review', 1);
        $row = collect($draft->payload['items'])->sole(fn ($row) => $row['attachments'] === [$kept->upload_id]);
        $payload = [...$draft->payload, 'note' => '出差', 'items' => [[...$row, 'amount' => '38.09']]];
        $this->putJson($url, ['revision' => $draft->revision, 'payload' => $payload])->assertOk()
            ->assertJsonPath('draft.batch_pending_review', 0)->assertJsonPath('draft.batch_issues', [])
            ->assertJsonPath('draft.manual_review_count', 0);
        $this->putJson($url, ['revision' => $draft->revision, 'payload' => $draft->payload])->assertConflict();
        $this->getJson('/reimbursements/workspace')->assertJsonPath('manual_originals', 0);
        $this->getJson('/reimbursements/batches/'.$batch->id)->assertJsonPath('batch.status', 'completed')
            ->assertJsonPath('batch.manual_names', [])->assertJsonPath('batch.total', 2);
        $this->assertSame('completed', $batch->fresh()->status);
        $this->assertFalse($removed->fresh()->reviewed);
        $this->assertSame($draft->id, $removed->upload->draft_id);
        $this->assertSame('attention', $removed->upload->evidence_status);
        $service->finish($batch);
        $this->getJson($url)->assertJsonCount(1, 'draft.payload.items')
            ->assertJsonPath('draft.payload.items.0.attachments.0.id', $kept->upload_id);
        $this->getJson($url.'/files/'.$removed->upload_id)->assertNotFound();
        $this->postJson('/reimbursements', [...$payload, 'draft_id' => $draft->id, 'draft_revision' => $draft->fresh()->revision,
            'submission_key' => (string) Str::uuid(), 'batch_review_confirmed' => true])
            ->assertCreated()->assertJsonPath('record.total_cents', 3809);
        $this->assertNull($removed->upload->fresh()->reimbursement_id);
    }

    public function test_historical_reviewed_uploads_and_empty_drafts_do_not_hide_unassigned_failures(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $file = $this->recognized($batch, reviewed: false);
        $file->update(['status' => 'failed']);
        $other = $this->recognized($batch, '交通费', false);
        $service = app(ReimbursementBatchService::class);
        $service->finish($batch);
        $this->restoreHistoricalSibling($file, $other);
        $draft = ReimbursementDraft::findOrFail($file->fresh()->draft_id);
        ReimbursementUpload::whereKey($file->upload_id)->update(['evidence_status' => 'reviewed']);
        $this->actingAs($this->owner)->getJson('/reimbursements/drafts/'.$draft->id)
            ->assertJsonPath('draft.batch_issues', [])->assertJsonPath('draft.batch_pending_review', 0);
        $this->getJson('/reimbursements/batches/'.$batch->id)->assertJsonPath('batch.status', 'attention')
            ->assertJsonPath('batch.draft_count', 2)->assertJsonPath('batch.manual_names', []);

        $otherDraft = ReimbursementDraft::findOrFail($other->fresh()->draft_id);
        $otherDraft->update(['payload' => [...$otherDraft->payload, 'items' => []]]);
        $this->getJson('/reimbursements/batches/'.$batch->id)->assertJsonPath('batch.status', 'completed')
            ->assertJsonPath('batch.draft_count', 1);
        $this->assertSame('attention', $batch->fresh()->status);

        ReimbursementBatchFile::factory()->create(['batch_id' => $batch->id, 'status' => 'failed', 'name' => '未入草稿.pdf']);
        $this->deleteJson('/reimbursements/drafts/'.$draft->id, ['revision' => $draft->revision])->assertOk();
        $this->assertSame('attention', $batch->fresh()->status);
        $this->getJson('/reimbursements/batches/'.$batch->id)->assertJsonPath('batch.status', 'attention')
            ->assertJsonPath('batch.draft_count', 0)->assertJsonPath('batch.manual_names', [])
            ->assertJsonPath('batch.failed_names', ['未入草稿.pdf']);
    }

    public function test_removing_one_draft_preserves_pending_files_in_its_sibling(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $recognized = $this->recognized($batch, '交通费', false);
        $failed = $this->recognized($batch, reviewed: false);
        $failed->update(['status' => 'failed']);
        app(ReimbursementBatchService::class)->finish($batch);
        $this->restoreHistoricalSibling($recognized, $failed);
        $draft = ReimbursementDraft::findOrFail($recognized->fresh()->draft_id);
        $this->actingAs($this->owner)->deleteJson('/reimbursements/drafts/'.$draft->id, ['revision' => $draft->revision])->assertOk();
        $this->assertSame('attention', $batch->fresh()->status);
        $this->getJson('/reimbursements/batches/'.$batch->id)->assertJsonPath('batch.draft_count', 1)
            ->assertJsonPath('batch.manual_names', [$failed->name])->assertJsonPath('batch.status', 'attention');
    }

    public function test_empty_uploading_and_processing_batches_keep_their_status(): void
    {
        foreach (['uploading', 'processing'] as $status) {
            $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => $status]);
            app(ReimbursementBatchService::class)->syncStatus($batch);
            $this->assertSame($status, $batch->fresh()->status);
            $this->actingAs($this->owner)->getJson('/reimbursements/batches/'.$batch->id)
                ->assertJsonPath('batch.status', $status)->assertJsonPath('batch.draft_count', 0);
        }
    }

    public function test_ai_draft_read_marker_is_owner_scoped_and_does_not_edit_or_approve(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $file = $this->recognized($batch, reviewed: false);
        app(ReimbursementBatchService::class)->finish($batch);
        $draft = ReimbursementDraft::where('batch_id', $batch->id)->firstOrFail();
        $before = $draft->only(['payload', 'revision', 'updated_at']);
        $this->actingAs($this->owner)->getJson('/reimbursements/drafts')->assertJsonPath('records.data.0.unread', true);
        $this->getJson('/reimbursements/notices')->assertJsonPath('aiDraftNotices.data.0.id', $draft->id)->assertJsonPath('aiDraftNotices.data.0.read_at', null);
        $this->actingAs(User::factory()->create())->getJson('/reimbursements/drafts/'.$draft->id)->assertForbidden();
        $this->getJson('/reimbursements/notices')->assertJsonCount(0, 'aiDraftNotices.data');
        $this->assertNull($draft->fresh()->viewed_at);
        $this->travel(1)->minutes();
        $this->actingAs($this->owner)->getJson('/reimbursements/drafts/'.$draft->id)->assertOk()->assertJsonPath('draft.unread', false)->assertJsonPath('draft.batch_pending_review', 1);
        $viewedAt = $draft->fresh()->viewed_at;
        $this->assertNotNull($viewedAt);
        $this->assertEquals($before, $draft->fresh()->only(['payload', 'revision', 'updated_at']));
        $this->assertFalse($file->fresh()->reviewed);
        $this->assertDatabaseCount('reimbursement_notices', 0);
        $this->getJson('/reimbursements/drafts')->assertJsonPath('records.data.0.unread', false);
        $this->getJson('/reimbursements/notices?unread=1')->assertJsonCount(0, 'aiDraftNotices.data');
        $this->travel(1)->minutes();
        $this->getJson('/reimbursements/drafts/'.$draft->id)->assertOk();
        $this->assertEquals($viewedAt, $draft->fresh()->viewed_at);
        app(ReimbursementBatchService::class)->finish($batch);
        $this->getJson('/reimbursements/notices')->assertJsonCount(1, 'aiDraftNotices.data');
    }

    public function test_ai_result_notifications_keep_approval_notices_and_exclude_manual_drafts(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $this->recognized($batch);
        app(ReimbursementBatchService::class)->finish($batch);
        $draft = ReimbursementDraft::where('batch_id', $batch->id)->firstOrFail();
        ReimbursementDraft::create(['id' => (string) Str::uuid(), 'user_id' => $this->owner->id, 'payload' => $draft->payload]);
        $notice = ReimbursementNotice::factory()->create(['user_id' => $this->owner->id, 'event' => 'approved']);
        $this->actingAs($this->owner)->getJson('/reimbursements/notices')->assertOk()->assertJsonCount(1, 'aiDraftNotices.data')->assertJsonPath('notices.data.0.id', $notice->id);
        $draft->update(['version_id' => $notice->version_id]);
        $this->getJson('/reimbursements/notices')->assertJsonPath('aiDraftNotices.data.0.version_id', $notice->version_id);
        $this->getJson('/reimbursements/notices?unread=1')->assertJsonCount(0, 'aiDraftNotices.data')->assertJsonCount(1, 'notices.data');
    }

    public function test_reconciliation_keeps_waiting_files_in_large_batches(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $waiting = ReimbursementBatchFile::factory()->create(['batch_id' => $batch->id, 'status' => 'queued', 'updated_at' => now()->subHour()]);
        $stuck = ReimbursementBatchFile::factory()->create(['batch_id' => $batch->id, 'status' => 'processing', 'updated_at' => now()->subHour()]);
        $retrying = ReimbursementBatchFile::factory()->create(['batch_id' => $batch->id, 'status' => 'processing', 'updated_at' => now()->subHour()]);
        $running = ReimbursementBatchFile::factory()->create(['batch_id' => $batch->id, 'status' => 'processing', 'updated_at' => now()->subHour()]);
        $queue = Queue::getFacadeRoot()->queue->connection('invoice_batches');
        $queue->later(120, (new ProcessReimbursementInvoice($retrying->id))->beforeCommit());
        $queue->push((new ProcessReimbursementInvoice($running->id))->beforeCommit());
        $reserved = $queue->pop();
        $this->assertNotNull($reserved);

        $this->artisan('reimbursements:reconcile-batches')->assertSuccessful();
        $this->assertSame('processing', $retrying->fresh()->status);
        $this->assertSame('processing', $running->fresh()->status);
        $this->assertSame('queued', $waiting->fresh()->status);
        $this->assertSame('failed', $stuck->fresh()->status);
        $this->assertSame('processing', $batch->fresh()->status);
    }

    public function test_reconciliation_preserves_all_tos_objects_including_unconfirmed_uploads(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id]);
        $file = ReimbursementBatchFile::factory()->create(['batch_id' => $batch->id, 'disk' => 'local', 'status' => 'uploading', 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
        Storage::disk('local')->put($file->object_key, 'original');
        Storage::disk('local')->put($file->object_key.'.upload', 'staging');
        $this->artisan('reimbursements:reconcile-batches')->assertSuccessful();
        Storage::disk('local')->assertExists([$file->object_key, $file->object_key.'.upload']);
        $this->assertSame('uploading', $file->fresh()->status);
    }

    public function test_owner_only_create_and_retained_options(): void
    {
        $id = (string) Str::uuid();
        $this->actingAs($this->owner)->postJson('/reimbursements/batches', ['id' => $id])->assertCreated();
        $this->postJson('/reimbursements/batches', ['id' => $id])->assertCreated();
        $this->assertDatabaseCount('reimbursement_batches', 1);
        $this->getJson('/reimbursements/options')->assertOk()->assertJsonFragment(['住宿费'])->assertJsonFragment(['差旅交通']);
        $other = User::factory()->create();
        $other->roles()->sync($this->owner->roles->pluck('id'));
        $this->actingAs($other)->getJson('/reimbursements/batches/'.$id)->assertForbidden();
        $this->postJson('/reimbursements/batches', ['id' => $id])->assertForbidden();
        $this->getJson('/reimbursements/batches')->assertJsonPath('records.total', 0);
    }

    public function test_size_and_count_limits_and_reservation_idempotency(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id]);
        $s = app(ReimbursementBatchService::class);
        $data = ['id' => (string) Str::uuid(), 'name' => '票.pdf', 'size' => 20971520, 'mime' => 'application/pdf'];
        $s->reserve($batch, $data);
        $s->reserve($batch, $data);
        $this->assertDatabaseCount('reimbursement_batch_files', 1);
        ReimbursementBatchFile::factory()->count(499)->create(['batch_id' => $batch->id, 'size' => 1]);
        $s->reserve($batch, $data);
        $this->assertDatabaseCount('reimbursement_batch_files', 500);
        $this->expectException(HttpException::class);
        $s->reserve($batch, [...$data, 'id' => (string) Str::uuid()]);
    }

    public function test_resumed_batch_counts_existing_bytes_once_and_rejects_one_byte_over_a_gibibyte(): void
    {
        $files = collect(range(1, 11))->map(fn (int $index): array => [
            'id' => (string) Str::uuid(), 'name' => $index.'.pdf', 'mime' => 'application/pdf',
            'size' => ($index === 11 ? 24 : 100) * 1024 * 1024,
        ])->all();
        $id = (string) Str::uuid();
        $this->actingAs($this->owner)->postJson('/reimbursements/batches', ['id' => $id, 'files' => array_slice($files, 0, 10)])
            ->assertCreated()->assertJsonPath('batch.total', 10);
        $this->postJson('/reimbursements/batches', ['id' => $id, 'files' => $files])
            ->assertCreated()->assertJsonPath('batch.total', 11);
        $extra = [...$files[0], 'id' => (string) Str::uuid(), 'size' => 1];
        $this->postJson('/reimbursements/batches/'.$id.'/files/bulk', ['files' => [$extra]])->assertUnprocessable();
        $this->assertDatabaseCount('reimbursement_batch_files', 11);
    }

    public function test_bulk_upload_manifest_partial_confirmation_and_ownership(): void
    {
        $disk = Storage::disk('local');
        $disk->buildTemporaryUploadUrlsUsing(fn ($path) => ['url' => 'https://store.example/'.$path, 'headers' => []]);
        $bytes = '%PDF-1.4 sample';
        $files = collect(range(1, 3))->map(fn ($n) => ['id' => (string) Str::uuid(), 'name' => $n.'.pdf', 'size' => strlen($bytes), 'mime' => 'application/pdf'])->all();
        $id = (string) Str::uuid();
        $path = '/reimbursements/batches/'.$id;
        $this->actingAs($this->owner)->postJson('/reimbursements/batches', ['id' => $id, 'files' => $files])->assertCreated()->assertJsonPath('batch.total', 3);
        $this->postJson($path.'/files/bulk', ['files' => $files])->assertOk()->assertJsonCount(3, 'files');
        $this->postJson($path.'/files/bulk', ['files' => [[...$files[0], 'status' => 'uploaded']]])->assertUnprocessable();
        foreach (array_slice($files, 0, 2) as $data) {
            $disk->put(ReimbursementBatchFile::findOrFail($data['id'])->object_key.'.upload', $bytes);
        }
        $ids = array_column($files, 'id');
        $rows = $this->postJson($path.'/files/bulk-confirm', ['files' => $ids])->assertOk()->json('files');
        $this->assertCount(2, collect($rows)->where('confirmed', true));
        $this->postJson($path.'/start', ['files' => array_slice($ids, 0, 2)])->assertUnprocessable();
        $this->postJson($path.'/files/bulk-confirm', ['files' => array_slice($ids, 0, 2)])->assertOk();
        $this->assertDatabaseCount('reimbursement_uploads', 2);
        $this->actingAs(User::factory()->create())->postJson($path.'/files/bulk-confirm', ['files' => $ids])->assertForbidden();
    }

    public function test_confirm_accepts_identical_files_but_validates_content_and_is_idempotent(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id]);
        $s = app(ReimbursementBatchService::class);
        $bytes = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF";
        $make = function () use ($s, $batch, $bytes) {
            $f = $s->reserve($batch, ['id' => (string) Str::uuid(), 'name' => '票.pdf', 'size' => strlen($bytes), 'mime' => 'application/pdf']);
            Storage::disk('local')->put($f->object_key.'.upload', $bytes);

            return $f;
        };
        $file = $make();
        $s->confirm($file);
        $s->confirm($file);
        $this->assertDatabaseCount('reimbursement_uploads', 1);
        $this->assertSame('uploaded', $file->fresh()->status);
        $this->assertSame('private', Storage::disk('local')->getVisibility($file->object_key));
        Storage::disk('local')->put($file->object_key.'.upload', 'changed');
        $this->assertSame($bytes, Storage::disk('local')->get($file->object_key));
        $duplicate = $make();
        $s->confirm($duplicate);
        $this->assertSame('uploaded', $duplicate->fresh()->status);
        $this->assertSame([], $duplicate->fresh()->issues);
        $s->confirm($duplicate);
        $this->assertDatabaseCount('reimbursement_uploads', 2);
        $bad = $make();
        Storage::disk('local')->put($bad->object_key.'.upload', 'bad');
        $this->actingAs($this->owner)->postJson('/reimbursements/batches/'.$batch->id.'/files/'.$bad->id.'/confirm')->assertUnprocessable();
    }

    public function test_start_waits_for_every_reserved_upload_and_repeated_start_does_not_dispatch_again(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id]);
        $a = ReimbursementBatchFile::factory()->create(['batch_id' => $batch->id, 'status' => 'uploaded']);
        $b = ReimbursementBatchFile::factory()->create(['batch_id' => $batch->id]);
        $s = app(ReimbursementBatchService::class);
        $this->actingAs($this->owner)->postJson('/reimbursements/batches/'.$batch->id.'/start', ['files' => [$a->id]])->assertUnprocessable();
        Queue::assertNothingPushed();
        $b->update(['status' => 'uploaded', 'mime' => 'image/png']);
        $this->postJson('/reimbursements/batches/'.$batch->id.'/start', ['files' => [$a->id]])->assertUnprocessable();
        $s->start($batch, [$a->id, $b->id]);
        $s->start($batch, [$a->id, $b->id]);
        Queue::assertPushed(ProcessReimbursementInvoice::class, 1);
        Queue::assertPushed(ProcessReimbursementInvoiceGroup::class, fn ($job) => $job->textFirst && $job->fileIds === [$a->id]);
        $this->assertSame('queued', $b->fresh()->status);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_300_originals_share_one_editable_submittable_draft_and_late_results_append_once(): void
    {
        $reviewer = User::factory()->create();
        ReimbursementWorkflow::findOrFail(1)->update(['definition' => ['nodes' => [['name' => '审批', 'mode' => 'any', 'people' => [$reviewer->id]]], 'cc' => [], 'triggers' => []]]);
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $service = app(ReimbursementBatchService::class);
        $totalSize = 0;
        for ($i = 0; $i < 300; $i++) {
            $file = $this->recognized($batch);
            $partSize = intdiv(1073741824, 300) + ($i < 1073741824 % 300 ? 1 : 0);
            $file->update(['size' => $partSize]);
            $stored = StoredAttachment::findOrFail($file->upload->stored_attachment_id);
            $stored->update(['size' => $partSize]);
            $totalSize += $partSize;
            if ($i === 298) {
                $service->finish($batch);
                $draft = ReimbursementDraft::sole();
                $payload = $draft->payload;
                $payload['note'] = '人工填写';
                $payload['items'][0]['amount'] = '9.00';
                $this->actingAs($this->owner)->putJson('/reimbursements/drafts/'.$draft->id, ['revision' => 1, 'payload' => $payload])->assertOk();
            }
        }
        $this->assertSame(1073741824, $totalSize);
        $service->finish($batch);
        $service->finish($batch);
        $draft = ReimbursementDraft::sole();
        $this->assertSame(3, $draft->revision);
        $this->assertStringNotContainsString('第', $draft->payload['title']);
        $this->assertCount(300, $draft->payload['items']);
        $this->assertSame('9.00', $draft->payload['items'][0]['amount']);
        $this->assertSame('人工填写', $draft->payload['note']);
        $this->assertSame(300, ReimbursementUpload::where('draft_id', $draft->id)->count());
        $payload = [...$draft->payload, 'note' => '最终用途'];
        $this->putJson('/reimbursements/drafts/'.$draft->id, ['revision' => 2, 'payload' => $payload])->assertConflict();
        $this->putJson('/reimbursements/drafts/'.$draft->id, ['revision' => 3, 'payload' => $payload])->assertOk();
        $submission = [...$payload, 'draft_id' => $draft->id, 'draft_revision' => 4, 'submission_key' => (string) Str::uuid()];
        // Sizes come from stored attachment metadata. Separate tests exercise real storage integrity.
        $this->mock(BusinessFileStorage::class)->shouldReceive('verify')->andReturnNull();
        $stored->increment('size');
        $this->postJson('/reimbursements', $submission)->assertUnprocessable()->assertJsonValidationErrors('items');
        $stored->decrement('size');
        $record = $this->postJson('/reimbursements', $submission)->assertCreated()->assertJsonCount(300, 'record.items')->json('record');
        $this->getJson($record['zip_url'])->assertUnprocessable()->assertJsonPath('message', '发票合计超过 200 MB，请逐张下载。');
    }

    public function test_partial_failure_keeps_success_and_combines_types_and_requires_review(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $a = $this->recognized($batch, '住宿费', false);
        $this->recognized($batch, '加油费');
        $failed = ReimbursementBatchFile::factory()->create(['batch_id' => $batch->id, 'status' => 'failed']);
        $s = app(ReimbursementBatchService::class);
        $s->finish($batch);
        $this->assertDatabaseCount('reimbursement_drafts', 1);
        $this->assertSame('attention', $batch->fresh()->status);
        $draft = ReimbursementDraft::find($a->fresh()->draft_id);
        $this->actingAs($this->owner)->getJson('/reimbursements/drafts/'.$draft->id)->assertJsonPath('draft.batch_pending_review', 1);
        $this->assertFalse($a->fresh()->reviewed);
        $this->assertSame('failed', $failed->fresh()->status);
    }

    public function test_job_failure_and_validated_result_never_overwrite_draft(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $upload = ReimbursementUpload::factory()->create(['user_id' => $this->owner->id]);
        $f = ReimbursementBatchFile::factory()->create(['batch_id' => $batch->id, 'upload_id' => $upload->id, 'status' => 'queued']);
        $recognizer = \Mockery::mock(ReimbursementEvidenceRecognition::class);
        $recognizer->shouldReceive('recognize')->once()->andReturn(['status' => 'completed', 'items' => [['id' => '1-1', 'page' => 1, 'type' => '话费', 'amount' => '50.00', 'invoice_date' => '2026-10-29', 'description' => '话费', 'number' => '12345678']], 'issues' => [], 'pages' => 1, 'done_pages' => [1]]);
        $job = new ProcessReimbursementInvoice($f->id);
        $job->handle($recognizer, app(ReimbursementBatchService::class));
        $job->handle($recognizer, app(ReimbursementBatchService::class));
        $this->assertDatabaseCount('reimbursement_drafts', 1);
        $this->assertSame('recognized', $f->fresh()->status);
    }

    public function test_actual_batch_job_continues_long_pdf_and_generates_each_expense_once(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $upload = ReimbursementUpload::factory()->create(['user_id' => $this->owner->id]);
        $file = ReimbursementBatchFile::factory()->create(['batch_id' => $batch->id, 'upload_id' => $upload->id, 'status' => 'queued']);
        $items = array_map(fn ($page) => ['id' => $page.'-1', 'page' => $page, 'type' => '住宿费', 'amount' => '10.00', 'description' => '住宿费', 'invoice_date' => '2026-11-08', 'number' => 'INV'.$page], range(1, 10));
        $progress = ['status' => 'processing', 'items' => array_slice($items, 0, 5), 'issues' => [], 'pages' => 10, 'done_pages' => range(1, 5)];
        $complete = ['status' => 'completed', 'items' => $items, 'issues' => [], 'pages' => 10, 'done_pages' => range(1, 10)];
        $recognizer = \Mockery::mock(ReimbursementEvidenceRecognition::class);
        $recognizer->shouldReceive('recognize')->with(\Mockery::type(StoredAttachment::class), [], true)->once()->andReturn($progress);
        $recognizer->shouldReceive('recognize')->with(\Mockery::type(StoredAttachment::class), $progress, true)->once()->andReturn($complete);
        $job = new ProcessReimbursementInvoice($file->id);
        $job->handle($recognizer, app(ReimbursementBatchService::class));
        $this->assertDatabaseCount('reimbursement_drafts', 0);
        Queue::assertPushed(ProcessReimbursementInvoice::class, 1);
        $job->handle($recognizer, app(ReimbursementBatchService::class));
        $job->handle($recognizer, app(ReimbursementBatchService::class));
        $draft = ReimbursementDraft::where('batch_id', $batch->id)->sole();
        $this->assertCount(10, $draft->payload['items']);
        $this->assertSame('10-1', $draft->payload['items'][9]['evidence_source']['candidate_id']);
        $this->assertSame('completed', $upload->fresh()->evidence_status);
        $this->actingAs($this->owner)->getJson('/reimbursements/drafts/'.$draft->id)->assertOk()->assertJsonCount(10, 'draft.payload.items');
        $this->assertDatabaseCount('reimbursements', 0);
    }

    public function test_recognition_ignores_other_evidence_and_history_but_keeps_real_issues(): void
    {
        foreach ([[], [['page' => 1, 'message' => '金额模糊，请核对']]] as $issues) {
            $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
            $upload = ReimbursementUpload::factory()->create(['user_id' => $this->owner->id]);
            $stored = StoredAttachment::findOrFail($upload->stored_attachment_id);
            $file = ReimbursementBatchFile::factory()->create(['batch_id' => $batch->id, 'upload_id' => $upload->id, 'sha256' => $stored->sha256, 'status' => 'queued']);
            ReimbursementUpload::factory()->create(['user_id' => $this->owner->id, 'stored_attachment_id' => $stored->id]);
            $otherBatch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'completed']);
            ReimbursementBatchFile::factory()->create(['batch_id' => $otherBatch->id, 'status' => 'recognized', 'sha256' => $stored->sha256, 'result' => ['sources' => [['number' => 'INV123']]]]);
            $oldDraft = ReimbursementDraft::create(['id' => (string) Str::uuid(), 'user_id' => $this->owner->id, 'payload' => ['items' => [['description' => '凭证号码：INV123']]]]);
            $oldVersion = ReimbursementVersion::factory()->create(['user_id' => $this->owner->id, 'items' => [['description' => '发票号码：INV123']]]);
            $result = ['status' => $issues ? 'attention' : 'completed', 'items' => [['id' => '1-1', 'page' => 1, 'type' => '话费', 'amount' => '50.00', 'invoice_date' => null, 'description' => '话费', 'number' => 'INV123']], 'issues' => $issues, 'pages' => 1, 'done_pages' => [1]];
            $recognizer = \Mockery::mock(ReimbursementEvidenceRecognition::class);
            $recognizer->shouldReceive('recognize')->once()->andReturn($result);
            $job = new ProcessReimbursementInvoice($file->id);
            $job->handle($recognizer, app(ReimbursementBatchService::class));
            $job->handle($recognizer, app(ReimbursementBatchService::class));
            $this->assertSame($result, $upload->fresh()->evidence_result);
            $this->assertSame($issues ? ['第 1 页：金额模糊，请核对'] : [], $file->fresh()->issues);
            $this->assertSame(! $issues, $file->fresh()->reviewed);
            $this->assertSame($result['status'], $batch->fresh()->status);
            $draft = ReimbursementDraft::where('batch_id', $batch->id)->sole();
            $this->assertCount(1, $draft->payload['items']);
            $this->assertSame('50.00', $draft->payload['items'][0]['amount']);
            $this->assertSame($oldDraft->payload, $oldDraft->fresh()->payload);
            $this->assertSame($oldVersion->items, $oldVersion->fresh()->items);
            $this->assertModelExists($stored);
        }
    }

    public function test_non_evidence_image_keeps_original_in_manual_draft(): void
    {
        Queue::fake();
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $upload = ReimbursementUpload::factory()->create(['user_id' => $this->owner->id]);
        $file = ReimbursementBatchFile::factory()->create(['batch_id' => $batch->id, 'mime' => 'image/png', 'status' => 'queued', 'upload_id' => $upload->id]);
        ReimbursementUpload::factory()->create(['user_id' => $this->owner->id, 'stored_attachment_id' => $upload->stored_attachment_id]);
        $recognizer = \Mockery::mock(ReimbursementEvidenceRecognition::class);
        $recognizer->shouldReceive('recognize')->with(\Mockery::type(StoredAttachment::class), [], true)->once()
            ->andReturn(['status' => 'completed', 'items' => [], 'issues' => [], 'pages' => 1, 'done_pages' => [1]]);
        $service = app(ReimbursementBatchService::class);
        (new ProcessReimbursementInvoice($file->id))->handle($recognizer, $service);
        $draft = ReimbursementDraft::sole();
        $this->assertSame([$upload->id], $draft->payload['items'][0]['attachments']);
        $this->assertSame('', $draft->payload['items'][0]['amount']);
        $this->assertModelExists($upload);
        $this->assertModelExists(StoredAttachment::findOrFail($upload->stored_attachment_id));
        $presented = $service->present($batch->fresh());
        $this->assertSame('attention', $presented['status']);
        $this->assertSame(1, $presented['processed']);
        $this->assertSame([], $presented['failed_names']);
        $this->recognized($batch, '住宿费');
        $service->finish($batch);
        $this->assertCount(2, $draft->fresh()->payload['items']);
        $this->assertSame([$upload->id], $draft->fresh()->payload['items'][0]['attachments']);
    }

    public function test_empty_recognition_with_real_issue_still_creates_manual_review_draft(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $file = $this->recognized($batch);
        $file->update(['result' => ['sources' => [], 'recognition' => ['status' => 'attention']], 'issues' => ['读取失败'], 'reviewed' => false]);
        app(ReimbursementBatchService::class)->finish($batch);
        $this->assertCount(1, ReimbursementDraft::sole()->payload['items']);
        $this->assertSame('attention', $batch->fresh()->status);
    }

    public function test_new_multifile_batch_combines_mixed_expenses_in_one_draft(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        foreach (['住宿费', '加油费'] as $type) {
            $file = $this->recognized($batch, $type);
            $file->update(['result' => ['type' => $type, 'sources' => [['id' => '1-1', 'page' => 1, 'description' => $type, 'amount' => '100.00', 'invoice_date' => null]]]]);
        }
        app(ReimbursementBatchService::class)->finish($batch);
        $draft = ReimbursementDraft::where('batch_id', $batch->id)->sole();
        $this->assertSame('其他', $draft->payload['type']);
        $this->assertCount(2, $draft->payload['items']);
    }

    public function test_batch_bounds_count_expenses_not_pdf_files_and_keep_original_in_one_draft(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        foreach ([30, 25] as $count) {
            $file = $this->recognized($batch);
            $file->update(['result' => ['type' => '住宿费', 'sources' => array_map(fn ($page) => ['id' => $page.'-1', 'page' => $page, 'description' => '住宿', 'amount' => '1.00', 'invoice_date' => null], range(1, $count))]]);
        }
        app(ReimbursementBatchService::class)->finish($batch);
        $draft = ReimbursementDraft::where('batch_id', $batch->id)->sole();
        $this->assertCount(55, $draft->payload['items']);
        $this->assertCount(2, array_unique(array_column($draft->payload['items'], 'attachments'), SORT_REGULAR));
    }

    public function test_old_app_receives_safe_edit_notice_and_manual_types_remain_editable(): void
    {
        foreach (['住宿费', '差旅交通'] as $type) {
            $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
            $this->recognized($batch, $type);
            app(ReimbursementBatchService::class)->finish($batch);
            $draft = ReimbursementDraft::where('batch_id', $batch->id)->sole();
            $response = $this->actingAs($this->owner)->withHeader('User-Agent', 'Dart/3.10 (dart:io)')->getJson('/reimbursements/drafts/'.$draft->id);
            if ($type === '住宿费') {
                $response->assertStatus(409)->assertJsonFragment(['message' => '此草稿使用新增报销类型，请在小程序中编辑并提交。']);
            } else {
                $response->assertOk();
            }
        }
    }

    public function test_confirming_batch_draft_submits_existing_items_without_extra_task_interaction(): void
    {
        $reviewer = User::factory()->create();
        ReimbursementWorkflow::findOrFail(1)->update(['definition' => ['nodes' => [['name' => '审批', 'mode' => 'any', 'people' => [$reviewer->id]]], 'cc' => [], 'triggers' => []]]);
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $file = $this->recognized($batch, '住宿费', false);
        $upload = ReimbursementUpload::findOrFail($file->upload_id);
        $stored = StoredAttachment::findOrFail($upload->stored_attachment_id);
        $bytes = '%PDF synthetic';
        Storage::disk('local')->put('test-confirm.pdf', $bytes);
        $stored->update(['disk' => 'local', 'object_key' => 'test-confirm.pdf', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]);
        app(ReimbursementBatchService::class)->finish($batch);
        $draft = ReimbursementDraft::findOrFail($file->fresh()->draft_id);
        $data = [...$draft->payload, 'note' => '业务员填写用途', 'draft_id' => $draft->id, 'draft_revision' => $draft->revision, 'submission_key' => (string) Str::uuid()];
        $this->actingAs($this->owner)->postJson('/reimbursements', $data)->assertUnprocessable();
        $this->assertSame('attention', $batch->fresh()->status);
        $this->assertNull($draft->fresh()->version_id);
        $this->postJson('/reimbursements', [...$data, 'batch_review_confirmed' => true])->assertCreated();
        $this->assertTrue($file->fresh()->reviewed);
        $this->assertNotNull($draft->fresh()->version_id);
        $this->assertSame('completed', $batch->fresh()->status);
        $this->getJson('/reimbursements/batches')->assertJsonPath('records.data.0.status', 'completed')
            ->assertJsonPath('records.data.0.draft_count', 0)->assertJsonPath('records.data.0.manual_names', []);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_500_small_pdfs_reject_a_501st_file_and_submit_one_draft_without_duplicate_handoff(): void
    {
        config(['reimbursements.text_batch_size' => 12]);
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id]);
        $contents = str_pad("%PDF-1.4\n", 420 * 1024, ' ');
        $files = collect(range(1, 500))->map(fn ($n) => ['id' => (string) Str::uuid(), 'name' => $n.'.pdf', 'size' => strlen($contents), 'mime' => 'application/pdf'])->all();
        $extra = [...$files[0], 'id' => (string) Str::uuid(), 'name' => '501.pdf'];
        $url = '/reimbursements/batches/'.$batch->id;
        $this->actingAs($this->owner)->postJson('/reimbursements/batches', ['id' => $batch->id, 'files' => [...$files, $extra]])
            ->assertUnprocessable()->assertJsonValidationErrors('files');
        $this->assertDatabaseCount('reimbursement_batch_files', 0);
        $this->postJson('/reimbursements/batches', ['id' => $batch->id, 'files' => $files])->assertCreated()->assertJsonPath('batch.total', 500);
        $this->postJson($url.'/files/bulk', ['files' => [$extra]])->assertUnprocessable();
        $this->assertDatabaseCount('reimbursement_batch_files', 500);
        $disk = Storage::disk('local');
        foreach (ReimbursementBatchFile::all() as $file) {
            $disk->put($file->object_key.'.upload', $contents);
        }
        $ids = array_column($files, 'id');
        foreach (array_chunk($ids, 30) as $group) {
            $response = $this->postJson($url.'/files/bulk-confirm', ['files' => $group])->assertOk();
            $this->assertCount(count($group), collect($response->json('files'))->where('confirmed', true));
        }
        $service = app(ReimbursementBatchService::class);
        $this->postJson($url.'/start', ['files' => [...$ids, $extra['id']]])->assertUnprocessable()->assertJsonValidationErrors('files');
        Queue::assertNothingPushed();
        $this->postJson($url.'/start', ['files' => $ids])->assertOk()->assertJsonPath('batch.status', 'processing');
        $this->postJson($url.'/start', ['files' => $ids])->assertOk();
        $jobs = Queue::pushed(ProcessReimbursementInvoiceGroup::class);
        $this->assertCount(42, $jobs);
        $this->assertEqualsCanonicalizing($ids, $jobs->flatMap(fn ($job) => $job->fileIds)->all());
        Queue::assertNotPushed(ProcessReimbursementInvoice::class);
        Queue::assertNotPushed(NotifyReimbursementDraftsReady::class);
        $result = ['status' => 'completed', 'items' => [['id' => '1-1', 'page' => 1, 'type' => '差旅交通', 'category' => '交通费', 'description' => '客票', 'amount' => '1.00']], 'issues' => []];
        $recognizer = $this->mock(ReimbursementEvidenceRecognition::class);
        $recognizer->shouldReceive('recognizeTextGroup')->times(42)->andReturnUsing(fn ($attachments) => array_fill_keys(array_keys($attachments), $result));
        foreach ($jobs as $job) {
            $job->handle($recognizer, $service);
        }
        $draft = ReimbursementDraft::sole();
        $this->assertCount(500, $draft->payload['items']);
        $this->assertSame(500, ReimbursementUpload::where('draft_id', $draft->id)->count());
        $reviewer = User::factory()->create();
        ReimbursementWorkflow::findOrFail(1)->update(['definition' => ['nodes' => [['name' => '审批', 'mode' => 'any', 'people' => [$reviewer->id]]], 'cc' => [], 'triggers' => []]]);
        $payload = [...$draft->payload, 'note' => '出差'];
        $payload['items'][499]['amount'] = '2.50';
        $this->putJson('/reimbursements/drafts/'.$draft->id, ['revision' => 1, 'payload' => $payload])->assertOk();
        $this->postJson('/reimbursements', [...$payload, 'submission_key' => (string) Str::uuid(), 'draft_id' => $draft->id, 'draft_revision' => 2])
            ->assertCreated()->assertJsonCount(500, 'record.items')->assertJsonPath('record.total_cents', 50150);

    }

    public function test_provider_busy_defers_only_remaining_files_without_switching_modes(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $first = $this->recognized($batch);
        $last = $this->recognized($batch);
        $first->update(['status' => 'queued']);
        $last->update(['status' => 'queued']);
        $result = ['status' => 'completed', 'items' => [['id' => '1-1', 'page' => 1, 'description' => '交通费', 'amount' => '15.00']], 'issues' => []];
        $recognizer = $this->mock(ReimbursementEvidenceRecognition::class);
        $response = new \Illuminate\Http\Client\Response(new Response(503, ['Retry-After' => '75'], '{"error":{"code":"no_available_upstream_account"}}'));
        $busy = InvoiceRecognitionBusy::fromFailure($response->toException(), [$first->id => $result]);
        $recognizer->shouldReceive('recognizeTextGroup')->once()->andThrow($busy);
        $recognizer->shouldReceive('recognizeSinglePageGroup')->once()->andThrow($response->toException());
        $recognizer->shouldReceive('recognizeTextGroup')->once()->andReturn([$last->id => $result]);
        $service = app(ReimbursementBatchService::class);
        (new ProcessReimbursementInvoiceGroup($batch->id, [$first->id, $last->id], true))->handle($recognizer, $service);
        Queue::assertPushed(ProcessReimbursementInvoiceGroup::class, fn ($job) => $job->fileIds === [$last->id] && $job->textFirst && $job->delay->getTimestamp() >= now()->getTimestamp() + 74);
        (new ProcessReimbursementInvoiceGroup($batch->id, [$last->id]))->handle($recognizer, $service);
        Queue::assertPushed(ProcessReimbursementInvoiceGroup::class, fn ($job) => $job->fileIds === [$last->id] && ! $job->textFirst);
        Queue::assertNotPushed(ProcessReimbursementInvoice::class);
        $this->assertSame('recognized', $first->fresh()->status);
        $this->assertSame('queued', $last->fresh()->status);
        $this->assertSame('processing', $batch->fresh()->status);
        Queue::pushed(ProcessReimbursementInvoiceGroup::class)->first()->handle($recognizer, $service);
        $this->assertSame('completed', $batch->fresh()->status);
    }

    public function test_individual_capacity_waits_outlast_normal_retries_and_preserve_page_progress(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $file = $this->recognized($batch);
        $progress = ['done_pages' => [1]];
        $file->update(['status' => 'processing', 'result' => ['recognition' => $progress]]);
        $recognizer = $this->mock(ReimbursementEvidenceRecognition::class);
        $result = ['status' => 'completed', 'items' => [['id' => '1-1', 'description' => '交通费', 'amount' => '15.00', 'page' => 1]], 'issues' => []];
        $recognizer->shouldReceive('recognize')->withArgs(fn ($stored, $prev, $batch) => $prev === $progress && $batch)->times(5)
            ->andThrow(RateLimitedException::forProvider('aimon'));
        $recognizer->shouldReceive('recognize')->once()->andReturn($result);
        $job = new ProcessReimbursementInvoice($file->id);
        $service = app(ReimbursementBatchService::class);
        for ($i = 1; $i <= 5; $i++) {
            $job->handle($recognizer, $service);
            $job = Queue::pushed(ProcessReimbursementInvoice::class)->last();
            $this->assertSame(min($i, 4), $job->capacityDeferrals);
            $this->assertTrue($job->delay->isFuture());
            $this->assertSame('processing', $file->fresh()->status);
        }
        $job->handle($recognizer, $service);
        $this->assertSame('completed', $batch->fresh()->status);
        foreach ([400, 401, 503] as $status) {
            $response = new \Illuminate\Http\Client\Response(new Response($status));
            $this->assertNull(InvoiceRecognitionBusy::fromFailure($response->toException()));
        }
    }

    public function test_scoped_recovery_fills_only_empty_rows_and_preserves_reviews_and_edits(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $files = collect(range(1, 4))->map(function () use ($batch) {
            $file = $this->recognized($batch, reviewed: false);
            $file->update(['status' => 'failed', 'sha256' => hash('sha256', $file->id)]);

            return $file;
        });
        app(ReimbursementBatchService::class)->finish($batch);
        $draft = ReimbursementDraft::sole();
        $payload = $draft->payload;
        $payload['note'] = '人工修改';
        foreach ($payload['items'] as &$row) {
            if ($row['attachments'] === [$files[1]->upload_id]) {
                $row['amount'] = '88.00';
            }
        }
        unset($row);
        $draft->update(['payload' => $payload, 'revision' => 3]);
        ReimbursementUpload::whereKey($files[2]->upload_id)->update(['evidence_status' => 'reviewed']);
        $result = ['status' => 'completed', 'items' => [['id' => '1-1', 'description' => '住宿费', 'amount' => '100.00', 'page' => 1, 'category' => '住宿费']], 'issues' => []];
        $action = app(RecoverReimbursementInvoice::class);
        $this->assertSame('protected', $action->apply($batch, $files[3]->id, str_repeat('0', 64), $result));
        foreach (['filled', 'kept_edit', 'protected'] as $i => $outcome) {
            $file = $files[$i];
            $this->assertSame($outcome, $action->apply($batch, $file->id, $file->sha256, $result));
            $this->assertSame('protected', $action->apply($batch, $file->id, $file->sha256, $result));
        }
        $after = $draft->fresh();
        $this->assertSame(4, $after->revision);
        $this->assertSame('人工修改', $after->payload['note']);
        foreach ($payload['items'] as $i => $old) {
            $new = $after->payload['items'][$i];
            if ($old['attachments'] === [$files[0]->upload_id]) {
                $this->assertSame('100.00', $new['amount']);
                $this->assertSame($old['attachments'], $new['attachments']);
            } else {
                $this->assertSame($old, $new);
            }
        }
        $this->assertFalse($files[1]->fresh()->reviewed);
    }

    public function test_group_job_preserves_successes_and_requeues_only_unprocessed_originals(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $success = $this->recognized($batch);
        $remaining = $this->recognized($batch);
        $success->update(['status' => 'queued']);
        $remaining->update(['status' => 'queued']);
        $recognizer = $this->mock(ReimbursementEvidenceRecognition::class);
        $recognizer->shouldReceive('recognizeSinglePageGroup')->once()->andReturn([
            $success->id => ['status' => 'completed', 'items' => [['id' => '1-1', 'page' => 1, 'description' => '交通费', 'amount' => '15.00']], 'issues' => []],
        ]);
        $job = new ProcessReimbursementInvoiceGroup($batch->id, [$success->id, $remaining->id]);
        $service = app(ReimbursementBatchService::class);
        $job->handle($recognizer, $service);
        Queue::assertPushed(ProcessReimbursementInvoice::class, fn ($single) => $single->fileId === $remaining->id);
        $this->assertSame('processing', $batch->fresh()->status);
        $job->failed(new \RuntimeException);
        Queue::assertNotPushed(ProcessReimbursementInvoice::class, fn ($single) => $single->fileId === $success->id);
        (new ProcessReimbursementInvoice($remaining->id))->failed(new \RuntimeException);
        $items = ReimbursementDraft::sole()->payload['items'];
        $this->assertEqualsCanonicalizing(['15.00', ''], array_column($items, 'amount'));
        $this->assertEqualsCanonicalizing([$success->upload_id, $remaining->upload_id], collect($items)->pluck('attachments.0')->all());
    }

    public function test_reconcile_restores_failed_and_empty_pdfs_then_owner_reviews_and_submits_originals(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'attention']);
        $reviewer = User::factory()->create();
        ReimbursementWorkflow::findOrFail(1)->update(['definition' => ['nodes' => [['name' => '审批', 'mode' => 'any', 'people' => [$reviewer->id]]], 'cc' => [], 'triggers' => []]]);
        $ids = [];
        foreach (['failed', 'recognized'] as $status) {
            $file = $this->recognized($batch);
            $file->update(['status' => $status, 'result' => ['sources' => [], 'recognition' => ['status' => 'completed']]]);
            $upload = ReimbursementUpload::findOrFail($file->upload_id);
            $bytes = '%PDF-test-'.$status;
            $stored = StoredAttachment::findOrFail($upload->stored_attachment_id);
            $stored->update(['disk' => 'local', 'object_key' => $file->id, 'sha256' => hash('sha256', $bytes), 'size' => strlen($bytes)]);
            Storage::disk('local')->put($file->id, $bytes);
            $ids[] = $upload->id;
        }
        $this->artisan('reimbursements:reconcile-batches')->assertSuccessful();
        $this->artisan('reimbursements:reconcile-batches')->assertSuccessful();
        $draft = ReimbursementDraft::sole();
        $this->assertCount(2, $draft->payload['items']);
        $this->assertEqualsCanonicalizing($ids, collect($draft->payload['items'])->pluck('attachments.0')->all());
        $this->assertSame(['', ''], array_column($draft->payload['items'], 'amount'));
        $this->actingAs($this->owner)->getJson('/reimbursements/drafts/'.$draft->id)->assertJsonPath('draft.batch_pending_review', 2);
        $items = array_map(fn ($row) => [...$row, 'description' => '业务出差', 'amount' => '10.00'], $draft->payload['items']);
        $data = [...$draft->payload, 'items' => $items, 'note' => '业务出差', 'draft_id' => $draft->id, 'draft_revision' => $draft->revision, 'submission_key' => (string) Str::uuid(), 'batch_review_confirmed' => true];
        $this->postJson('/reimbursements', $data)->assertUnprocessable();
        foreach ($ids as $id) {
            $this->postJson('/reimbursements/uploads/'.$id.'/evidence/review')->assertOk();
        }
        $version = $this->postJson('/reimbursements', $data)->assertCreated()->json('record');
        $draftId = $this->postJson($version['url'].'/withdraw')->assertOk()->json('record.withdrawal_draft_id');
        $restored = ReimbursementDraft::findOrFail($draftId);
        $this->assertEqualsCanonicalizing($ids, collect($restored->payload['items'])->pluck('attachments.0')->all());
        $this->postJson('/reimbursements', [...$restored->payload, 'manual_submission' => true, 'submission_key' => (string) Str::uuid(),
            'draft_id' => $draftId, 'draft_revision' => $restored->revision])->assertCreated()->assertJsonPath('record.number', 2);
    }

    public function test_reconciliation_leaves_originals_already_used_in_manual_drafts_alone(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'attention']);
        $file = $this->recognized($batch);
        $file->update(['status' => 'failed']);
        $draft = ReimbursementDraft::create(['id' => (string) Str::uuid(), 'user_id' => $this->owner->id, 'payload' => ['items' => [['attachments' => [$file->upload_id]]]]]);
        ReimbursementUpload::whereKey($file->upload_id)->update(['draft_id' => $draft->id]);
        $this->artisan('reimbursements:reconcile-batches')->assertSuccessful();
        $this->assertSame($draft->id, ReimbursementDraft::sole()->id);
        $this->assertSame($draft->id, ReimbursementUpload::find($file->upload_id)->draft_id);
    }

    public function test_subscribed_batch_sends_one_trial_reminder_only_after_all_drafts_exist(): void
    {
        config(['wechat.notify.enabled' => true, 'wechat.appid' => 'test', 'wechat.secret' => 'test', 'wechat.notify.templates.reimbursement_result.id' => 'result']);
        DB::table('wechat_account_bindings')->insert(['user_id' => $this->owner->id, 'appid' => 'test', 'openid' => hash('sha256', 'owner'), 'openid_encrypted' => Crypt::encryptString('owner'), 'version' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id]);
        $file = $this->recognized($batch);
        $file->update(['status' => 'uploaded']);
        $service = app(ReimbursementBatchService::class);
        $service->start($batch, [$file->id], true);
        $service->finish($batch);
        Queue::assertNotPushed(NotifyReimbursementDraftsReady::class);
        $file->update(['status' => 'recognized']);
        $this->recognized($batch, '加油费');
        $service->finish($batch);
        $service->finish($batch);
        Queue::assertPushed(NotifyReimbursementDraftsReady::class, 1);
        Http::fake(['*/cgi-bin/token*' => Http::response(['access_token' => 'test']), '*/subscribe/send*' => Http::response(['errcode' => 0])]);
        $job = new NotifyReimbursementDraftsReady($batch->id);
        $job->handle(app(WechatClient::class));
        $job->handle(app(WechatClient::class));
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/subscribe/send') && $request['touser'] === 'owner' && $request['miniprogram_state'] === 'trial' && $request['page'] === 'pages/login/login?notice=drafts' && str_contains($request['data']['thing5']['value'], '1份'));
        $this->assertSame('sent', $batch->fresh()->draft_notice_status);
        $this->assertDatabaseCount('reimbursements', 0);
    }

    public function test_disabled_feature_and_unprivileged_access(): void
    {
        config(['reimbursements.batch_enabled' => false]);
        $this->actingAs($this->owner)->getJson('/reimbursements/batches')->assertStatus(503);
        config(['reimbursements.batch_enabled' => true]);
        $this->actingAs(User::factory()->create())->getJson('/reimbursements/batches')->assertForbidden();
    }

    private function restoreHistoricalSibling(ReimbursementBatchFile $original, ReimbursementBatchFile $siblingFile): void
    {
        $draft = ReimbursementDraft::findOrFail($original->fresh()->draft_id);
        [$siblingItems, $originalItems] = collect($draft->payload['items'])->partition(fn ($row) => in_array($siblingFile->upload_id, $row['attachments'], true));
        $sibling = $draft->replicate();
        $sibling->fill(['id' => (string) Str::uuid(), 'payload' => [...$draft->payload, 'items' => $siblingItems->values()->all()]])->save();
        $draft->update(['payload' => [...$draft->payload, 'items' => $originalItems->values()->all()]]);
        $siblingFile->update(['draft_id' => $sibling->id]);
        ReimbursementUpload::whereKey($siblingFile->upload_id)->update(['draft_id' => $sibling->id]);
    }

    public function test_more_than_500_candidates_stay_in_one_draft_with_all_originals(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $service = app(ReimbursementBatchService::class);
        $ids = [];
        foreach ([100, 100, 100, 100, 100, 1] as $count) {
            $file = $this->recognized($batch);
            $ids[] = $file->upload_id;
            $items = array_map(fn ($n) => ['id' => '1-'.$n, 'page' => 1, 'description' => '交通', 'amount' => '1.00'], range(1, $count));
            $service->recordRecognition($file, $file->upload, ['status' => 'completed', 'items' => $items, 'issues' => []]);
        }
        $service->finish($batch);
        $draft = ReimbursementDraft::sole();
        $this->assertCount(501, $draft->payload['items']);
        $this->assertEqualsCanonicalizing($ids, collect($draft->payload['items'])->pluck('attachments.0')->unique()->values()->all());
    }

    public function test_single_original_can_supply_100_items_but_not_101(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $file = $this->recognized($batch);
        $items = array_map(fn ($n) => ['id' => '1-'.$n, 'page' => 1, 'description' => '交通', 'amount' => '1.00'], range(1, 100));
        $result = ['status' => 'completed', 'items' => $items, 'issues' => []];
        $service = app(ReimbursementBatchService::class);
        $service->recordRecognition($file, $file->upload, $result);
        $service->finish($batch);
        $this->assertCount(100, ReimbursementDraft::sole()->payload['items']);
        $this->expectException(\UnexpectedValueException::class);
        $service->recordRecognition($file, $file->upload, [...$result, 'items' => [...$items, $items[0]]]);
    }
}
