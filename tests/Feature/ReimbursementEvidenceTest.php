<?php

namespace Tests\Feature;

use App\Actions\ReimbursementDraftService;
use App\Ai\Agents\ReimbursementEvidenceAgent;
use App\Exceptions\InvoiceRecognitionBusy;
use App\Jobs\RecognizeReimbursementEvidence;
use App\Models\Permission;
use App\Models\ReimbursementUpload;
use App\Models\Role;
use App\Models\StoredAttachment;
use App\Models\User;
use App\Support\BatchInvoiceTextRecognition;
use App\Support\InvoiceMemoryWorkspace;
use App\Support\ReimbursementEvidenceRecognition;
use App\Support\ReimbursementEvidenceSources;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ReimbursementEvidenceTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'evidence-'.$user->id, 'label' => '测试']);
        $role->permissions()->attach(Permission::firstOrCreate(['key' => 'reimbursements.submit'], ['module' => 'reimbursements', 'action' => 'submit', 'label' => '提交']));
        $user->roles()->attach($role);

        return $user;
    }

    private function candidate(array $overrides = []): array
    {
        return [...['page' => 1, 'region' => '上半页', 'kind' => 'invoice', 'status' => 'issued', 'currency' => 'CNY', 'amount' => '101.00', 'date' => '2026-11-07', 'number' => '12345678', 'description' => '住宿费', 'uncertain' => false, 'warnings' => []], ...$overrides];
    }

    public function test_local_lodging_recognizes_nights_and_keeps_the_original_invoice_total(): void
    {
        $reader = app(BatchInvoiceTextRecognition::class);
        $recognizer = app(ReimbursementEvidenceRecognition::class);
        foreach ([
            ['住宿费   间  1  111.88  111.88  1%  1.12', 1, '100.00', '按约定计1天'],
            ['住宿服务   111.88  1%  1.12', 1, '100.00', '按约定默认1天'],
            ['房费  间  天  2  55.94  111.88  1%  1.12', 2, '200.00', '住宿 2 晚'],
            ['住宿费   间  2  55.94  111.88  1%  1.12', null, null, '住宿晚数待核对'],
        ] as [$detail, $nights, $amount, $basis]) {
            $source = "电子发票 发票号码：12345678\n开票日期：2026-10-29\n名称：甲公司       名称：乙酒店\n*生产生活服务*{$detail}\n价税合计（小写）￥113.00";
            $result = $reader->local($source, $recognizer);
            $item = $result['items'][0];
            $this->assertSame('local', $result['tier']);
            $this->assertSame($nights === null ? 'attention' : 'completed', $result['status']);
            $this->assertSame('住宿费', $item['category']);
            $this->assertSame('113.00', $item['original_amount']);
            $this->assertSame($nights, $item['lodging_nights']);
            $this->assertSame($amount, $item['amount']);
            $this->assertStringContainsString($basis, $item['description']);
        }
    }

    public function test_text_capacity_response_keeps_local_results_for_the_queue(): void
    {
        $this->mock(InvoiceMemoryWorkspace::class)->shouldReceive('run')->twice()->andReturn(
            ["电子发票 发票号码：12345678\n开票日期：2026-10-29\n名称：甲公司       名称：乙酒店\n*生产生活服务*住宿费   间  1  111.88  111.88  1%  1.12\n价税合计（小写）￥113.00"],
            ['非标准票面，需由模型提取']
        );
        config(['ai.providers.aimon.url' => 'http://invoice.test/v1', 'ai.providers.aimon.key' => 'test']);
        Http::fake(['invoice.test/*' => Http::response(['error' => ['code' => 'no_available_upstream_account']], 503, ['Retry-After' => '80'])]);
        try {
            app(ReimbursementEvidenceRecognition::class)->recognizeTextGroup(['hotel' => new StoredAttachment(['size' => 50]), 'other' => new StoredAttachment(['size' => 50])]);
            $this->fail('Expected capacity deferral.');
        } catch (InvoiceRecognitionBusy $busy) {
            $this->assertSame(['hotel'], array_keys($busy->completed));
            $this->assertSame('113.00', $busy->completed['hotel']['items'][0]['original_amount']);
            $this->assertSame(80, $busy->delaySeconds(0));
        }
    }

    public function test_local_toll_receipt_uses_issue_date_and_requires_a_matching_single_charge(): void
    {
        $reader = app(BatchInvoiceTextRecognition::class);
        $recognizer = app(ReimbursementEvidenceRecognition::class);
        $text = "江苏省车辆通行费专用票据（电子）\n票据号码：1234567890 开票日期：2026-11-25\n项目编码 项目名称 单位 数量 标准 金额（元） 备注\n1030159 车辆通行费（限于政府还贷） 次 1 1 111.00\n金额合计（大写）壹佰壹拾壹元整 （小写）111.00\n通行日期：2026-11-22";
        $result = $reader->local($text, $recognizer);
        $this->assertSame('local', $result['tier']);
        $this->assertSame('111.00', $result['items'][0]['amount']);
        $this->assertSame('2026-11-25', $result['items'][0]['invoice_date']);
        $undated = $reader->local(str_replace('2026-11-25', '未知', $text), $recognizer);
        $this->assertSame('completed', $undated['status']);
        $this->assertNull($undated['items'][0]['invoice_date']);
        foreach (['（小写）111.00' => '（小写）110.00', '金额合计' => "02 其他收费 次 1 1 5.00\n金额合计", '通行日期' => '票据号码'] as $before => $after) {
            $this->assertNull($reader->local(str_replace($before, $after, $text), $recognizer));
        }
    }

    public function test_unavailable_local_ocr_uses_visual_summary_and_keeps_an_independent_toll_invoice(): void
    {
        $disk = Storage::fake('local');
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aKAAAAABJRU5ErkJggg==');
        $disk->put('image.png', $bytes);
        $this->mock(InvoiceMemoryWorkspace::class)->shouldReceive('run')->once()->andReturnUsing(fn ($callback) => $callback($disk->path('')));
        Process::fake(['*read_toll_summary.py*' => Process::result(exitCode: 127)]);
        ReimbursementEvidenceAgent::fake([json_encode(['items' => [
            $this->candidate(['kind' => 'toll_summary', 'number' => '1234567890123456', 'amount' => '171.00', 'total' => '171']),
            $this->candidate(['type' => '高速费', 'description' => '车辆通行费', 'amount' => '12.50', 'region' => '下半页']),
        ], 'page_issues' => []])])->preventStrayPrompts();
        $attachment = new StoredAttachment(['disk' => 'local', 'object_key' => 'image.png', 'mime_type' => 'image/png', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]);

        $result = app(ReimbursementEvidenceRecognition::class)->recognize($attachment, batch: true);

        $this->assertSame('vision', $result['tier']);
        $this->assertSame('completed', $result['status']);
        $this->assertSame(['171.00', '12.50'], array_column($result['items'], 'amount'));
        $this->assertSame(['receipt', 'invoice'], array_column($result['items'], 'kind'));
        $this->assertSame([null, '电子发票'], array_column($result['items'], 'voucher_label'));
        $this->assertSame([null, '2026-11-07'], array_column($result['items'], 'invoice_date'));
        $this->assertSame('高速过路费', $result['items'][0]['category']);
        $this->assertStringContainsString('通行费汇总单 2026-11-07', $result['items'][0]['description']);
        ReimbursementEvidenceAgent::assertPrompted(fn ($prompt) => str_contains($prompt->agent->instructions(), '收费公路通行费电子票据汇总单')
            && str_contains($prompt->agent->instructions(), 'kind=toll_summary'));
    }

    public function test_toll_summary_requires_matching_valid_totals_and_never_uses_a_split_ticket_number(): void
    {
        $reader = app(ReimbursementEvidenceRecognition::class);
        $summary = $this->candidate(['kind' => 'toll_summary', 'number' => '12345678901234567890', 'date' => '2026-02-30',
            'amount' => '284.49', 'total' => '284.49']);
        foreach ([
            ['amount' => '103.44'], ['total' => '6.11'], ['total' => null], ['amount' => null],
            ['amount' => '0', 'total' => '0'], ['amount' => '284.499', 'total' => '284.499'],
            ['uncertain' => true], ['currency' => 'USD'], ['status' => 'refunded'], ['status' => 'failed'],
        ] as $override) {
            $result = $reader->normalize(['items' => [[...$summary, ...$override]], 'page_issues' => []], [1]);
            $this->assertNull($result['items'][0]['amount']);
            $this->assertNull($result['items'][0]['original_amount']);
            $this->assertNotEmpty($result['issues']);
        }
        $result = $reader->normalize(['items' => [$summary], 'page_issues' => []], [1]);
        $this->assertSame('284.49', $result['items'][0]['amount']);
        $this->assertNull($result['items'][0]['number']);
        $this->assertSame('通行费汇总单', $result['items'][0]['description']);
        $this->assertSame([], $result['issues']);
    }

    public function test_split_toll_rows_cannot_be_counted_again_with_their_summary(): void
    {
        $split = $this->candidate(['type' => '高速费', 'description' => '通行费', 'amount' => '103.44']);
        $summary = $this->candidate(['kind' => 'toll_summary', 'number' => '1234567890123456', 'region' => '整页',
            'amount' => '284.49', 'total' => '284.49']);
        $result = app(ReimbursementEvidenceRecognition::class)->normalize(['items' => [
            $split, $summary, [...$split, 'page' => 2, 'number' => '87654321'],
        ], 'page_issues' => []], [1, 2]);

        $this->assertSame([null, '284.49', '103.44'], array_column($result['items'], 'amount'));
        $this->assertSame([1], array_column($result['issues'], 'page'));
        $this->assertStringContainsString('同页汇总单', $result['issues'][0]['message']);
    }

    public function test_lodging_fast_path_defers_competing_evidence_and_mixed_charges(): void
    {
        $source = "电子发票 发票号码：12345678\n开票日期：2026年10月29日\n名称：甲公司       名称：乙酒店\n*生产生活服务*住宿费  间  1  111.88  111.88  1%  1.12\n价税合计（小写）￥113.00";
        $reader = app(BatchInvoiceTextRecognition::class);
        $recognizer = app(ReimbursementEvidenceRecognition::class);
        foreach (['10月20日入住，23日离店', '10/20 — 10/23', '共三晚', '共2间', '*餐饮服务*早餐', '*生产生活服务*住宿费 天 2', '作废'] as $extra) {
            $this->assertNull($reader->local($source."\n".$extra, $recognizer), $extra);
        }
        $this->assertNull($reader->local(str_replace('住宿费  间', '住宿费取消手续费  间', $source), $recognizer));
    }

    public function test_lodging_autofill_uses_fixed_daily_allowance_regardless_of_original_amount(): void
    {
        foreach ([['80.00', 1, '100.00'], ['100.00', 1, '100.00'], ['100.01', 1, '100.00'], ['450.00', 3, '300.00'], ['299.99', 3, '300.00']] as [$original, $nights, $expected]) {
            $result = app(ReimbursementEvidenceRecognition::class)->normalize(['items' => [$this->candidate(['type' => '住宿费', 'lodging_nights' => $nights, 'amount' => $original])], 'page_issues' => []], [1]);
            $this->assertSame($expected, $result['items'][0]['amount']);
            $this->assertSame($original, $result['items'][0]['original_amount']);
            $this->assertSame($nights, $result['items'][0]['lodging_nights']);
            $this->assertStringContainsString('按每天固定 100 元', $result['items'][0]['description']);
            $this->assertStringContainsString('可手动修改', $result['items'][0]['description']);
            $this->assertEmpty($result['issues']);
        }
    }

    public function test_lodging_unknown_nights_and_invalid_payments_are_not_guessed_and_other_types_are_unchanged(): void
    {
        foreach ([['type' => '住宿费'], ['type' => '住宿费', 'lodging_nights' => null], ['type' => '住宿费', 'lodging_nights' => 3, 'uncertain' => true], ['type' => '住宿费', 'lodging_nights' => 3, 'kind' => 'payment', 'status' => 'refunded']] as $overrides) {
            $result = app(ReimbursementEvidenceRecognition::class)->normalize(['items' => [$this->candidate(['amount' => '450.00', ...$overrides])], 'page_issues' => []], [1]);
            $this->assertNull($result['items'][0]['amount']);
            $this->assertNotEmpty($result['issues']);
        }
        $result = app(ReimbursementEvidenceRecognition::class)->normalize(['items' => [$this->candidate(['type' => '加油费', 'amount' => '450.00', 'lodging_nights' => 1])], 'page_issues' => []], [1]);
        $this->assertSame('450.00', $result['items'][0]['amount']);
        $this->assertNull($result['items'][0]['lodging_nights']);
        $this->assertEmpty($result['issues']);
        $this->expectException(ValidationException::class);
        app(ReimbursementEvidenceRecognition::class)->normalize(['items' => [$this->candidate(['type' => '住宿费', 'lodging_nights' => 0])], 'page_issues' => []], [1]);
    }

    public function test_multiple_candidates_keep_exact_amounts_and_region_sources(): void
    {
        $result = app(ReimbursementEvidenceRecognition::class)->normalize(['items' => [$this->candidate(), $this->candidate(['amount' => '202.1', 'region' => '下半页', 'number' => '87654321'])], 'page_issues' => []], [1, 2]);
        $this->assertSame(['101.00', '202.10'], array_column($result['items'], 'amount'));
        $this->assertSame(['1-1', '1-2'], array_column($result['items'], 'id'));
        $this->assertSame(2, $result['issues'][0]['page']);
    }

    public function test_batch_skips_only_explicit_non_evidence_and_preserves_receipts_and_errors(): void
    {
        $response = ['items' => [$this->candidate(['kind' => 'receipt', 'amount' => '60.00'])], 'page_issues' => [['page' => 3, 'message' => '金额模糊']], 'skipped_pages' => [2]];
        $result = app(ReimbursementEvidenceRecognition::class)->normalize($response, [1, 2, 3, 4], true);
        $this->assertSame('60.00', $result['items'][0]['amount']);
        $this->assertNotContains(2, array_column($result['issues'], 'page'));
        $this->assertContains(3, array_column($result['issues'], 'page'));
        $this->assertContains(4, array_column($result['issues'], 'page'));
        $single = app(ReimbursementEvidenceRecognition::class)->normalize($response, [1, 2, 3, 4]);
        $this->assertContains(2, array_column($single['issues'], 'page'));
    }

    public function test_skipped_page_cannot_hide_explicit_failure_or_reference_another_page(): void
    {
        $recognizer = app(ReimbursementEvidenceRecognition::class);
        $result = $recognizer->normalize(['items' => [], 'skipped_pages' => [1], 'page_issues' => [['page' => 1, 'message' => '读取失败']]], [1], true);
        $this->assertSame('读取失败', $result['issues'][0]['message']);
        $this->expectException(ValidationException::class);
        $recognizer->normalize(['items' => [], 'skipped_pages' => [2], 'page_issues' => []], [1], true);
    }

    public function test_uncertain_non_cny_failed_or_refunded_payment_cannot_create_positive_expense(): void
    {
        foreach ([['uncertain' => true], ['currency' => 'USD'], ['kind' => 'receipt', 'status' => 'failed'], ['kind' => 'receipt', 'status' => 'refunded'], ['kind' => 'payment', 'status' => 'issued'], ['amount' => '0']] as $overrides) {
            $result = app(ReimbursementEvidenceRecognition::class)->normalize(['items' => [$this->candidate($overrides)], 'page_issues' => []], [1]);
            $this->assertNull($result['items'][0]['amount']);
            $this->assertNotEmpty($result['issues']);
        }
        $result = app(ReimbursementEvidenceRecognition::class)->normalize(['items' => [$this->candidate(['kind' => 'receipt', 'status' => 'paid'])], 'page_issues' => []], [1]);
        $this->assertNull($result['items'][0]['invoice_date']);
        $this->assertSame('2026-11-07', $result['items'][0]['payment_date']);
        $this->assertSame([], $result['issues']);
    }

    public function test_receipts_and_missing_numbers_do_not_add_speculative_duplicate_warnings(): void
    {
        foreach (['invoice', 'receipt', 'payment'] as $kind) {
            $result = app(ReimbursementEvidenceRecognition::class)->normalize(['items' => [$this->candidate(['kind' => $kind, 'status' => $kind === 'invoice' ? 'issued' : 'paid', 'number' => null])], 'page_issues' => []], [1]);
            $this->assertSame('101.00', $result['items'][0]['amount']);
            $this->assertSame([], $result['items'][0]['warnings']);
            $this->assertSame([], $result['issues']);
        }
        $result = app(ReimbursementEvidenceRecognition::class)->normalize(['items' => [$this->candidate(['kind' => 'receipt', 'warnings' => ['原件金额模糊']])], 'page_issues' => []], [1]);
        $this->assertSame(['原件金额模糊'], $result['items'][0]['warnings']);
        $this->assertNotEmpty($result['issues']);
    }

    public function test_evidence_start_is_owner_scoped_idempotent_and_does_not_submit(): void
    {
        Queue::fake();
        $user = $this->owner();
        $upload = ReimbursementUpload::factory()->create(['user_id' => $user->id]);
        $url = '/reimbursements/uploads/'.$upload->id.'/evidence';
        $this->actingAs($this->owner())->postJson($url)->assertNotFound();
        $this->actingAs($user)->postJson($url)->assertOk()->assertJsonPath('status', 'queued');
        $this->postJson($url)->assertOk();
        Queue::assertPushed(RecognizeReimbursementEvidence::class, 1);
        $this->getJson($url)->assertOk();
        $this->assertDatabaseCount('reimbursements', 0);
    }

    public function test_two_distinct_sources_can_share_one_original_but_not_the_same_candidate(): void
    {
        $user = $this->owner();
        $upload = ReimbursementUpload::factory()->create(['user_id' => $user->id]);
        $upload->forceFill(['evidence_result' => ['items' => [['id' => '1-1'], ['id' => '2-1']]]])->save();
        $items = array_map(fn ($id) => ['description' => '手写说明', 'amount' => '1.00', 'attachments' => [$upload->id], 'evidence_source' => ['upload_id' => $upload->id, 'candidate_id' => $id]], ['1-1', '2-1']);
        $draft = app(ReimbursementDraftService::class)->save($user, (string) Str::uuid(), ['revision' => 0, 'payload' => ['title' => '测试', 'type' => '其他', 'note' => '', 'cc' => [], 'items' => $items]], true);
        $this->assertCount(2, $draft->payload['items']);
        $this->assertDatabaseCount('reimbursement_uploads', 1);
        $url = '/reimbursements/drafts/'.$draft->id;
        $this->actingAs($user)->putJson($url, ['revision' => $draft->revision, 'payload' => $draft->payload])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'draft.payload.items');
        foreach ([[$items[0], $items[0]], [['attachments' => [$upload->id, $upload->id]]], [['attachments' => [$upload->id]], ['attachments' => [$upload->id]]], [[...$items[0], 'evidence_source' => ['upload_id' => $upload->id, 'candidate_id' => '9-9']]]] as $invalidItems) {
            $this->putJson($url, ['revision' => $draft->fresh()->revision, 'payload' => [...$draft->payload, 'items' => $invalidItems]])->assertUnprocessable();
        }
        $this->actingAs($this->owner())->putJson($url, ['revision' => $draft->fresh()->revision, 'payload' => $draft->payload])->assertForbidden();

        $this->expectException(ValidationException::class);
        app(ReimbursementEvidenceSources::class)->validate([$items[0], $items[0]]);
    }

    public function test_plain_duplicate_and_forged_source_still_fail(): void
    {
        $upload = ReimbursementUpload::factory()->create();
        foreach ([
            [['attachments' => [$upload->id]], ['attachments' => [$upload->id]]],
            [['attachments' => [$upload->id], 'evidence_source' => ['upload_id' => $upload->id, 'candidate_id' => '9-9']]],
        ] as $items) {
            try {
                app(ReimbursementEvidenceSources::class)->validate($items);
                $this->fail('Invalid source accepted');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('items', $exception->errors());
            }
        }
    }

    public function test_review_is_owner_scoped_and_cannot_cancel_processing(): void
    {
        $owner = $this->owner();
        $upload = ReimbursementUpload::factory()->create(['user_id' => $owner->id]);
        $upload->forceFill(['evidence_status' => 'processing'])->save();
        $url = '/reimbursements/uploads/'.$upload->id.'/evidence/review';
        $this->actingAs($this->owner())->postJson($url)->assertNotFound();
        $this->actingAs($owner)->postJson($url)->assertConflict();
        $upload->forceFill(['evidence_status' => 'attention'])->save();
        $this->postJson($url)->assertOk()->assertJsonPath('status', 'reviewed');
    }

    public function test_local_preview_is_owner_only_and_does_not_clear_failure(): void
    {
        Storage::fake('local');
        $owner = $this->owner();
        $file = StoredAttachment::factory()->create(['disk' => 'local', 'object_key' => 'evidence.pdf', 'mime_type' => 'application/pdf']);
        Storage::disk('local')->put('evidence.pdf', '%PDF-test');
        $upload = ReimbursementUpload::factory()->create(['user_id' => $owner->id, 'stored_attachment_id' => $file->id]);
        $upload->forceFill(['evidence_status' => 'attention'])->save();
        $url = '/reimbursements/uploads/'.$upload->id.'/preview';
        $this->actingAs($this->owner())->get($url)->assertNotFound();
        $this->actingAs($owner)->get($url)->assertOk()->assertStreamedContent('%PDF-test');
        $this->assertSame('attention', $upload->fresh()->evidence_status);
    }

    public function test_image_uses_aimon_agent_and_validates_multiticket_output(): void
    {
        Storage::fake('local');
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aKAAAAABJRU5ErkJggg==');
        Storage::disk('local')->put('image.png', $bytes);
        $this->mock(InvoiceMemoryWorkspace::class)->shouldReceive('run')->once()->andReturnUsing(fn ($callback) => $callback(Storage::disk('local')->path('')));
        ReimbursementEvidenceAgent::fake([json_encode(['items' => [$this->candidate(), $this->candidate(['number' => '98765432', 'amount' => '20.00']), $this->candidate(['number' => 'single-room', 'type' => '住宿费', 'amount' => '180.00', 'lodging_nights' => 1, 'description' => '明细1间，未明确住宿日期，按约定计1天']), $this->candidate(['number' => 'missing-duration', 'type' => '住宿费', 'amount' => '90.00', 'lodging_nights' => 1, 'description' => '未注明住宿天数、数量及入住离店日期，按约定默认1天'])], 'page_issues' => []])])->preventStrayPrompts();
        $result = app(ReimbursementEvidenceRecognition::class)->recognize(new StoredAttachment(['disk' => 'local', 'object_key' => 'image.png', 'mime_type' => 'image/png', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]));
        $this->assertSame('completed', $result['status']);
        $this->assertCount(4, $result['items']);
        $this->assertSame(['101.00', '20.00', '100.00', '100.00'], array_column($result['items'], 'amount'));
        $this->assertSame('180.00', $result['items'][2]['original_amount']);
        $this->assertSame('90.00', $result['items'][3]['original_amount']);
        $this->assertStringContainsString('按约定默认1天', $result['items'][3]['description']);
        $this->assertStringContainsString('按约定计1天', $result['items'][2]['description']);
        $this->assertEmpty($result['issues']);
        $this->assertSame([1], $result['done_pages']);
        ReimbursementEvidenceAgent::assertPrompted(fn ($prompt) => str_contains($prompt->agent->instructions(), '用户批准的信息缺失默认规则') && str_contains($prompt->agent->instructions(), '用户批准的单间例外') && str_contains($prompt->agent->instructions(), '明确晚数或住宿日期优先'));

    }

    public function test_batch_deepseek_vision_sends_the_original_image_and_category_schema_to_aimon_chat(): void
    {
        $disk = Storage::fake('local');
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aKAAAAABJRU5ErkJggg==');
        $disk->put('receipt.png', $bytes);
        $this->mock(InvoiceMemoryWorkspace::class)->shouldReceive('run')->once()->andReturnUsing(fn ($callback) => $callback($disk->path('')));
        config(['ai.providers.aimon-deepseek.url' => 'https://local.test/v1', 'ai.providers.aimon-deepseek.key' => 'test', 'reimbursements.batch_vision_model' => 'deepseek-flash']);
        Http::preventStrayRequests();
        Http::fake(['local.test/v1/chat/completions' => Http::response(['model' => 'deepseek-flash', 'choices' => [['finish_reason' => 'stop', 'message' => [
            'role' => 'assistant', 'content' => json_encode(['items' => [$this->candidate(['category' => '通信话费'])], 'page_issues' => []]),
        ]]]])]);

        $attachment = new StoredAttachment(['disk' => 'local', 'object_key' => 'receipt.png', 'mime_type' => 'image/png', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]);
        $result = app(ReimbursementEvidenceRecognition::class)->recognize($attachment, batch: true);

        $this->assertSame('通信话费', $result['items'][0]['category']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['model'] === 'deepseek-flash'
            && str_contains($request['messages'][0]['content'], '"category":')
            && str_contains($request['messages'][0]['content'], '"voucher_label":')
            && collect($request['messages'][1]['content'])->contains(fn ($part) => ($part['image_url']['url'] ?? null) === 'data:image/png;base64,'.base64_encode($bytes)));
    }

    public function test_scan_number_uses_one_matching_invoice_qr_and_preserves_conflicting_or_ambiguous_results(): void
    {
        $disk = Storage::fake('local');
        $attachments = [];
        $qr = 'QRCode "01,32,,12345678901234567890,101.00,20261107,,FF3A"';
        foreach (['match', 'different', 'two', 'unrelated', 'multiple'] as $id) {
            $disk->put($id.'.pdf', '%PDF');
            $attachments[$id] = new StoredAttachment(['disk' => 'local', 'object_key' => $id.'.pdf', 'size' => 4, 'sha256' => hash('sha256', '%PDF'), 'mime_type' => 'application/pdf']);
        }
        $this->mock(InvoiceMemoryWorkspace::class)->shouldReceive('run')->andReturnUsing(fn ($callback) => $callback($disk->path('')));
        $reader = app(ReimbursementEvidenceRecognition::class);
        Process::fake(function (PendingProcess $p) use ($qr) {
            $args = $p->command;
            if ($args[0] === 'pdftoppm') {
                file_put_contents(end($args).'.jpg', 'image');
            }

            return match ($args[0]) {
                'pdfinfo' => Process::result(output: 'Pages: 1'),
                'pdftotext' => Process::result(output: "\f"),
                'ZXingReader' => Process::result(output: match (basename(end($args))) {
                    'two.jpg' => "a.jpg $qr\na.jpg $qr",
                    'unrelated.jpg' => 'a.jpg QRCode "https://example.test/"',
                    default => 'image.jpg '.$qr,
                }),
                default => Process::result(),
            };
        });
        $items = [];
        foreach (range(1, 5) as $page) {
            $items[] = $this->candidate(['page' => $page, 'amount' => $page === 2 ? '100.00' : '101.00']);
        }
        $items[] = $this->candidate(['page' => 5, 'number' => '10000009']);
        ReimbursementEvidenceAgent::fake([
            json_encode(['items' => $items, 'page_issues' => []]),
            json_encode(['items' => [$this->candidate()], 'page_issues' => []]),
        ])->preventStrayPrompts();
        $results = $reader->recognizeSinglePageGroup($attachments);
        $this->assertSame('12345678901234567890', $results['match']['items'][0]['number']);
        $this->assertStringEndsWith('凭证号码：12345678901234567890', $results['match']['items'][0]['description']);
        $this->assertSame('completed', $results['match']['status']);
        $this->assertSame('attention', $results['different']['status']);
        foreach (['different', 'two', 'unrelated', 'multiple'] as $id) {
            $this->assertSame('12345678', $results[$id]['items'][0]['number']);
        }
        $this->assertSame('10000009', $results['multiple']['items'][1]['number']);
        $qrHeader = [1 => ['number' => '12345678901234567890', 'date' => '2026-11-07', 'qr_amount' => '101.00']];
        $undated = $this->candidate(['number' => '12345678901234567890', 'date' => null]);
        $normalized = $reader->normalize(['items' => [$undated], 'page_issues' => []], [1], qrHeaders: $qrHeader);
        $this->assertSame([], $normalized['issues']);
        $this->assertSame('2026-11-07', $normalized['items'][0]['invoice_date']);
        $single = $reader->recognize($attachments['match'], batch: true);
        $this->assertSame('12345678901234567890', $single['items'][0]['number']);
        ReimbursementEvidenceAgent::assertNotPrompted(fn ($prompt) => str_contains($prompt->prompt, '12345678901234567890'));
    }

    public function test_group_uses_one_model_request_for_independent_pdfs_and_restores_local_page_numbers(): void
    {
        Storage::fake('local');
        $disk = Storage::disk('local');
        $this->mock(InvoiceMemoryWorkspace::class)->shouldReceive('run')->once()->andReturnUsing(fn ($callback) => $callback($disk->path('')));
        $attachments = [];
        foreach (['first', 'second', 'multi'] as $name) {
            $bytes = '%PDF-'.$name;
            $disk->put($name.'.pdf', $bytes);
            $attachments[$name] = new StoredAttachment(['disk' => 'local', 'object_key' => $name.'.pdf', 'mime_type' => 'application/pdf', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]);
        }
        Process::fake(function (PendingProcess $process) {
            if ($process->command[0] === 'pdfinfo') {
                return Process::result(output: basename($process->command[1]) === 'multi' ? 'Pages: 2' : 'Pages: 1');
            }
            if ($process->command[0] === 'pdftotext') {
                $text = str_ends_with($process->command[count($process->command) - 2], '/second')
                    ? '票据号码：0000012345 开票日期：20261108'
                    : '发票号码：12345678 开票日期：2026年11月7日';

                return Process::result(output: $text);
            }
            file_put_contents(end($process->command).'.jpg', 'test');

            return Process::result();
        });
        ReimbursementEvidenceAgent::fake([json_encode([
            'items' => [$this->candidate(['page' => 2, 'amount' => '20.00']), $this->candidate(['page' => 1, 'amount' => '15.00', 'date' => '2026-02-30', 'warnings' => ['开票日期缺失']])],
            'page_issues' => [['page' => 2, 'message' => '请核对']],
        ])])->preventStrayPrompts();
        $results = app(ReimbursementEvidenceRecognition::class)->recognizeSinglePageGroup($attachments);
        $this->assertSame(['first', 'second'], array_keys($results));
        $this->assertSame('15.00', $results['first']['items'][0]['amount']);
        $this->assertSame('completed', $results['first']['status']);
        $this->assertSame('2026-11-07', $results['first']['items'][0]['invoice_date']);
        $this->assertSame('20.00', $results['second']['items'][0]['amount']);
        $this->assertSame('1-1', $results['second']['items'][0]['id']);
        $this->assertSame(1, $results['second']['items'][0]['page']);
        $this->assertSame([
            ['page' => 1, 'message' => '请核对'],
            ['page' => 1, 'message' => '票号与原件文本不一致，请对照原件核对。'],
        ], $results['second']['issues']);
        $this->assertSame('attention', $results['second']['status']);
        ReimbursementEvidenceAgent::assertPrompted(fn ($prompt) => count($prompt->attachments) === 2
            && $prompt->contains('"1":{"number":"12345678","date":"2026-11-07"}')
            && $prompt->contains('"2":{"number":"0000012345","date":"2026-11-08"}'));
    }

    public function test_tiered_text_paths_preserve_identity_and_fall_back_on_mismatch(): void
    {
        $reader = app(BatchInvoiceTextRecognition::class);
        $recognizer = app(ReimbursementEvidenceRecognition::class);
        $source = "电子发票 发票号码：12345678\n开票日期：2026-12-09\n名称：甲公司       名称：乙公司\n*成品油*汽油\n价税合计（小写）￥15.00";
        $this->assertSame('15.00', $reader->local($source, $recognizer)['items'][0]['amount']);
        $this->assertNull($reader->local(str_replace('成品油', '住宿服务', $source), $recognizer));
        $this->assertNull($reader->local($source.' 作废', $recognizer));
        foreach (['*乙醇汽油*95号' => '加油费', '*成品油*车用柴油' => '加油费', '*汽油*95号' => '加油费', '*生产生活服务*通行费' => '高速费', '*印刷品*名片' => '办公采购', '*交通运输服务*客运服务' => '差旅交通'] as $item => $type) {
            $this->assertSame($type, $reader->local(str_replace('*成品油*汽油', $item, $source), $recognizer)['items'][0]['type']);
        }
        $this->assertNull($reader->local(str_replace('*成品油*汽油', '*其他电池*电瓶', $source), $recognizer));
        $rail = '电子发票（铁路电子客票） 发票号码：１２３４５６７８９０１２３４５６７８９０ 开票日期：２０２６年１０月２４日 票价：￥２２．００';
        $this->assertSame('22.00', $reader->local($rail, $recognizer)['items'][0]['amount']);
        foreach ([str_replace('开票日期：2026-12-09', '', $source), str_replace('２０２６年１０月２４日', '未知', $rail)] as $undated) {
            $local = $reader->local($undated, $recognizer);
            $this->assertSame('completed', $local['status']);
            $this->assertNull($local['items'][0]['invoice_date']);
        }
        $this->assertNull($reader->local($rail.' 退票', $recognizer));
        $this->assertNull($reader->local($source.$source, $recognizer));
        config(['ai.providers.aimon.key' => 'test', 'ai.providers.aimon.url' => 'https://local.test/v1']);
        $valid = ['items' => [$this->candidate(['number' => '12345678', 'amount' => '15.00', 'date' => '2025-01-01'])], 'page_issues' => []];
        $mismatch = ['items' => [$this->candidate(['number' => '12345678', 'amount' => '14.00'])], 'page_issues' => []];
        $toll = '车辆通行费票据（电子） 票据号码：0000012345 开票日期：20261209 客车车辆通行费 15.00 元';
        $matched = ['items' => [$this->candidate(['number' => '0000012345', 'amount' => '15.00', 'date' => '2026-12-09'])], 'page_issues' => []];
        $paymentDateOnly = $matched;
        $paymentDateOnly['items'][0]['kind'] = 'receipt';
        Http::fake(['local.test/*' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode(['results' => ['a' => $valid, 'b' => $mismatch, 'toll' => $matched, 'payment' => $paymentDateOnly]])]]]])]);
        $result = $reader->extract(['a' => [$source], 'b' => [$source], 'c' => [$source], 'toll' => [$toll], 'payment' => [$toll]], $recognizer);
        $this->assertSame(['a', 'toll', 'payment'], array_keys($result));
        $this->assertSame('2026-12-09', $result['a']['items'][0]['invoice_date']);
        $this->assertNull($result['payment']['items'][0]['invoice_date']);
        $this->assertSame('2026-12-09', $result['payment']['items'][0]['payment_date']);
        $this->assertSame('text', $result['a']['tier']);
    }

    public function test_waybill_expenses_exclude_declared_value_and_keep_noninvoice_labels_and_dates(): void
    {
        config(['ai.providers.aimon.key' => 'test', 'ai.providers.aimon.url' => 'http://local.test/v1']);
        $text = '快递发货单 运费 18.00 元 保价金额：￥500 元 代收货款 200.00 元';
        $documents = ['freight' => [$text], 'declared' => [$text], 'collected' => [$text], 'equal' => ['快递运单 运费 500.00 元 保价金额 500 元'],
            'payment' => ['微信支付 支付成功 18.00 元 2026-11-07'], 'receipt' => ['纸质收据 实收 35.00 元']];
        $results = [];
        foreach (['freight' => '18.00', 'declared' => '500.00', 'collected' => '200.00', 'equal' => '500.00', 'payment' => '18.00', 'receipt' => '35.00'] as $key => $amount) {
            $results[$key] = ['items' => [$this->candidate(['kind' => $key === 'payment' ? 'payment' : 'receipt',
                'description' => $key, 'category' => $key === 'receipt' ? '其他费用' : '邮寄物流费',
                'voucher_label' => match ($key) {
                    'payment' => '微信支付', 'receipt' => '纸质收据', default => '快递发货单'
                },
                'status' => 'paid', 'number' => null, 'amount' => $amount])], 'page_issues' => []];
        }
        Http::fake(['local.test/*' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode(['results' => $results])]]]])]);
        $accepted = app(BatchInvoiceTextRecognition::class)->extract($documents, app(ReimbursementEvidenceRecognition::class));
        foreach (['declared', 'collected'] as $key) {
            $this->assertSame('attention', $accepted[$key]['status']);
            $this->assertNull($accepted[$key]['items'][0]['amount']);
            $this->assertNotEmpty($accepted[$key]['issues']);
        }
        $this->assertSame('500.00', $accepted['equal']['items'][0]['amount']);
        $freight = $accepted['freight']['items'][0];
        $this->assertSame('18.00', $freight['amount']);
        $this->assertSame('邮寄物流费', $freight['category']);
        $this->assertSame('快递发货单', $freight['voucher_label']);
        $this->assertSame('微信支付', $accepted['payment']['items'][0]['voucher_label']);
        $this->assertSame('2026-11-07', $accepted['payment']['items'][0]['payment_date']);
        $this->assertNull($accepted['payment']['items'][0]['invoice_date']);
        $this->assertSame('纸质收据', $accepted['receipt']['items'][0]['voucher_label']);
    }

    public function test_individual_batch_recognition_reads_a_confirmed_pdf_above_twenty_mib(): void
    {
        $disk = Storage::fake('local');
        $size = 21 * 1024 * 1024;
        $stream = fopen($disk->path('large.pdf'), 'wb');
        ftruncate($stream, $size);
        fclose($stream);
        $attachment = new StoredAttachment(['disk' => 'local', 'object_key' => 'large.pdf', 'mime_type' => 'application/pdf', 'size' => $size, 'sha256' => hash_file('sha256', $disk->path('large.pdf'))]);
        $this->mock(InvoiceMemoryWorkspace::class)->shouldReceive('run')->once()->andReturnUsing(fn ($callback) => $callback($disk->path('')));
        Process::fake(function (PendingProcess $process) {
            if ($process->command[0] === 'pdfinfo') {
                return Process::result(output: 'Pages: 1');
            }
            if ($process->command[0] === 'pdftotext') {
                return Process::result(output: '发票号码：99999999 发票号码：88888888');
            }
            file_put_contents(end($process->command).'.jpg', 'test');

            return Process::result();
        });
        ReimbursementEvidenceAgent::fake([json_encode(['items' => [$this->candidate()], 'page_issues' => []])])->preventStrayPrompts();
        $result = app(ReimbursementEvidenceRecognition::class)->recognize($attachment, batch: true);
        $this->assertSame('completed', $result['status']);
        $this->assertSame('101.00', $result['items'][0]['amount']);
    }

    public function test_batch_image_without_candidates_retains_page_for_manual_review(): void
    {
        Storage::fake('local');
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aKAAAAABJRU5ErkJggg==');
        Storage::disk('local')->put('image.png', $bytes);
        $this->mock(InvoiceMemoryWorkspace::class)->shouldReceive('run')->once()->andReturnUsing(fn ($callback) => $callback(Storage::disk('local')->path('')));
        ReimbursementEvidenceAgent::fake([json_encode(['items' => [], 'page_issues' => [], 'skipped_pages' => [1]])])->preventStrayPrompts();
        $result = app(ReimbursementEvidenceRecognition::class)->recognize(new StoredAttachment(['disk' => 'local', 'object_key' => 'image.png', 'mime_type' => 'image/png', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]), batch: true);
        $this->assertSame('attention', $result['status']);
        $this->assertSame([], $result['items']);
        $this->assertSame(1, $result['issues'][0]['page']);
        $this->assertSame([1], $result['done_pages']);
        ReimbursementEvidenceAgent::assertPrompted(fn ($prompt) => ! $prompt->agent->skipNonEvidence);
        $this->assertStringNotContainsString('skipped_pages', (new ReimbursementEvidenceAgent)->instructions());
    }

    public function test_chunk_job_persists_progress_and_continues_without_repeating_finished_work(): void
    {
        Queue::fake();
        $upload = ReimbursementUpload::factory()->create();
        $upload->forceFill(['evidence_status' => 'queued'])->save();
        $recognizer = $this->mock(ReimbursementEvidenceRecognition::class);
        $recognizer->shouldReceive('recognize')->once()->andReturn(['status' => 'processing', 'items' => [['id' => '1-1', 'amount' => '1.00']], 'issues' => [], 'done_pages' => [1, 2, 3, 4, 5], 'pages' => 6]);
        (new RecognizeReimbursementEvidence($upload->id))->handle($recognizer);
        $this->assertSame('processing', $upload->fresh()->evidence_status);
        $this->assertCount(5, $upload->fresh()->evidence_result['done_pages']);
        Queue::assertPushed(RecognizeReimbursementEvidence::class, 1);
        $upload->forceFill(['evidence_status' => 'completed'])->save();
        (new RecognizeReimbursementEvidence($upload->id))->handle($recognizer);
    }

    public function test_retry_only_requeues_failed_pages_and_keeps_existing_candidate_values(): void
    {
        Queue::fake();
        $owner = $this->owner();
        $upload = ReimbursementUpload::factory()->create(['user_id' => $owner->id]);
        $upload->forceFill(['evidence_status' => 'attention', 'evidence_result' => ['done_pages' => [1, 2], 'items' => [['id' => '1-1', 'amount' => '8.88']], 'issues' => [['page' => 2, 'message' => '模糊']]]])->save();
        $this->actingAs($owner)->postJson('/reimbursements/uploads/'.$upload->id.'/evidence', ['retry' => true])->assertOk();
        $this->assertSame([1], $upload->fresh()->evidence_result['done_pages']);
        $this->assertSame('8.88', $upload->fresh()->evidence_result['items'][0]['amount']);
    }

    public function test_private_samples_with_local_tools_when_explicitly_supplied(): void
    {
        $files = getenv('EVIDENCE_SAMPLE_FILES');
        $tollSamples = getenv('EVIDENCE_TOLL_SAMPLES');
        if (! $files && ! $tollSamples) {
            $this->markTestSkipped('Private local sample verification is opt-in.');
        }
        $workspace = new class extends InvoiceMemoryWorkspace
        {
            public function run(callable $callback, int $bytes = 0): mixed
            {
                $dir = sys_get_temp_dir().'/evidence-test-'.Str::uuid();
                mkdir($dir, 0700);
                try {
                    return $callback($dir);
                } finally {
                    foreach (glob($dir.'/*') as $file) {
                        unlink($file);
                    } rmdir($dir);
                }
            }
        };
        $this->app->instance(InvoiceMemoryWorkspace::class, $workspace);
        $sampleAttachment = static function (string $file, string $mime): StoredAttachment {
            config(['filesystems.disks.sample' => ['driver' => 'local', 'root' => dirname($file), 'throw' => true]]);
            Storage::forgetDisk('sample');

            return new StoredAttachment(['disk' => 'sample', 'object_key' => basename($file), 'size' => filesize($file), 'sha256' => hash_file('sha256', $file), 'mime_type' => $mime]);
        };
        if ($tollSamples) {
            Http::preventStrayRequests();
            ReimbursementEvidenceAgent::fake()->preventStrayPrompts();
            $samples = json_decode($tollSamples, true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($samples);
            $this->assertNotEmpty($samples);
            foreach ($samples as $file => [$amount, $number, $passageDate]) {
                $this->assertFileIsReadable($file);
                $mime = mime_content_type($file);
                $this->assertContains($mime, ['image/jpeg', 'image/png']);
                $result = app(ReimbursementEvidenceRecognition::class)->recognize($sampleAttachment($file, $mime), batch: true);
                $this->assertSame('local', $result['tier']);
                $this->assertSame('completed', $result['status']);
                $this->assertCount(1, $result['items']);
                $item = $result['items'][0];
                $this->assertSame('高速费', $item['type']);
                $this->assertSame('高速过路费', $item['category']);
                $this->assertSame('receipt', $item['kind']);
                $this->assertSame($amount, $item['amount']);
                $this->assertSame($number, $item['number']);
                $this->assertStringContainsString($passageDate, $item['description']);
                $this->assertNull($item['invoice_date']);
                $this->assertNull($item['payment_date']);
            }
            ReimbursementEvidenceAgent::assertNeverPrompted();

            return;
        }
        foreach (json_decode($files, true, flags: JSON_THROW_ON_ERROR) as $file) {
            $attachment = $sampleAttachment($file, 'application/pdf');
            $result = [];
            do {
                $result = app(ReimbursementEvidenceRecognition::class)->recognize($attachment, $result);
            } while ($result['status'] === 'processing');
            fwrite(STDERR, json_encode(['file' => basename($file), 'pages' => $result['pages'], 'candidates' => count($result['items']), 'recognized' => count(array_filter($result['items'], fn ($i) => $i['amount'] !== null)), 'issues' => $result['issues'], 'amounts' => array_map(fn ($item) => ['page' => $item['page'], 'region' => $item['region'], 'amount' => $item['amount'], 'kind' => $item['kind']], $result['items'])], JSON_UNESCAPED_UNICODE).PHP_EOL);
            $this->assertGreaterThan(0, $result['pages']);
        }
    }

    public function test_only_invoice_and_payment_date_issues_are_optional(): void
    {
        $recognizer = app(ReimbursementEvidenceRecognition::class);
        foreach ([null, [], 123, '2026-02-29', '2026-1-02', '2026/12/01', 'unknown'] as $date) {
            $item = $this->candidate(['date' => $date, 'kind' => 'payment', 'status' => 'paid', 'warnings' => ['开票日期格式错误，请对照原件核对。']]);
            $result = $recognizer->normalize(['items' => [$item], 'page_issues' => [['page' => 1, 'message' => '支付日期识别不清晰']]], [1]);
            $this->assertNull($result['items'][0]['payment_date']);
            $this->assertSame('101.00', $result['items'][0]['amount']);
            $this->assertSame([], $result['items'][0]['warnings']);
            $this->assertSame([], $result['issues']);
        }
        $item = $this->candidate();
        unset($item['date']);
        foreach (['开票日期模糊，金额也无法确认', '支付日期不明，付款状态待确认', '入住离店日期不明', '开票日期不清，疑似重复票号', '支付日期及保价金额模糊'] as $mixed) {
            $result = $recognizer->normalize(['items' => [[...$item, 'warnings' => [$mixed]]], 'page_issues' => [['page' => 1, 'message' => $mixed]]], [1]);
            $this->assertSame([$mixed], $result['items'][0]['warnings']);
            $this->assertSame($mixed, $result['issues'][0]['message']);
        }
    }
}
