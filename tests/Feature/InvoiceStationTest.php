<?php

namespace Tests\Feature;

use App\Actions\InvoiceStationService;
use App\Ai\Agents\ReimbursementEvidenceAgent;
use App\Exceptions\InvoiceRecognitionBusy;
use App\Jobs\RecognizeStationInvoice;
use App\Jobs\RecognizeStationInvoiceGroup;
use App\Models\InvoiceStationItem;
use App\Models\Permission;
use App\Models\ReimbursementBatch;
use App\Models\ReimbursementBatchFile;
use App\Models\ReimbursementDraft;
use App\Models\ReimbursementUpload;
use App\Models\ReimbursementWorkflow;
use App\Models\Role;
use App\Models\StoredAttachment;
use App\Models\User;
use App\Support\InvoiceMemoryWorkspace;
use App\Support\ReimbursementEvidenceRecognition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\UnableToDeleteFile;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

class InvoiceStationTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/reimbursements/invoice-station';

    private const PDF = '%PDF-1.4 station original';

    private User $owner;

    private User $reviewer;

    private InvoiceStationService $station;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['reimbursements.invoice_station_enabled' => true, 'services.business_files.disk' => 'local']);
        Storage::fake('local')->buildTemporaryUploadUrlsUsing(fn (string $path): array => [
            'url' => 'https://bucket.volces.com/'.$path, 'headers' => ['Content-Type' => ['application/pdf'], 'Host' => 'bucket.volces.com', 'Cookie' => 'omit', 'X-CSRF-TOKEN' => 'omit'],
        ]);
        Queue::fake();
        $this->owner = User::factory()->create();
        $role = Role::create(['name' => 'station-owner', 'label' => '业务员']);
        $role->permissions()->attach(Permission::firstOrCreate(['key' => 'reimbursements.submit'], ['module' => 'reimbursements', 'action' => 'submit', 'label' => '提交']));
        $this->owner->roles()->attach($role);
        $this->reviewer = User::factory()->create();
        ReimbursementWorkflow::findOrFail(1)->update(['definition' => ['nodes' => [['name' => '审批', 'mode' => 'any', 'people' => [$this->reviewer->id]]], 'cc' => [], 'triggers' => []]]);
        $this->station = app(InvoiceStationService::class);
        $this->actingAs($this->owner);
    }

    private function reserve(string $name = '发票.pdf', string $bytes = self::PDF): array
    {
        $data = ['id' => (string) Str::uuid(), 'name' => $name, 'size' => strlen($bytes), 'mime' => str_ends_with($name, '.png') ? 'image/png' : 'application/pdf'];
        $this->postJson(self::BASE.'/uploads/reserve', ['files' => [$data]])->assertOk()->assertJsonPath('files.0.confirmed', false)
            ->assertJsonPath('files.0.url', 'https://bucket.volces.com/invoice-station/'.$this->owner->id.'/'.$data['id'].'.upload')
            ->assertJsonPath('files.0.headers', ['Content-Type' => 'application/pdf']);

        return $data;
    }

    private function original(string $bytes = self::PDF, string $name = '发票.pdf'): InvoiceStationItem
    {
        $file = $this->reserve($name, $bytes);
        $item = InvoiceStationItem::findOrFail($file['id']);
        Storage::disk('local')->put($item->object_key.'.upload', $bytes);
        $this->postJson(self::BASE.'/uploads/confirm', ['files' => [$item->id]])->assertOk()->assertJsonPath('files.0.confirmed', true);

        return $item->refresh();
    }

    private function line(string $amount = '33.51'): array
    {
        return ['amount' => $amount, 'category' => '交通费', 'summary' => '市内出行', 'occurred_on' => '2026-11-08', 'voucher_label' => '微信支付', 'invoice_number' => 'X-123'];
    }

    private function recognitionResult(string $number = 'A1'): array
    {
        return ['status' => 'completed', 'items' => [['id' => '1-1', 'page' => 1, 'type' => '加油费', 'amount' => '12.50',
            'invoice_date' => null, 'description' => '汽油', 'number' => $number, 'voucher_label' => '电子发票']], 'issues' => []];
    }

    private function ready(string $suffix = ''): InvoiceStationItem
    {
        $item = $this->original(self::PDF.$suffix);
        $this->station->recordRecognition($item, $this->recognitionResult('A1'.$suffix));

        return $item->refresh();
    }

    private function draft(InvoiceStationItem ...$items): ReimbursementDraft
    {
        $id = $this->postJson(self::BASE.'/drafts', ['item_ids' => array_column($items, 'id')])->assertCreated()
            ->assertJsonPath('draft.unread', false)->json('draft_id');

        return ReimbursementDraft::findOrFail($id);
    }

    private function submission(ReimbursementDraft $draft): array
    {
        return [...$draft->payload, 'draft_id' => $draft->id, 'draft_revision' => $draft->revision,
            'note' => '出差', 'submission_key' => (string) Str::uuid()];
    }

    public function test_draft_pdfs_do_not_submit_release_or_rerecognize_station_items(): void
    {
        $first = $this->ready('first');
        $second = $this->ready('second');
        $draft = $this->draft($first, $second);
        $before = $first->fresh()->getRawOriginal();
        $url = '/reimbursements/drafts/'.$draft->id;
        $link = $this->getJson($url)->assertOk()->assertJsonPath('draft.batch_source', 'invoice_station')->json('draft.voucher_pdfs_url');
        $this->postJson($link, ['revision' => $draft->revision])->assertOk()
            ->assertJsonCount(1, 'voucher_pdfs')->assertJsonPath('voucher_pdfs.0.original_count', 2)
            ->assertJsonPath('voucher_pdfs.0.category', '加油费')->assertJsonPath('voucher_pdfs.0.status', 'pending');
        $this->assertSame($before, $first->fresh()->getRawOriginal());
        $this->assertSame('in_draft', $second->fresh()->reimbursement_status);
        $this->assertDatabaseCount('reimbursement_versions', 0);
    }

    public function test_reserve_confirm_idempotency_content_validation_private_preview_and_duplicates(): void
    {
        $file = $this->reserve();
        $path = self::BASE.'/uploads/reserve';
        $this->postJson($path, ['files' => [$file]])->assertOk();
        $this->postJson($path, ['files' => [[...$file, 'size' => 32]]])->assertConflict();
        $this->postJson($path, ['files' => [[...$file, 'name' => 'bad.png']]])->assertUnprocessable();
        $this->postJson($path, ['files' => [[...$file, 'size' => 104857601]]])->assertUnprocessable();
        $this->postJson($path, ['files' => array_fill(0, 51, $file)])->assertUnprocessable();
        $item = InvoiceStationItem::sole();
        $this->getJson(self::BASE)->assertJsonPath('records.total', 0);
        $this->getJson(self::BASE.'/'.$item->id.'/preview')->assertNotFound();
        $confirm = self::BASE.'/uploads/confirm';
        foreach (['small', str_repeat('x', $file['size'])] as $bytes) {
            Storage::disk('local')->put($item->object_key.'.upload', $bytes);
            $this->postJson($confirm, ['files' => [$item->id]])->assertOk()->assertJsonPath('files.0.confirmed', false);
        }
        $this->assertDatabaseCount('reimbursement_uploads', 0);
        Storage::disk('local')->put($item->object_key.'.upload', self::PDF);
        $second = $this->reserve('第二张.pdf');
        $other = InvoiceStationItem::findOrFail($second['id']);
        Storage::disk('local')->put($other->object_key.'.upload', self::PDF);
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($confirm, ['files' => [$item->id, $other->id]])->assertOk()->assertJsonPath('files.0.confirmed', true)->assertJsonPath('files.1.confirmed', true);
        }
        Queue::assertPushed(RecognizeStationInvoiceGroup::class, 1);
        Queue::assertPushed(RecognizeStationInvoiceGroup::class, fn ($job): bool => count($job->itemIds) === 2 && $job->connection === 'invoice_batches' && $job->queue === 'invoice-batches' && $job->afterCommit);
        $this->assertDatabaseCount('reimbursement_uploads', 2);
        $this->assertSame(hash('sha256', self::PDF), $item->refresh()->sha256);
        $this->assertNotEmpty($other->refresh()->issues);
        Storage::disk('local')->assertMissing($item->object_key.'.upload');
        $this->get(self::BASE.'/'.$item->id.'/preview')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control', 'no-store, private')->assertStreamedContent(self::PDF);
        $this->station->recordRecognition($item, $this->recognitionResult());
        $this->station->recordRecognition($other, $this->recognitionResult());
        $this->assertCount(2, $other->fresh()->issues);
        $this->assertSame('recognized', $other->fresh()->recognition_status);
        $image = $this->original("\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR".pack('NN', 1, 1)."\x08\x06\x00\x00\x00", '图片.png');
        Queue::assertPushed(RecognizeStationInvoice::class, fn ($job): bool => $job->itemId === $image->id);
        $this->get(self::BASE.'/'.$image->id.'/preview')->assertHeader('Content-Type', 'image/png');
    }

    public function test_owner_scope_permissions_feature_flag_and_workspace(): void
    {
        $item = $this->ready();
        foreach (['workspace', 'options'] as $endpoint) {
            $this->getJson('/reimbursements/'.$endpoint)->assertOk()->assertJsonPath('invoice_station_enabled', true)
                ->assertJsonPath('station_available', 1)->assertJsonPath('station_available_cents', 1250)->assertJsonPath('station_processing', 0);
        }
        $second = User::factory()->create();
        $second->roles()->attach($this->owner->roles->first());
        $this->actingAs($second)->getJson(self::BASE)->assertOk()->assertJsonPath('summary.available_count', 0)->assertJsonCount(0, 'records.data');
        $this->getJson(self::BASE.'/'.$item->id.'/preview')->assertNotFound();
        $this->putJson(self::BASE.'/'.$item->id, ['revision' => 0, ...$this->line()])->assertConflict();
        $this->postJson(self::BASE.'/drafts', ['item_ids' => [$item->id]])->assertConflict();
        $this->postJson(self::BASE.'/uploads/confirm', ['files' => [$item->id]])->assertNotFound();
        $this->actingAs($this->reviewer)->getJson(self::BASE)->assertForbidden();
        foreach (['cashier', 'timebook_operator'] as $role) {
            $user = User::factory()->create();
            $user->roles()->attach([$this->owner->roles->first()->id, Role::firstOrCreate(['name' => $role], ['label' => $role])->id]);
            $this->actingAs($user)->getJson(self::BASE)->assertForbidden();
            $this->getJson(self::BASE.'/'.$item->id.'/preview')->assertForbidden();
        }
        config(['reimbursements.invoice_station_enabled' => false]);
        $this->actingAs($this->owner)->getJson(self::BASE)->assertStatus(503);
        $this->getJson('/reimbursements/options')->assertJsonPath('invoice_station_enabled', false)->assertJsonPath('station_available', 0);
    }

    public function test_single_trip_summary_creates_one_local_receipt_linked_to_the_station_original(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aKAAAAABJRU5ErkJggg==');
        $item = $this->original($png, '出行.png');
        $this->mock(InvoiceMemoryWorkspace::class)->shouldReceive('run')->once()->andReturnUsing(fn ($callback) => $callback(Storage::disk('local')->path('')));
        Process::fake(['*read_toll_summary.py*' => Process::result(output: json_encode([
            'number' => '0123456789012345', 'amount' => '284.49', 'total' => '284.49', 'date' => '2026-11-07',
        ]))]);
        ReimbursementEvidenceAgent::fake()->preventStrayPrompts();

        (new RecognizeStationInvoice($item->id))->handle(app(ReimbursementEvidenceRecognition::class), $this->station);

        $this->assertSame('recognized', $item->refresh()->recognition_status);
        $this->assertSame(28449, $item->amount_cents);
        $this->assertSame(1, $item->item_count);
        $this->assertSame('0123456789012345', $item->invoice_number);
        $this->assertSame('高速过路费', $item->category);
        $this->assertNull($item->occurred_on);
        $this->assertStringContainsString('2026-11-07', $item->summary);
        $rows = $this->draft($item)->payload['items'];
        $this->assertCount(1, $rows);
        $this->assertSame('284.49', $rows[0]['amount']);
        $this->assertSame('receipt', $rows[0]['kind']);
        $this->assertSame([$item->upload_id], $rows[0]['attachments']);
        $this->assertSame('1-1', $rows[0]['evidence_source']['candidate_id']);
        ReimbursementEvidenceAgent::assertNeverPrompted();
    }

    public function test_pdf_group_capacity_fallback_continuation_and_lodging_normalization(): void
    {
        $first = $this->original();
        $second = $this->original(self::PDF.'2');
        $reader = Mockery::mock(ReimbursementEvidenceRecognition::class);
        $reader->shouldReceive('recognizeTextGroup')->once()->andThrow(new InvoiceRecognitionBusy(new \RuntimeException, [$first->id => $this->recognitionResult()]));
        (new RecognizeStationInvoiceGroup([$first->id, $second->id]))->handle($reader, $this->station);
        $this->assertSame(1250, $first->fresh()->amount_cents);
        Queue::assertPushed(RecognizeStationInvoiceGroup::class, fn ($job): bool => $job->itemIds === [$second->id] && $job->deferrals === 1 && $job->delay !== null);
        $reader->shouldReceive('recognizeTextGroup')->once()->andReturn([]);
        (new RecognizeStationInvoiceGroup([$second->id]))->handle($reader, $this->station);
        Queue::assertPushed(RecognizeStationInvoiceGroup::class, fn ($job): bool => $job->itemIds === [$second->id] && $job->visual);
        $reader->shouldReceive('recognizeSinglePageGroup')->once()->andReturn([]);
        (new RecognizeStationInvoiceGroup([$second->id], visual: true))->handle($reader, $this->station);
        Queue::assertPushed(RecognizeStationInvoice::class, 1);
        $lodging = app(ReimbursementEvidenceRecognition::class)->normalize(['items' => [[
            'page' => 6, 'region' => '整页', 'kind' => 'invoice', 'type' => '住宿费', 'lodging_nights' => 2, 'amount' => '420.00',
            'date' => '2026-12-19', 'number' => 'H1', 'status' => 'issued', 'currency' => 'CNY', 'description' => '住宿',
            'uncertain' => false, 'warnings' => [],
        ]], 'page_issues' => []], [6]);
        $progress = [...$this->recognitionResult(), 'status' => 'processing', 'pages' => 6, 'done_pages' => range(1, 5)];
        $reader->shouldReceive('recognize')->once()->with(Mockery::type(StoredAttachment::class), [], true)->andReturn($progress);
        $reader->shouldReceive('recognize')->once()->with(Mockery::type(StoredAttachment::class), $progress, true)
            ->andReturn(['status' => 'completed', 'items' => [...$progress['items'], ...$lodging['items']], 'issues' => []]);
        $job = new RecognizeStationInvoice($second->id);
        $job->handle($reader, $this->station);
        $this->assertSame('processing', $second->fresh()->recognition_status);
        $job->handle($reader, $this->station);
        $this->assertSame(21250, $second->refresh()->amount_cents);
        $this->assertSame(2, $second->item_count);
        $this->assertSame('多类费用', $second->category);
        $this->assertSame('2026-12-19', $second->occurred_on->toDateString());
        $this->assertStringContainsString('相同发票号码', implode('', $second->issues));
        $this->getJson(self::BASE.'?'.http_build_query(['month' => '2026-12', 'category' => '多类费用', 'sort' => 'amount_desc', 'q' => '汽油']))->assertOk()
            ->assertJsonPath('records.total', 1)->assertJsonPath('summary.available_cents', 22500)->assertJsonCount(2, 'records.data.0.items');
    }

    public function test_visual_fallback_groups_five_originals_and_incomplete_files_do_not_inflate_totals(): void
    {
        $files = collect(range(1, 6))->map(fn (int $n): InvoiceStationItem => $this->original(self::PDF.$n));
        $reader = Mockery::mock(ReimbursementEvidenceRecognition::class);
        $reader->shouldReceive('recognizeTextGroup')->once()->andReturn([]);
        (new RecognizeStationInvoiceGroup($files->pluck('id')->all()))->handle($reader, $this->station);
        $groups = Queue::pushed(RecognizeStationInvoiceGroup::class)->filter(fn ($job): bool => $job->visual);
        $this->assertSame([5, 1], $groups->map(fn ($job): int => count($job->itemIds))->values()->all());
        $this->assertEqualsCanonicalizing($files->pluck('id')->all(), $groups->flatMap(fn ($job): array => $job->itemIds)->all());
        $incomplete = $this->recognitionResult();
        $incomplete['items'][] = [...$incomplete['items'][0], 'id' => '1-2', 'number' => 'A2', 'amount' => null];
        $reader->shouldReceive('recognizeSinglePageGroup')->once()->andReturn([$files->first()->id => $incomplete]);
        $groups->first(fn ($job): bool => in_array($files->first()->id, $job->itemIds, true))->handle($reader, $this->station);
        $item = $files->first()->refresh();
        $this->assertSame('attention', $item->recognition_status);
        $this->assertSame(2, $item->item_count);
        $this->assertNull($item->amount_cents);
        $this->getJson(self::BASE)->assertOk()->assertJsonPath('summary.available_cents', 0);
        $this->putJson(self::BASE.'/'.$item->id, ['revision' => 0, 'items' => [$this->line('12.50'), $this->line('1.05')]])
            ->assertOk()->assertJsonPath('item.amount_cents', 1355);
        $this->getJson(self::BASE)->assertOk()->assertJsonPath('summary.available_cents', 1355);
    }

    public function test_reviewed_sources_retain_their_actual_page_and_check_secondary_numbers_across_files(): void
    {
        $item = $this->original();
        $result = $this->recognitionResult();
        $result['items'][] = [...$result['items'][0], 'id' => '6-1', 'page' => 6, 'number' => 'A6'];
        $this->station->recordRecognition($item, $result);
        $lines = [
            [...$this->line('12.00'), 'id' => '6-1', 'invoice_number' => 'H6'],
            [...$this->line('4.11'), 'id' => '1-1', 'invoice_number' => 'H1'],
        ];
        $this->putJson(self::BASE.'/'.$item->id, ['revision' => 0, 'items' => $lines])->assertOk()
            ->assertJsonPath('item.manual_items.0.id', '6-1')->assertJsonPath('item.invoice_number', 'H6');
        $other = $this->ready('other');
        $this->putJson(self::BASE.'/'.$other->id, ['revision' => 0, ...$this->line(), 'invoice_number' => 'H1'])
            ->assertOk()->assertJsonPath('item.recognition_status', 'recognized')->assertJsonCount(1, 'item.issues');
        $draft = $this->draft($item);
        $this->assertSame('6-1', $draft->payload['items'][0]['evidence_source']['candidate_id']);
        $this->assertSame('A6', $item->fresh()->recognition_result['items'][1]['number']);
        $this->postJson('/reimbursements', $this->submission($draft))->assertCreated()->assertJsonPath('record.total_cents', 1611);
    }

    public function test_pagination_reports_filtered_month_total_and_unfiltered_owner_totals(): void
    {
        InvoiceStationItem::factory()->count(21)->create([
            'user_id' => $this->owner->id, 'recognition_status' => 'recognized', 'category' => '交通费',
            'occurred_on' => '2026-10-03', 'amount_cents' => 101,
        ]);
        InvoiceStationItem::factory()->create(['user_id' => $this->owner->id, 'recognition_status' => 'queued']);
        $this->getJson(self::BASE.'?month=2026-10&page=2&sort=uploaded_desc')->assertOk()
            ->assertJsonPath('records.total', 21)->assertJsonCount(1, 'records.data')
            ->assertJsonPath('month_totals.2026-10.count', 21)->assertJsonPath('month_totals.2026-10.cents', 2121)
            ->assertJsonPath('summary.available_count', 22)->assertJsonPath('summary.processing_count', 1);
        $this->getJson(self::BASE.'?month=2026-13')->assertUnprocessable();
    }

    public function test_500_originals_can_be_selected_saved_and_submitted_together_after_grouped_uploads(): void
    {
        $this->freezeTime();
        $files = collect(range(1, 500))->map(fn (int $i): array => [
            'id' => (string) Str::uuid(), 'name' => $i.'.pdf', 'mime' => 'application/pdf',
            'size' => strlen(self::PDF.$i),
        ]);
        foreach ($files->chunk(50) as $group) {
            $this->postJson(self::BASE.'/uploads/reserve', ['files' => $group->values()->all()])->assertOk();
            foreach ($group as $file) {
                Storage::disk('local')->put('invoice-station/'.$this->owner->id.'/'.$file['id'].'.upload', self::PDF.pathinfo($file['name'], PATHINFO_FILENAME));
            }
            foreach ($group->chunk(10) as $chunk) {
                $this->postJson(self::BASE.'/uploads/confirm', ['files' => $chunk->pluck('id')->all()])
                    ->assertOk()->assertJsonCount(10, 'files')->assertJsonMissing(['confirmed' => false]);
            }
        }
        $ids = $files->pluck('id')->all();
        foreach (InvoiceStationItem::whereKey($ids)->get() as $item) {
            $this->station->recordRecognition($item, $this->recognitionResult($item->original_name));
        }
        $this->postJson(self::BASE.'/drafts', ['item_ids' => [...$ids, (string) Str::uuid()]])
            ->assertUnprocessable()->assertJsonValidationErrors('item_ids');
        $this->assertDatabaseCount('reimbursement_drafts', 0);
        $this->assertSame(500, InvoiceStationItem::where('reimbursement_status', 'available')->count());

        $id = $this->postJson(self::BASE.'/drafts', ['item_ids' => $ids])
            ->assertCreated()->assertJsonCount(500, 'draft.payload.items')->json('draft_id');
        $draft = ReimbursementDraft::findOrFail($id);
        $this->assertDatabaseCount('reimbursement_drafts', 1);
        $this->assertSame(500, ReimbursementUpload::where('draft_id', $id)->count());
        $this->putJson('/reimbursements/drafts/'.$id, ['revision' => 1, 'payload' => [...$draft->payload, 'note' => '出差']])->assertOk();
        $this->postJson('/reimbursements', $this->submission($draft->refresh()))
            ->assertCreated()->assertJsonCount(500, 'record.items')->assertJsonPath('record.total_cents', 625000);
        $this->assertSame(500, InvoiceStationItem::whereKey($ids)->where('reimbursement_status', 'submitted')->count());
    }

    public function test_failed_and_attention_corrections_validation_optimistic_lock_and_retry(): void
    {
        $item = $this->original();
        $url = self::BASE.'/'.$item->id;
        $data = ['revision' => 0, ...$this->line()];
        $this->putJson($url, $data)->assertConflict();
        $this->postJson($url.'/retry')->assertConflict();
        $this->postJson(self::BASE.'/drafts', ['item_ids' => [$item->id]])->assertConflict();
        (new RecognizeStationInvoice($item->id))->failed(null);
        $this->get($url.'/preview')->assertOk()->assertStreamedContent(self::PDF);
        $this->getJson(self::BASE.'?recognition=attention')->assertJsonPath('records.total', 1);
        foreach ([['amount' => '0.00'], ['amount' => '1.111'], ['amount' => '-2'], ['summary' => ' '], ['category' => '无效'],
            ['occurred_on' => '2026-02-29'], ['voucher_label' => '未知'], ['invoice_number' => str_repeat('a', 101)], ['items' => []]] as $invalid) {
            $this->putJson($url, [...$data, ...$invalid])->assertUnprocessable();
        }
        $this->putJson($url, $data)->assertOk()->assertJsonPath('item.revision', 1)->assertJsonPath('item.amount_cents', 3351)
            ->assertJsonPath('item.is_manually_edited', true)->assertJsonPath('item.recognition_status', 'recognized')
            ->assertJsonPath('item.error_message', null)->assertJsonPath('item.issues', []);
        $this->assertSame('reviewed', ReimbursementUpload::findOrFail($item->upload_id)->evidence_status);
        $this->putJson($url, $data)->assertConflict();
        $this->postJson($url.'/retry')->assertOk()->assertJsonPath('item.manual_items', null)->assertJsonPath('item.revision', 2)
            ->assertJsonPath('item.is_manually_edited', false)->assertJsonPath('item.recognition_status', 'queued');
        $this->station->recordRecognition($item, $this->recognitionResult());
        $this->assertSame('queued', $item->fresh()->recognition_status);
        $this->station->recordRecognition($item->refresh(), ['status' => 'attention', 'items' => [], 'issues' => []]);
        $this->putJson($url, [...$data, 'revision' => 2, 'occurred_on' => null])->assertOk()->assertJsonPath('item.recognition_status', 'recognized');
        $this->assertSame('reviewed', ReimbursementUpload::findOrFail($item->upload_id)->evidence_status);
        $this->deleteJson($url)->assertOk();
        $this->assertSoftDeleted($item);
        $this->getJson($url.'/preview')->assertNotFound();
        $this->putJson($url, [...$data, 'revision' => 3])->assertConflict();
    }

    public function test_failed_original_with_a_single_correction_can_be_submitted_immediately(): void
    {
        $item = $this->original();
        $reader = Mockery::mock(ReimbursementEvidenceRecognition::class);
        $reader->shouldReceive('recognize')->once()->andThrow(new InvoiceRecognitionBusy(new \RuntimeException));
        $job = new RecognizeStationInvoice($item->id);
        $job->handle($reader, $this->station);
        Queue::assertPushed(RecognizeStationInvoice::class, fn ($retry): bool => $retry->deferrals === 1 && $retry->delay !== null);
        $reader->shouldReceive('recognize')->once()->andThrow(new \UnexpectedValueException('文件不清晰'));
        $job->handle($reader, $this->station);
        $this->assertSame('failed', $item->fresh()->recognition_status);
        $this->putJson(self::BASE.'/'.$item->id, ['revision' => 0, ...$this->line('0.01')])->assertOk();
        $draft = $this->draft($item);
        $this->assertSame('0.01', $draft->payload['items'][0]['amount']);
        $this->assertSame('市内出行', $draft->payload['items'][0]['description']);
        $this->assertSame('completed', ReimbursementBatch::findOrFail($draft->batch_id)->status);
        $this->postJson('/reimbursements', $this->submission($draft))->assertCreated()->assertJsonPath('record.total_cents', 1);
    }

    public function test_station_selection_reuses_reviewed_values_and_distinguishes_later_uploads_without_new_recognition(): void
    {
        $edited = $this->ready('edited');
        $recognized = $this->ready('recognized');
        $this->putJson(self::BASE.'/'.$edited->id, ['revision' => 0, 'items' => [$this->line('67.89')]])->assertOk();
        Queue::fake();
        $response = $this->postJson(self::BASE.'/drafts', ['item_ids' => [$edited->id, $recognized->id]])->assertCreated()
            ->assertJsonPath('draft.batch_source', 'invoice_station')->assertJsonPath('draft.manual_review_count', 0);
        $draft = ReimbursementDraft::findOrFail($response->json('draft_id'));
        $url = '/reimbursements/drafts/'.$draft->id;
        $this->getJson('/reimbursements/workspace')->assertJsonPath('has_station_drafts', true);
        $this->getJson('/reimbursements/drafts')->assertJsonPath('records.data.0.batch_source', 'invoice_station');
        $opened = $this->getJson($url)->assertJsonPath('draft.batch_source', 'invoice_station');
        $rows = collect($opened->json('draft.payload.items'))->keyBy('attachments.0.id');
        $this->assertSame('67.89', $rows[$edited->upload_id]['amount']);
        $this->assertSame('市内出行', $rows[$edited->upload_id]['description']);
        $this->assertSame('reviewed', $rows[$edited->upload_id]['attachments'][0]['evidence_status']);
        $this->assertSame('completed', $rows[$recognized->upload_id]['attachments'][0]['evidence_status']);
        $this->assertTrue($rows->every(fn (array $row): bool => $row['attachments'][0]['from_invoice_station']));
        $extra = ReimbursementUpload::factory()->create(['user_id' => $this->owner->id]);
        $payload = $draft->payload;
        $payload['items'][] = ['amount' => '', 'description' => '', 'attachments' => [$extra->id]];
        $this->putJson($url, ['revision' => $draft->revision, 'payload' => $payload])->assertOk()
            ->assertJsonPath('draft.payload.items.2.attachments.0.from_invoice_station', false);
        $this->getJson($url)->assertJsonPath('draft.manual_review_count', 1)
            ->assertJsonPath('draft.payload.items.2.attachments.0.from_invoice_station', false);
        $this->assertNull($draft->fresh()->version_id);
        Queue::assertNothingPushed();
    }

    public function test_manual_multi_line_pdf_takes_precedence_and_submits_from_existing_pc_draft_then_archives(): void
    {
        $item = $this->ready();
        $url = self::BASE.'/'.$item->id;
        $data = ['revision' => 0, 'items' => [
            ['id' => 'invalid-client-reference', ...$this->line()],
            [...$this->line('5.09'), 'category' => '高速过路费', 'summary' => '高速通行', 'invoice_number' => 'X-456',
                'occurred_on' => '2026-10-01', 'voucher_label' => '电子发票'],
        ]];
        $this->putJson($url, $data)->assertOk()->assertJsonPath('item.category', '多类费用')->assertJsonPath('item.amount_cents', 3860)
            ->assertJsonPath('item.item_count', 2)->assertJsonPath('item.summary', '市内出行')->assertJsonPath('item.occurred_on', '2026-11-08');
        $draft = $this->draft($item);
        $this->assertNotNull($draft->viewed_at);
        $this->assertSame('invoice_station', ReimbursementBatch::findOrFail($draft->batch_id)->source);
        $this->assertSame('in_draft', $item->refresh()->reimbursement_status);
        $this->assertSame($draft->id, ReimbursementUpload::findOrFail($item->upload_id)->draft_id);
        $this->assertSame('5.09', $draft->payload['items'][0]['amount']);
        $this->assertSame('市内出行', $draft->payload['items'][1]['description']);
        $this->assertSame('2026-11-08', $draft->payload['items'][1]['payment_date']);
        $this->assertSame('2026-10-01', $draft->payload['items'][0]['invoice_date']);
        $this->get('/reimbursements/create?draft='.$draft->id)->assertOk()->assertInertia(fn ($page) => $page->where('draft.id', $draft->id));
        $this->get('/reimbursements/drafts/'.$draft->id)->assertOk();
        $this->postJson(self::BASE.'/drafts', ['item_ids' => [$item->id]])->assertConflict();
        $this->assertDatabaseCount('reimbursement_drafts', 1);
        $this->putJson($url, [...$data, 'revision' => 1])->assertConflict();
        $this->postJson($url.'/retry')->assertConflict();
        $this->deleteJson($url)->assertConflict();
        $this->putJson('/reimbursements/drafts/'.$draft->id, ['revision' => 1, 'payload' => [...$draft->payload, 'note' => '实际费用']])->assertOk();
        $record = $this->postJson('/reimbursements', $this->submission($draft->refresh()))->assertCreated()->assertJsonPath('record.total_cents', 3860)->json('record');
        $this->assertSame('submitted', $item->refresh()->reimbursement_status);
        $this->assertNull($item->draft_id);
        $this->assertNotNull($item->submitted_at);
        $this->assertSame($record['id'], $item->reimbursement_version_id);
        $this->putJson($url, [...$data, 'revision' => 1])->assertConflict();
        $this->getJson(self::BASE.'?tab=in_progress')->assertJsonPath('records.data.0.version_status', 'pending');
        $this->actingAs($this->reviewer)->postJson($record['url'].'/decision', ['node_index' => 0, 'decision' => 'approve'])->assertOk();
        $this->assertSame('reimbursed', $item->refresh()->reimbursement_status);
        $this->assertNotNull($item->archived_at);
        $this->assertNotNull($item->reimbursed_at);
        $this->actingAs($this->owner)->getJson(self::BASE.'?tab=reimbursed')->assertJsonPath('summary.reimbursed_cents', 3860)
            ->assertJsonPath('records.data.0.reimbursement_code', 'BX-'.$record['reimbursement_id']);
        $this->get($url.'/preview')->assertOk()->assertStreamedContent(self::PDF);
        $this->postJson(self::BASE.'/drafts', ['item_ids' => [$item->id]])->assertConflict();
        $this->deleteJson($url)->assertConflict();
    }

    public function test_draft_removal_deletion_limits_and_submission_subset_release_only_unused_items(): void
    {
        $first = $this->ready('1');
        $second = $this->ready('2');
        $ids = ['item_ids' => [$first->id, $second->id]];
        config(['reimbursements.max_items' => 1]);
        $this->postJson(self::BASE.'/drafts', $ids)->assertUnprocessable();
        config(['reimbursements.max_items' => 500, 'reimbursements.max_submission_bytes' => 1]);
        $this->postJson(self::BASE.'/drafts', $ids)->assertUnprocessable();
        config(['reimbursements.max_submission_bytes' => 1073741824]);
        $this->assertDatabaseCount('reimbursement_batches', 0);
        $draft = $this->draft($first, $second);
        $payload = $draft->payload;
        $payload['items'] = collect($payload['items'])->where('attachments.0', $first->upload_id)->values()->all();
        $this->putJson('/reimbursements/drafts/'.$draft->id, ['revision' => 1, 'payload' => $payload])->assertOk();
        $this->assertSame('available', $second->refresh()->reimbursement_status);
        $this->assertNull(ReimbursementUpload::findOrFail($second->upload_id)->draft_id);
        $this->assertSame('in_draft', $first->refresh()->reimbursement_status);
        $this->deleteJson('/reimbursements/drafts/'.$draft->id, ['revision' => 2])->assertOk();
        $this->assertSame('available', $first->refresh()->reimbursement_status);
        $this->assertNull(ReimbursementUpload::findOrFail($first->upload_id)->draft_id);
        $this->postJson('/reimbursements/drafts', ['id' => (string) Str::uuid(), 'revision' => 0, 'payload' => $payload])->assertConflict();
        $draft = $this->draft($first, $second);
        $this->postJson('/reimbursements', [...$this->submission($draft), 'items' => $payload['items']])->assertCreated();
        $this->assertSame('submitted', $first->fresh()->reimbursement_status);
        $this->assertSame('available', $second->fresh()->reimbursement_status);
        $this->assertNull(ReimbursementUpload::findOrFail($second->upload_id)->draft_id);
    }

    /** @return array<string, array{bool}> */
    public static function withdrawalDraftStates(): array
    {
        return ['existing draft' => [false], 'deleted draft' => [true]];
    }

    #[DataProvider('withdrawalDraftStates')]
    public function test_withdrawn_station_expense_can_be_edited_and_resubmitted_without_changing_its_source(bool $deleteDraft): void
    {
        $item = $this->ready();
        $this->putJson(self::BASE.'/'.$item->id, ['revision' => 0, ...$this->line()])->assertOk();
        $original = $this->postJson('/reimbursements', $this->submission($this->draft($item)))->assertCreated()->json('record');
        $draftId = $this->postJson($original['url'].'/withdraw')->assertOk()->json('record.withdrawal_draft_id');
        $withdrawal = ReimbursementDraft::findOrFail($draftId);
        $payload = $withdrawal->payload;
        $payload['items'][0]['amount'] = '30.06';
        $payload['items'][0]['description'] = '客户拜访交通费';
        if ($deleteDraft) {
            $this->deleteJson('/reimbursements/drafts/'.$draftId, ['revision' => 1])->assertOk();
            $this->getJson($original['url'])->assertOk()->assertJsonPath('record.can_resubmit', true)
                ->assertJsonPath('record.withdrawal_draft_id', null);
            $draftId = (string) Str::uuid();
            $this->postJson('/reimbursements/drafts', ['id' => $draftId, 'revision' => 0, 'payload' => $payload])->assertCreated();
            $this->assertSoftDeleted($withdrawal);
        } else {
            $this->putJson('/reimbursements/drafts/'.$draftId, ['revision' => 1, 'payload' => $payload])->assertOk();
        }

        $this->getJson('/reimbursements/drafts/'.$draftId)->assertOk()
            ->assertJsonPath('draft.source_version_id', $original['id'])->assertJsonPath('draft.payload.items.0.amount', '30.06')
            ->assertJsonPath('draft.payload.items.0.description', '客户拜访交通费');
        $saved = ReimbursementDraft::findOrFail($draftId);
        $next = $this->postJson('/reimbursements', [...$this->submission($saved), 'manual_submission' => true])
            ->assertCreated()->assertJsonPath('record.reimbursement_id', $original['reimbursement_id'])
            ->assertJsonPath('record.number', 2)->assertJsonPath('record.total_cents', 3006)
            ->assertJsonPath('record.items.0.description', '客户拜访交通费')->assertJsonPath('record.items.0.kind', 'payment')
            ->assertJsonPath('record.items.0.voucher_label', '微信支付')->assertJsonPath('record.items.0.payment_date', '2026-11-08')
            ->assertJsonPath('record.items.0.evidence_source', $original['items'][0]['evidence_source'])
            ->assertJsonPath('record.items.0.attachments.0.id', $item->upload_id)->json('record');
        $this->assertSame($next['id'], $item->refresh()->reimbursement_version_id);
        $this->assertSame(3351, $item->amount_cents);
        $this->getJson($original['url'])->assertOk()->assertJsonPath('record.status', 'withdrawn')
            ->assertJsonPath('record.total_cents', 3351)->assertJsonPath('record.items', $original['items']);
        $this->get($original['url'].'/files/'.$item->upload_id)->assertOk()->assertStreamedContent(self::PDF);
    }

    public function test_rejected_then_withdrawn_versions_keep_download_and_zip_after_resubmission(): void
    {
        $first = $this->ready('1');
        $second = $this->ready('2');
        $draft = $this->draft($first, $second);
        $v1 = $this->postJson('/reimbursements', $this->submission($draft))->assertCreated()->json('record');
        $this->actingAs($this->reviewer)->postJson($v1['url'].'/decision', ['node_index' => 0, 'decision' => 'reject', 'note' => '修改'])->assertOk();
        $this->actingAs($this->owner)->postJson(self::BASE.'/drafts', ['item_ids' => [$first->id]])->assertConflict();
        $data = [...$draft->payload, 'reimbursement_id' => $v1['reimbursement_id'], 'expected_version' => 1,
            'note' => '重新报销', 'submission_key' => (string) Str::uuid()];
        $v2 = $this->postJson('/reimbursements', $data)->assertCreated()->json('record');
        $this->postJson($v2['url'].'/withdraw')->assertOk();
        $this->assertSame('submitted', $first->fresh()->reimbursement_status);
        $this->getJson(self::BASE.'?tab=in_progress')->assertJsonPath('records.data.0.version_status', 'withdrawn');
        $withdrawal = ReimbursementDraft::whereNull('version_id')->sole();
        $rows = collect($withdrawal->payload['items'])->where('attachments.0', $first->upload_id)->values()->all();
        $v3 = $this->postJson('/reimbursements', [...$this->submission($withdrawal), 'items' => $rows])->assertCreated()->json('record');
        $this->actingAs($this->reviewer)->postJson($v3['url'].'/decision', ['node_index' => 0, 'decision' => 'approve'])->assertOk();
        $this->assertSame($v3['id'], $first->refresh()->reimbursement_version_id);
        $this->assertSame('reimbursed', $first->reimbursement_status);
        $this->assertSame('submitted', $second->refresh()->reimbursement_status);
        $this->assertSame($v2['id'], $second->reimbursement_version_id);
        $this->assertSame($v1['reimbursement_id'], ReimbursementUpload::findOrFail($second->upload_id)->reimbursement_id);
        $this->actingAs($this->owner);
        $this->getJson(self::BASE.'?tab=in_progress')->assertJsonPath('records.data.0.current_version', false);
        foreach ([$v1, $v2] as $record) {
            $this->get($record['url'].'/files/'.$second->upload_id)->assertOk()->assertStreamedContent(self::PDF.'2');
            $path = $this->get($record['zip_url'])->assertOk()->baseResponse->getFile()->getPathname();
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path));
            $this->assertSame(2, $zip->numFiles);
            $zip->close();
            unlink($path);
        }
    }

    public function test_tos_delete_denial_preserves_private_objects_and_does_not_block_recognition_or_expiry(): void
    {
        $disk = Storage::disk('local');
        $restricted = Mockery::mock($disk)->makePartial();
        $denied = new class extends \RuntimeException
        {
            public function getAwsErrorCode(): string
            {
                return 'AccessDenied';
            }
        };
        $restricted->shouldReceive('delete')->twice()->andThrow(UnableToDeleteFile::atLocation('test.upload', '', $denied));
        Storage::set('local', $restricted);
        Log::spy();
        $item = $this->original();
        $this->assertSame('queued', $item->recognition_status);
        Queue::assertPushed(RecognizeStationInvoiceGroup::class);
        $expired = InvoiceStationItem::factory()->create(['user_id' => $this->owner->id, 'updated_at' => now()->subHours(25)]);
        $disk->put($expired->object_key.'.upload', self::PDF);
        $this->artisan('reimbursements:reconcile-batches')->assertSuccessful();
        $this->assertSoftDeleted($expired);
        $disk->assertExists([$item->object_key, $item->object_key.'.upload', $expired->object_key.'.upload']);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_station_reconciliation_preserves_deployed_batch_limits_and_timeout(): void
    {
        $routes = app('router')->getRoutes();
        $this->assertContains('throttle:240,1,batch-state', $routes->getByName('reimbursements.batches.show')->middleware());
        $this->assertContains('throttle:1000,1,batch-files', $routes->getByName('reimbursements.batches.bulk-confirm')->middleware());
        config(['reimbursements.stale_minutes' => 8]);
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id]);
        $file = ReimbursementBatchFile::factory()->create(['batch_id' => $batch->id, 'status' => 'processing', 'updated_at' => now()->subMinutes(10)]);
        $stationItem = InvoiceStationItem::factory()->create(['user_id' => $this->owner->id, 'recognition_status' => 'processing', 'updated_at' => now()->subMinutes(10)]);
        $this->artisan('reimbursements:reconcile-batches')->assertSuccessful();
        $this->assertSame('failed', $file->fresh()->status);
        $this->assertSame('processing', $stationItem->fresh()->recognition_status);
    }

    public function test_reconcile_respects_jobs_and_preserves_failed_original_for_review(): void
    {
        $stale = $this->original();
        $waiting = $this->original(self::PDF.'2');
        InvoiceStationItem::whereKey([$stale->id, $waiting->id])->update(['recognition_status' => 'processing', 'updated_at' => now()->subMinutes(21)]);
        Queue::getFacadeRoot()->queue->connection('invoice_batches')->later(100, (new RecognizeStationInvoice($waiting->id))->beforeCommit());
        $expired = InvoiceStationItem::factory()->create(['user_id' => $this->owner->id, 'updated_at' => now()->subHours(25)]);
        $unreachable = InvoiceStationItem::factory()->create(['user_id' => $this->owner->id, 'updated_at' => now()->subHours(25), 'disk' => 'station-unavailable']);
        $fresh = InvoiceStationItem::factory()->create(['user_id' => $this->owner->id]);
        Storage::disk('local')->put($expired->object_key.'.upload', self::PDF);
        $this->artisan('reimbursements:reconcile-batches')->assertSuccessful();
        $this->assertSoftDeleted($expired);
        $this->assertNotSoftDeleted($unreachable);
        Storage::disk('local')->assertMissing($expired->object_key.'.upload');
        $this->assertSame('uploading', $fresh->fresh()->recognition_status);
        $this->assertSame('processing', $waiting->fresh()->recognition_status);
        $this->assertSame('failed', $stale->refresh()->recognition_status);
        $draft = $this->draft($stale);
        $this->assertSame('attention', ReimbursementBatch::findOrFail($draft->batch_id)->status);
        $this->assertSame([$stale->upload_id], $draft->payload['items'][0]['attachments']);
        $this->get('/reimbursements/drafts/'.$draft->id.'/files/'.$stale->upload_id)->assertOk()->assertStreamedContent(self::PDF);
    }
}
