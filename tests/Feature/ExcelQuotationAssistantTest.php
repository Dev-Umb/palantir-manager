<?php

namespace Tests\Feature;

use App\Ai\Agents\ExcelQuotationAgent;
use App\Jobs\RunExcelQuotationTurn;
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
        Queue::assertPushed(RunExcelQuotationTurn::class,2);
    }
}
