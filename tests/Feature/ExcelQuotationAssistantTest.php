<?php

namespace Tests\Feature;

use App\Ai\Agents\ExcelQuotationAgent;
use App\Jobs\RunExcelQuotationTurn;
use App\Models\ExcelQuotationMessage;
use App\Models\ExcelQuotationSession;
use App\Models\Role;
use App\Models\User;
use App\Support\ExcelQuotationPlanner;
use App\Support\ExcelQuotationWebSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Ai\Prompts\AgentPrompt;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ExcelQuotationAssistantTest extends TestCase
{
    use RefreshDatabase;

    private const ROOT = '/miniapp/quotation-assistant/sessions';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        config(['services.business_files.disk' => 'contract_tos']);
        Storage::fake('contract_tos');
    }

    private function account(?string $role): User
    {
        $user = User::factory()->create();
        if ($role) {
            $user->roles()->attach(Role::firstOrCreate(['name' => $role], ['label' => $role]));
        }

        return $user;
    }

    private function sessionPath(): string
    {
        return self::ROOT.'/'.$this->postJson(self::ROOT)->assertCreated()->json('id');
    }

    private function upload(string $path): array
    {
        $file = UploadedFile::fake()->create('询价.xlsx');
        (new Process(['python3', '-B', '-c', 'from tests.Unit.test_excel_quotation_engine import fixture; import sys; fixture(sys.argv[1])', $file->getRealPath()], base_path()))->mustRun();

        return $this->postJson($path.'/template', ['file' => $file])->assertOk()
            ->assertJsonPath('messages.0.cards.0.type', 'file_upload')
            ->assertJsonPath('messages.1.cards.0.item_count', 13)
            ->assertJsonMissingPath('files.0.stored_path')->json();
    }

    public function test_switch_and_ownership_are_independent_of_ai_permissions(): void
    {
        $this->getJson(self::ROOT)->assertUnauthorized();
        foreach (['viewer', null, 'business', 'business_manager', 'admin'] as $role) {
            $allowed = in_array($role, ['business', 'business_manager', 'admin'], true);
            $this->actingAs($this->account($role))->getJson('/miniapp/session')->assertOk()
                ->assertJsonPath('aiChatEnabled', false)->assertJsonPath('excelQuotationEnabled', $allowed);
            $this->getJson(self::ROOT)->assertStatus($allowed ? 200 : 403);
            $this->postJson(self::ROOT)->assertStatus($allowed ? 201 : 403);
        }
        $this->getJson(self::ROOT)->assertJsonCount(1, 'data');
        config(['quotation.excel_assistant.enabled' => false, 'wechat.miniapp_ai_chat_enabled' => true]);
        $this->getJson('/miniapp/session')->assertJsonPath('excelQuotationEnabled', false)->assertJsonPath('aiChatEnabled', true);
        $this->getJson(self::ROOT)->assertNotFound();
    }

    public function test_rejects_non_excel_and_oversized_content(): void
    {
        $this->actingAs($this->account('business'));
        $path = $this->sessionPath();
        foreach ([UploadedFile::fake()->create('a.png'), UploadedFile::fake()->create('large.xlsx', 20481),
            UploadedFile::fake()->createWithContent('fake.xls', 'not a spreadsheet')] as $file) {
            $this->postJson($path.'/template', ['file' => $file])->assertUnprocessable();
        }
        $this->postJson($path.'/messages', ['client_request_id' => Str::uuid(), 'content' => '文字'])->assertConflict();
        $this->postJson($path.'/messages', ['client_request_id' => Str::uuid(), 'content' => '截图', 'file' => UploadedFile::fake()->create('a.png')])->assertUnprocessable();
        $this->assertDatabaseCount('excel_quotation_files', 0);
    }

    public function test_owner_only_including_admin_and_nested_file_scope(): void
    {
        $this->actingAs($this->account('business_manager'));
        $path = $this->sessionPath();
        $data = $this->upload($path);
        $file = '/files/'.$data['template_file_id'].'/download';
        $this->get($path.$file)->assertOk();
        $this->getJson($this->sessionPath().$file)->assertNotFound();
        $this->assertCount(1, Storage::disk('contract_tos')->allFiles());
        $this->actingAs($this->account('admin'));
        $this->getJson($path)->assertNotFound();
        $this->getJson($path.$file)->assertNotFound();
        $this->postJson($path.'/messages', [])->assertNotFound();
        $this->patchJson($path.'/fill-plan', [])->assertNotFound();
        $this->postJson($path.'/generate', [])->assertNotFound();
    }

    private function turn(string $path, array $input): array
    {
        $payload = ['client_request_id' => (string) Str::uuid(), ...$input];
        $id = $this->postJson($path.'/messages', $payload)->assertAccepted()->json('id');
        $this->postJson($path.'/messages', $payload)->assertAccepted()->assertJsonPath('id', $id);
        $this->postJson($path.'/messages', ['client_request_id' => Str::uuid(), 'content' => '并发'])->assertConflict();
        $job = new RunExcelQuotationTurn($id);
        $job->handle(app(ExcelQuotationPlanner::class));
        $job->handle(app(ExcelQuotationPlanner::class));

        return $this->getJson($path)->assertOk()->assertJsonPath('active_run_status', 'completed')->json();
    }

    private function sessionWithRows(array $items, string $target = '合价（元）'): string
    {
        $this->actingAs($this->account('business'));
        $path = $this->sessionPath();
        $file = UploadedFile::fake()->create('小表.xlsx');
        $rows = [['品名', '单位', '重量', $target], ...$items];
        $script = <<<'PYTHON'
        import json, sys
        from openpyxl import Workbook
        book = Workbook()
        for row in json.load(sys.stdin):
            book.active.append(row)
        book.save(sys.argv[1])
        PYTHON;
        (new Process(['python3', '-B', '-c', $script, $file->getRealPath()], input: json_encode($rows, JSON_THROW_ON_ERROR)))->mustRun();
        $this->postJson($path.'/template', ['file' => $file])->assertOk();

        return $path;
    }

    private function cardOptions(array $card, string $key): array
    {
        $question = collect($card['questions'])->firstWhere('key', $key);
        $this->assertNotNull($question, $key);
        $options = array_column($question['options'], null, 'value');
        $this->assertArrayNotHasKey('manual', $options);

        return $options;
    }

    public function test_custom_rate_large_and_partial_row_prices_are_applied_together_without_another_prompt(): void
    {
        $this->actingAs($this->account('business'));
        $path = $this->sessionPath();
        $this->upload($path);
        $this->mock(ExcelQuotationWebSearch::class, function ($mock): void {
            $mock->shouldReceive('lookupExchangeRate')->once()->andReturn(['available' => true, 'rate' => '7.25']);
            $mock->shouldReceive('searchMaterialPrice')->once()->andReturn(['candidates' => [['suggested_price' => '4600']]]);
        });
        ExcelQuotationAgent::fake([['prices' => [['id' => '*', 'value' => '5900']], 'search' => ['0:16']]])->preventStrayPrompts();
        $snapshot = $this->turn($path, ['content' => '钢材都是5900，覆膜胶合板查网价']);
        $card = $snapshot['parameter_ledger']['clarification_card'];
        $rate = $this->cardOptions($card, 'columns')['custom_fx']['fields'][0];
        $this->assertSame('fx_rate', $rate['key']);
        $this->assertSame('digit', $rate['input_type']);
        $this->assertSame('7.25', $rate['suggested_value']);
        $this->assertTrue($rate['required']);
        $large = $this->cardOptions($card, 'large')['custom_prices']['fields'][0];
        $this->assertSame('0:11', $large['key']);
        $this->assertStringContainsString('5900', $large['placeholder']);
        $prices = $this->cardOptions($card, 'remaining')['custom_prices']['fields'];
        $this->assertSame(['0:16', '0:17'], array_column($prices, 'key'));
        $this->assertSame(['元/t', '元/m²'], array_column($prices, 'unit'));
        $this->assertSame('4600', $prices[0]['suggested_value']);
        $this->assertNull($prices[1]['suggested_value']);

        $answers = ['quantity' => 'G', 'columns' => 'custom_fx', 'large' => 'custom_prices', 'remaining' => 'custom_prices'];
        $inputs = ['columns' => ['fx_rate' => '7.20'], 'large' => ['0:11' => '6200'], 'remaining' => ['0:16' => '4650']];
        $payload = ['client_request_id' => (string) Str::uuid(), 'card_id' => $card['id'], 'answers' => $answers, 'inputs' => $inputs];
        $ready = $this->turn($path, $payload);
        $this->assertSame('ready_to_generate', $ready['status']);
        $this->assertSame('7.20', $ready['fill_plan']['fx_rate']);
        $this->assertSame('core', $ready['fill_plan']['target_columns']);
        $rows = array_column($ready['fill_plan']['rows'], null, 'id');
        $this->assertSame('6200', $rows['0:11']['unit_price_cny']);
        $this->assertSame('4650', $rows['0:16']['unit_price_cny']);
        $this->assertArrayNotHasKey('0:17', $rows);
        $message = collect($ready['messages'])->firstWhere('client_request_id', $payload['client_request_id']);
        $this->assertEquals(['choices' => $answers, 'inputs' => $inputs], $message['answers']);
        foreach (['G', '7.20', '挂篮', '6200', '元/t', '覆膜胶合板', '4650'] as $part) {
            $this->assertStringContainsString($part, $message['content']);
        }

        $this->postJson($path.'/messages', $payload)->assertAccepted()->assertJsonPath('id', $message['id']);
        $this->postJson($path.'/messages', [...$payload, 'answers' => [...$answers, 'quantity' => 'E']])->assertConflict();
        $payload['inputs']['remaining']['0:16'] = '4660';
        $this->postJson($path.'/messages', $payload)->assertConflict();
        Queue::assertPushed(RunExcelQuotationTurn::class, 2);
    }

    public function test_missing_weight_and_unavailable_rate_can_be_filled_in_a_usd_only_template(): void
    {
        $path = $this->sessionWithRows([['承台', 't', null]], '合价（美元）');
        $this->mock(ExcelQuotationWebSearch::class, function ($mock): void {
            $mock->shouldReceive('lookupExchangeRate')->once()->andReturn(['available' => false]);
        });
        ExcelQuotationAgent::fake([['prices' => [['id' => '*', 'value' => '5600']]]])->preventStrayPrompts();
        $card = $this->turn($path, ['content' => '每吨5600'])['parameter_ledger']['clarification_card'];
        $this->assertSame(['custom_fx'], array_keys($this->cardOptions($card, 'columns')));
        $weight = $this->cardOptions($card, 'terms')['fill_quantities']['fields'][0];
        $this->assertSame('0:2', $weight['key']);
        $this->assertSame('t', $weight['unit']);
        $this->assertTrue($weight['required']);
        $answers = ['columns' => 'custom_fx', 'terms' => 'fill_quantities'];
        $payload = ['card_id' => $card['id'], 'answers' => $answers];
        $this->postJson($path.'/messages', [...$payload, 'client_request_id' => Str::uuid(), 'inputs' => ['columns' => ['fx_rate' => '7']]])->assertUnprocessable();
        $ready = $this->turn($path, [...$payload, 'inputs' => ['columns' => ['fx_rate' => '7'], 'terms' => ['0:2' => '2.5']]]);
        $this->assertSame('2.5', $ready['parameter_ledger']['quantities']['0:2']);
        $writes = array_column($ready['fill_plan']['cell_writes'], 'numeric_value', 'coordinate');
        $this->assertSame('2.5', $writes['C2']);
        $this->assertSame('2000.00', $writes['D2']);
        $this->postJson($path.'/generate', ['plan_version' => 1])->assertOk()->assertJsonPath('files.1.meta.format_verified', true);
    }

    public function test_six_price_fields_require_one_entry_and_only_accept_declared_positive_decimals(): void
    {
        $path = $this->sessionWithRows(array_fill(0, 6, ['钢材', 't', 2]));
        ExcelQuotationAgent::fake([['prices' => []]])->preventStrayPrompts();
        $card = $this->turn($path, ['content' => '先核对材料'])['parameter_ledger']['clarification_card'];
        $this->assertCount(6, $this->cardOptions($card, 'remaining')['custom_prices']['fields']);
        $payload = ['client_request_id' => (string) Str::uuid(), 'card_id' => $card['id'], 'answers' => ['remaining' => 'custom_prices']];
        $invalid = [[], ['remaining' => ['0:2' => '1', '0:8' => '2']], ['remaining' => ['bulk_note' => '钢材单价123']],
            ['remaining' => ['0:2' => '1'], 'terms' => ['note' => '额外内容']]];
        foreach (['', '0', '-1', '1e3', '1234567890123', '1.000000001', ['1']] as $value) {
            $invalid[] = ['remaining' => ['0:2' => $value]];
        }
        foreach ($invalid as $inputs) {
            $this->postJson($path.'/messages', [...$payload, 'inputs' => $inputs])->assertUnprocessable();
        }
        $this->postJson($path.'/messages', ['client_request_id' => Str::uuid(), 'content' => '报价', 'inputs' => ['remaining' => ['0:2' => '1']]])->assertUnprocessable();
        Queue::assertPushed(RunExcelQuotationTurn::class, 1);
        $ready = $this->turn($path, [...$payload, 'inputs' => ['remaining' => ['0:3' => '123.456', '0:5' => '98']]]);
        $this->assertSame(['0:3', '0:5'], array_column($ready['fill_plan']['rows'], 'id'));
        $this->assertSame('442.91', $ready['fill_plan']['total_yuan']);
    }

    public function test_web_option_only_allows_supplemental_prices_for_rows_without_a_reference(): void
    {
        $path = $this->sessionWithRows([['覆膜胶合板', 't', 27], ['木模板', 'm²', 50]]);
        $this->mock(ExcelQuotationWebSearch::class, function ($mock): void {
            $mock->shouldReceive('searchMaterialPrice')->twice()->andReturn(
                ['candidates' => [['suggested_price' => '4600']]], ['candidates' => [['suggested_price' => null]]]);
        });
        ExcelQuotationAgent::fake([['search' => ['0:2', '0:3']]])->preventStrayPrompts();
        $card = $this->turn($path, ['content' => '查询两种模板网价'])['parameter_ledger']['clarification_card'];
        $fields = $this->cardOptions($card, 'remaining')['web']['fields'];
        $this->assertSame(['0:3'], array_column($fields, 'key'));
        $this->assertFalse($fields[0]['required']);
        $payload = ['card_id' => $card['id'], 'answers' => ['remaining' => 'web']];
        $this->postJson($path.'/messages', [...$payload, 'client_request_id' => Str::uuid(), 'inputs' => ['remaining' => ['0:2' => '1']]])->assertUnprocessable();
        $ready = $this->turn($path, [...$payload, 'inputs' => ['remaining' => ['0:3' => '38']]]);
        $this->assertSame(['4600', '38'], array_column($ready['fill_plan']['rows'], 'unit_price_cny'));
        $this->assertTrue($ready['parameter_ledger']['web_evidence']['0:2']['confirmed']);
    }

    public function test_custom_note_is_extracted_once_after_inline_prices_and_open_question_are_settled(): void
    {
        $path = $this->sessionWithRows([['承台', 't', 2], ['T梁', 't', 3]]);
        ExcelQuotationAgent::fake([
            ['clarification' => '承台重量是否需要调整？', 'freight' => true],
            ['quantities' => [['id' => '0:2', 'value' => '4']]],
        ])->preventStrayPrompts();
        $card = $this->turn($path, ['content' => '重量待定，450公里运费'])['parameter_ledger']['clarification_card'];
        $note = $this->cardOptions($card, 'terms')['custom_note']['fields'][0];
        $this->assertSame('text', $note['input_type']);
        $this->assertSame('note', $note['key']);
        $payload = ['card_id' => $card['id'], 'answers' => ['remaining' => 'custom_prices', 'terms' => 'custom_note']];
        $prices = ['0:2' => '5800', '0:3' => '6000'];
        foreach (['  ', str_repeat('甲', 2001)] as $invalid) {
            $this->postJson($path.'/messages', [...$payload, 'client_request_id' => Str::uuid(),
                'inputs' => ['remaining' => $prices, 'terms' => ['note' => $invalid]]])->assertUnprocessable();
        }
        $text = '运费已含，承台重量改为4吨';
        $ready = $this->turn($path, [...$payload, 'inputs' => ['remaining' => $prices, 'terms' => ['note' => ' '.$text.' ']]]);
        ExcelQuotationAgent::assertPrompted(function (AgentPrompt $prompt) use ($text): bool {
            $context = json_decode($prompt->prompt, true, flags: JSON_THROW_ON_ERROR);

            return $context['input'] === $text && empty($context['current']['clarification'])
                && $context['current']['active_rules']['0:2']['value'] === '5800';
        });
        $this->assertSame('41200.00', $ready['fill_plan']['total_yuan']);
        $this->assertFalse($ready['parameter_ledger']['freight']);
    }

    public function test_extracted_freight_numbers_cannot_replace_confirmed_large_prices_web_prices_or_blank_rows(): void
    {
        $this->mock(ExcelQuotationWebSearch::class, function ($mock): void {
            $mock->shouldReceive('searchMaterialPrice')->once()->andReturn(['candidates' => [['suggested_price' => '800']]]);
        });
        ExcelQuotationAgent::fake([
            ['prices' => [['id' => '0:2', 'value' => '5000']], 'search' => ['0:3'], 'freight' => true],
            ['prices' => [['id' => '0:2', 'value' => '200'], ['id' => '0:3', 'value' => '200']]],
            ['prices' => [['id' => '0:2', 'value' => '5000']], 'freight' => true],
            ['prices' => [['id' => '*', 'value' => '200']]],
        ])->preventStrayPrompts();
        foreach (['web', 'blank'] as $remaining) {
            $path = $this->sessionWithRows([['挂篮', 't', 1400], ['钢梁', 't', 5]]);
            $card = $this->turn($path, ['content' => '挂篮5000，待议运费'])['parameter_ledger']['clarification_card'];
            $ready = $this->turn($path, ['card_id' => $card['id'],
                'answers' => ['large' => 'ok', 'terms' => 'custom_note', 'remaining' => $remaining],
                'inputs' => ['terms' => ['note' => '450公里运费200已含，不另加']]]);
            $this->assertSame($remaining === 'web' ? ['5000', '800'] : ['5000'], array_column($ready['fill_plan']['rows'], 'unit_price_cny'));
        }
    }

    public function test_missing_weights_and_a_note_share_one_turn_and_user_numbers_take_precedence(): void
    {
        $path = $this->sessionWithRows([['承台', 't', null], ['钢梁', 't', 5]]);
        ExcelQuotationAgent::fake([
            ['prices' => [['id' => '0:2', 'value' => '5000']], 'freight' => true],
            ['prices' => [['id' => '0:3', 'value' => '200']], 'quantities' => [['id' => '0:2', 'value' => '450']]],
        ])->preventStrayPrompts();
        $card = $this->turn($path, ['content' => '承台5000，运费待确认'])['parameter_ledger']['clarification_card'];
        $options = $this->cardOptions($card, 'terms');
        $this->assertSame(['0:2', 'note'], array_column($options['custom_note']['fields'], 'key'));
        $this->assertSame(['0:2'], array_column($options['included']['fields'], 'key'));
        $ready = $this->turn($path, ['card_id' => $card['id'],
            'answers' => ['terms' => 'custom_note', 'remaining' => 'custom_prices'],
            'inputs' => ['terms' => ['0:2' => '2.1', 'note' => '450公里运费200已含，不另加'], 'remaining' => ['0:3' => '6000']]]);
        $this->assertSame('2.1', $ready['parameter_ledger']['quantities']['0:2']);
        $this->assertSame('6000', $ready['parameter_ledger']['active_rules']['0:3']['value']);
        $this->assertSame('40500.00', $ready['fill_plan']['total_yuan']);
    }

    public function test_legacy_card_without_any_bound_quantity_column_keeps_history_readable(): void
    {
        $path = $this->sessionWithRows([['承台', 't', 2]]);
        ExcelQuotationAgent::fake([['prices' => []]])->preventStrayPrompts();
        $snapshot = $this->turn($path, ['content' => '先看明细']);
        $ledger = $snapshot['parameter_ledger'];
        $ledger['clarification_card']['questions'][0]['options'] = [['value' => 'manual', 'label' => '请检查模板数量列']];
        $blueprint = $snapshot['workbook_blueprint'];
        $blueprint['sheets'][0]['quantity_columns'] = [];
        ExcelQuotationSession::findOrFail($snapshot['id'])->update(['parameter_ledger' => $ledger, 'workbook_blueprint' => $blueprint]);
        $this->getJson($path)->assertOk()->assertJsonPath('parameter_ledger.clarification_card', null)
            ->assertJsonPath('messages.2.content', '先看明细')->assertJsonPath('active_run_error', fn (string $error): bool => str_contains($error, '重新上传'));
    }

    public function test_bulk_pricing_does_not_resolve_a_deferred_question_when_the_user_only_fills_weight(): void
    {
        $path = $this->sessionWithRows([['承台', 't', null], ...array_fill(0, 7, ['钢材', 't', 2])]);
        ExcelQuotationAgent::fake([
            ['prices' => [['id' => '0:2', 'value' => '5000']], 'clarification' => '承台税费是否已含？'],
            ['prices' => [['id' => '*', 'value' => '6000']], 'clarification' => ''],
        ])->preventStrayPrompts();
        $card = $this->turn($path, ['content' => '承台5000，税费待确认'])['parameter_ledger']['clarification_card'];
        $next = $this->turn($path, ['card_id' => $card['id'],
            'answers' => ['terms' => 'fill_quantities', 'remaining' => 'custom_prices'],
            'inputs' => ['terms' => ['0:2' => '2.1'], 'remaining' => ['bulk_note' => '其他统一6000']]]);
        $this->assertNull($next['fill_plan']);
        $this->assertCount(8, $next['parameter_ledger']['active_rules']);
        $remaining = $next['parameter_ledger']['clarification_card'];
        $this->assertSame('承台税费是否已含？', $remaining['questions'][0]['title']);
        $this->assertSame(['custom_note'], array_keys($this->cardOptions($remaining, 'terms')));
    }

    public function test_seven_remaining_rows_use_a_bulk_note_with_the_terms_note_in_one_prompt(): void
    {
        $path = $this->sessionWithRows(array_fill(0, 7, ['钢材', 't', 2]));
        ExcelQuotationAgent::fake([
            ['clarification' => '补充说明？'],
            ['prices' => [['id' => '*', 'value' => '5900']]],
        ])->preventStrayPrompts();
        $card = $this->turn($path, ['content' => '稍后补充'])['parameter_ledger']['clarification_card'];
        $fields = $this->cardOptions($card, 'remaining')['custom_prices']['fields'];
        $this->assertSame(['bulk_note'], array_column($fields, 'key'));
        $this->assertSame('text', $fields[0]['input_type']);
        $this->assertTrue($fields[0]['required']);
        $ready = $this->turn($path, ['card_id' => $card['id'], 'answers' => ['remaining' => 'custom_prices', 'terms' => 'custom_note'],
            'inputs' => ['remaining' => ['bulk_note' => '钢材统一5900'], 'terms' => ['note' => '含运费']]]);

        ExcelQuotationAgent::assertPrompted(function (AgentPrompt $prompt): bool {
            $text = json_decode($prompt->prompt, true, flags: JSON_THROW_ON_ERROR)['input'];

            return str_contains($text, '钢材统一5900') && str_contains($text, '含运费');
        });
        $this->assertCount(7, $ready['fill_plan']['rows']);
    }

    public function test_an_open_legacy_manual_card_can_be_reopened_and_submitted_inline(): void
    {
        $path = $this->sessionWithRows([['承台', 't', 2]]);
        ExcelQuotationAgent::fake([['prices' => []]])->preventStrayPrompts();
        $snapshot = $this->turn($path, ['content' => '先核对材料']);
        $ledger = $snapshot['parameter_ledger'];
        $ledger['clarification_card']['questions'][0]['options'] = [['value' => 'manual', 'label' => '我会单独发消息补充']];
        $session = ExcelQuotationSession::findOrFail($snapshot['id']);
        $session->update(['parameter_ledger' => $ledger]);
        $message = ExcelQuotationMessage::findOrFail(last($snapshot['messages'])['id']);
        $message->update(['cards' => [$ledger['clarification_card']]]);

        $reopened = $this->getJson($path)->assertOk()->json();
        $card = $reopened['parameter_ledger']['clarification_card'];
        $this->assertSame($ledger['clarification_card']['id'], $card['id']);
        $this->assertEquals($card, last($reopened['messages'])['cards'][0]);
        $this->assertSame('0:2', $this->cardOptions($card, 'remaining')['custom_prices']['fields'][0]['key']);
        $this->assertSame($ledger['clarification_card'], $message->refresh()->cards[0]);
        $ready = $this->turn($path, ['card_id' => $card['id'], 'answers' => ['remaining' => 'custom_prices'],
            'inputs' => ['remaining' => ['0:2' => '5850']]]);
        $this->assertSame('11700.00', $ready['fill_plan']['total_yuan']);
    }

    public function test_previously_queued_flat_answers_are_retryable_and_still_apply_without_a_prompt(): void
    {
        $path = $this->sessionWithRows([['承台', 't', 2]]);
        ExcelQuotationAgent::fake([['prices' => [['id' => '*', 'value' => '5900']], 'freight' => true]])->preventStrayPrompts();
        $card = $this->turn($path, ['content' => '每吨5900，运费待确认'])['parameter_ledger']['clarification_card'];
        $payload = ['client_request_id' => (string) Str::uuid(), 'card_id' => $card['id'], 'answers' => ['terms' => 'included']];
        $id = $this->postJson($path.'/messages', $payload)->assertAccepted()->json('id');
        ExcelQuotationMessage::findOrFail($id)->update(['answers' => $payload['answers']]);
        $this->postJson($path.'/messages', [...$payload, 'inputs' => []])->assertAccepted()->assertJsonPath('id', $id);
        (new RunExcelQuotationTurn($id))->handle(app(ExcelQuotationPlanner::class));
        $this->getJson($path)->assertJsonPath('fill_plan.total_yuan', '11800.00')->assertJsonPath('parameter_ledger.freight', false);
        Queue::assertPushed(RunExcelQuotationTurn::class, 2);
    }

    public function test_multi_turn_review_edit_generate_and_download(): void
    {
        $this->actingAs($this->account('business'));
        $path = $this->sessionPath();
        $this->upload($path);
        $this->mock(ExcelQuotationWebSearch::class, function ($mock): void {
            $mock->shouldReceive('lookupExchangeRate')->once()->andReturn(['available' => true, 'rate' => '7.1', 'requires_user_confirmation' => true]);
            $mock->shouldReceive('searchMaterialPrice')->twice()->andReturn(
                ['candidates' => [['suggested_price' => '4600', 'requires_user_confirmation' => true]]],
                ['candidates' => [['suggested_price' => '38', 'requires_user_confirmation' => true]]]);
        });
        ExcelQuotationAgent::fake([
            ['prices' => [['id' => '*', 'value' => '5250']]],
            ['revoked' => ['5250'], 'prices' => [['id' => '0:5', 'value' => '5850'], ['id' => '0:6', 'value' => '6000'], ['id' => '*', 'value' => '5900']],
                'freight' => true, 'search' => ['0:16', '0:17']],
        ])->preventStrayPrompts();
        $first = $this->turn($path, ['content' => '单价5250 元人民币']);
        Queue::assertPushedOn('ai', RunExcelQuotationTurn::class);
        Queue::assertPushed(RunExcelQuotationTurn::class, 1);
        $this->assertNull($first['fill_plan']);
        $this->assertArrayNotHasKey('0:16', $first['parameter_ledger']['active_rules']);
        $this->assertArrayNotHasKey('0:17', $first['parameter_ledger']['active_rules']);
        $next = $this->turn($path, ['content' => '5250先不用参考，承台5850，T梁6000，其他都是5900。木模板和覆膜胶合板按网价，450公里，运费200']);
        $ledger = $next['parameter_ledger'];
        $this->assertSame(['5250'], $ledger['revoked']);
        $this->assertSame('5850', $ledger['active_rules']['0:5']['value']);
        $this->assertSame('6000', $ledger['active_rules']['0:6']['value']);
        $this->assertSame('5900', $ledger['active_rules']['0:11']['value']);
        $this->assertArrayNotHasKey('fx_rate', $ledger);
        $this->assertNull($next['fill_plan']);
        $card = $ledger['clarification_card'];
        $this->assertCount(5, $card['questions']);
        $answers = ['quantity' => 'G', 'columns' => 'core_fx', 'large' => 'ok', 'terms' => 'included', 'remaining' => 'web'];
        $this->postJson($path.'/messages', ['client_request_id' => Str::uuid(), 'card_id' => $first['parameter_ledger']['clarification_card']['id'], 'answers' => $answers])->assertConflict();
        $this->postJson($path.'/messages', ['client_request_id' => Str::uuid(), 'card_id' => $card['id'], 'answers' => ['quantity' => 'X']])->assertUnprocessable();
        $ready = $this->turn($path, ['card_id' => $card['id'], 'answers' => $answers]);
        $this->assertSame('ready_to_generate', $ready['status']);
        $this->assertCount(13, $ready['fill_plan']['calculated_rows']);
        $this->assertSame('38', $ready['fill_plan']['rows'][12]['unit_price_cny']);
        $this->assertSame('7.1', $ready['fill_plan']['fx_rate']);
        $this->assertTrue($ready['fill_plan']['calculated_rows'][6]['warning']);
        ExcelQuotationAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === 'gpt-6.3-astra' && $prompt->provider->name() === 'aimon');
        $this->patchJson($path.'/fill-plan', ['plan_version' => 1, 'row' => 90, 'sheet' => '询价', 'qty' => '1'])->assertUnprocessable();
        $edit = ['plan_version' => 1, 'row' => 5, 'sheet' => '询价', 'unit_price_cny' => '7000', 'qty' => '10', 'fx_rate' => '7'];
        $this->patchJson($path.'/fill-plan', $edit)->assertOk()->assertJsonPath('fill_plan.calculated_rows.0.cny_wan', '7.00')
            ->assertJsonPath('fill_plan.calculated_rows.0.usd_wan', '1.00')->assertJsonPath('plan_version', 2);
        $this->patchJson($path.'/fill-plan', $edit)->assertConflict();
        $this->postJson($path.'/generate', ['plan_version' => 1])->assertConflict();
        $result = $this->postJson($path.'/generate', ['plan_version' => 2])->assertOk()->assertJsonPath('files.1.meta.format_verified', true)
            ->assertJsonPath('files.1.revision', 1)->json();
        $this->postJson($path.'/fill-plan', ['plan_version' => 2, 'target_columns' => 'cny'], ['X-HTTP-Method-Override' => 'PATCH'])->assertOk()->assertJsonPath('plan_version', 3);
        $second = $this->postJson($path.'/generate', ['plan_version' => 3])->assertOk()->assertJsonPath('files.2.revision', 2)->json();
        foreach ([$result, $second] as $snapshot) {
            $url = last($snapshot['messages'])['cards'][0]['content_url'];
            $bytes = $this->get($url)->assertOk()->streamedContent();
            $this->assertStringStartsWith('PK', $bytes);
            $process = new Process(['python3', '-B', '-c', 'import sys,io,openpyxl; s=openpyxl.load_workbook(io.BytesIO(sys.stdin.buffer.read()),data_only=True).active; print(s["G5"].value,s["H5"].value,s["I5"].value,s["R5"].value)'], input: $bytes);
            $this->assertSame($snapshot['plan_version'] === 2 ? '10 7 1 None' : '10 7 None None', trim($process->mustRun()->getOutput()));
        }
        $this->assertDatabaseCount('excel_quotation_files', 3);
        Queue::assertPushed(RunExcelQuotationTurn::class, 3);
    }

    public function test_real_sdk_transport_uses_only_the_requested_model_with_no_persistent_store(): void
    {
        config(['ai.default' => 'ark', 'ai.providers.aimon.url' => 'https://mock.test/v1', 'ai.providers.aimon.key' => 'fake']);
        Http::fake(['mock.test/v1/responses' => Http::response([
            'status' => 'completed', 'model' => 'gpt-6.3-astra', 'output' => [['type' => 'message', 'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => '{"prices":[{"id":"*","value":"5250"}]}']]]],
        ])]);
        $delta = (new ExcelQuotationAgent)->extract(['input' => '单价5250']);
        $this->assertSame('5250', $delta['prices'][0]['value']);
        Http::assertSent(fn ($request): bool => $request['model'] === 'gpt-6.3-astra'
            && $request['store'] === false && $request['text']['format']['strict'] === true);
        $this->assertSame('ark', config('ai.default'));
    }

    public function test_manual_terms_revocation_unsupported_price_and_explicit_blank_rows(): void
    {
        $this->actingAs($this->account('admin'));
        $path = $this->sessionPath();
        $this->upload($path);
        ExcelQuotationAgent::fake([
            ['prices' => [['id' => '*', 'value' => '5250']], 'target_columns' => 'cny', 'freight' => true],
            ['revoked' => ['5250'], 'prices' => [['id' => '*', 'value' => '5900'], ['id' => '0:16', 'value' => '5900'], ['id' => '0:17', 'value' => '99']]],
        ])->preventStrayPrompts();
        $this->turn($path, ['content' => '单价5250，运费和450公里，先只填人民币列']);
        $next = $this->turn($path, ['content' => '上面单价不用参考。覆膜胶合板先不填，其他都是5900']);
        $ledger = $next['parameter_ledger'];
        $this->assertSame(['5250'], $ledger['revoked']);
        $this->assertArrayNotHasKey('0:16', $ledger['active_rules']);
        $this->assertArrayNotHasKey('0:17', $ledger['active_rules']);
        $this->assertTrue($ledger['freight']);
        $ready = $this->turn($path, ['card_id' => $ledger['clarification_card']['id'],
            'answers' => ['quantity' => 'G', 'terms' => 'included', 'remaining' => 'blank', 'large' => 'ok']]);
        $this->assertCount(11, $ready['fill_plan']['rows']);
        $this->assertNull($ready['fill_plan']['fx_rate']);
        $this->assertNotContains('I5', array_column($ready['fill_plan']['cell_writes'], 'coordinate'));
        $this->assertNotContains('H16', array_column($ready['fill_plan']['cell_writes'], 'coordinate'));
        $this->patchJson($path.'/fill-plan', ['target_columns' => 'core', 'plan_version' => 1])->assertUnprocessable();
        $this->getJson($path)->assertJsonPath('plan_version', 1);
        Http::assertNothingSent();
    }

    public function test_failed_job_is_private_and_recoverable_and_reused_ids_cannot_change_the_payload(): void
    {
        $this->actingAs($this->account('business'));
        $path = $this->sessionPath();
        $this->upload($path);
        $key = (string) Str::uuid();
        $id = $this->postJson($path.'/messages', ['client_request_id' => $key, 'content' => '单价5000'])->assertAccepted()->json('id');
        $this->postJson($path.'/messages', ['client_request_id' => $key, 'content' => '单价6000'])->assertConflict();
        (new RunExcelQuotationTurn($id))->failed(new \RuntimeException('private diagnostic'));
        $this->getJson($path)->assertJsonPath('active_run_status', 'failed')->assertDontSee('private diagnostic');
        $this->postJson($path.'/messages', ['client_request_id' => Str::uuid(), 'content' => '单价6000'])->assertAccepted();
        Queue::assertPushed(RunExcelQuotationTurn::class, 2);
    }
}
