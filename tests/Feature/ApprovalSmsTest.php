<?php

namespace Tests\Feature;

use App\Actions\ReimbursementService;
use App\Jobs\SendApprovalSms;
use App\Models\ReimbursementNotice;
use App\Models\ReimbursementVersion;
use App\Models\User;
use App\Support\WechatLogin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ApprovalSmsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/miniapp/approval-sms';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['wechat.appid' => 'wx-test', 'wechat.secret' => 'test', 'approval_sms.enabled' => true, 'approval_sms.access_key' => 'test', 'approval_sms.secret_key' => 'secret', 'approval_sms.templates' => ['approval' => 'pending', 'progress' => 'update', 'approved' => 'pass', 'rejected' => 'reject']]);
        $this->user = User::factory()->create();
        $version = (string) Str::uuid();
        $id = DB::table('wechat_account_bindings')->insertGetId(['user_id' => $this->user->id, 'appid' => 'wx-test', 'openid' => 'digest', 'version' => $version]);
        $this->actingAs($this->user)->withSession(['wechat_binding' => compact('id', 'version')]);
        Http::preventStrayRequests();
        Http::fake([
            'api.weixin.qq.com/cgi-bin/token*' => Http::response(['access_token' => 'test']),
            'api.weixin.qq.com/wxa/business/*' => fn ($request) => Http::response(['errcode' => 0, 'phone_info' => ['watermark' => ['appid' => $request['code'] === 'wrong' ? 'foreign' : 'wx-test'], 'countryCode' => '86', 'purePhoneNumber' => '13800000000']]),
            'sms.volcengineapi.com/*' => fn ($request) => match ($request['TemplateID']) {
                'denied' => Http::response(['ResponseMetadata' => ['Error' => ['Code' => 'Denied']]]),
                'unclear' => Http::response([], 503),
                default => Http::response(['Result' => ['MessageID' => ['id']]]),
            },
        ]);
    }

    private function enable(): void
    {
        $this->postJson(self::URL, ['action' => 'enable', 'code' => 'valid'])->assertOk()->assertJsonPath('phone', '138****0000')->assertDontSee('13800000000');
        $this->assertNotSame('13800000000', DB::table('wechat_account_bindings')->value('sms_phone'));
    }

    private function notice(ReimbursementVersion $version, string $event): ReimbursementNotice
    {
        return ReimbursementNotice::create(['event' => $event, 'version_id' => $version->id, 'user_id' => $this->user->id, 'message' => 'private']);
    }

    public function test_pending_template_alone_never_sends_applicant_updates(): void
    {
        config(['approval_sms.templates' => ['approval' => 'S1T_1y2pbw46mbkzm']]);
        $this->getJson(self::URL)->assertJsonPath('available', true)->assertJsonPath('types', ['待审批']);
        $this->enable();
        $version = ReimbursementVersion::factory()->create([
            'status' => 'pending',
            'flow' => ['nodes' => [['people' => [['id' => $this->user->id]]]]],
        ]);
        $pending = $this->notice($version, 'approval:0');
        $this->assertSame('integrations', (new SendApprovalSms($pending->id))->queue);
        SendApprovalSms::dispatchSync($pending->id);
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://sms.volcengineapi.com/')
            && $request['TemplateID'] === 'S1T_1y2pbw46mbkzm'
            && $request['Sign'] === '北京探渊科技' && $request['SmsAccount'] === '8305ba5f'
            && $request['TemplateParam'] === '{}');
        foreach (['progress:1', 'approved', 'rejected'] as $event) {
            $this->assertNull($this->notice($version, $event)->sms_status);
        }
        config(['approval_sms.templates' => []]);
        $this->getJson(self::URL)->assertJsonPath('available', false)->assertJsonPath('types', []);
    }

    public function test_removed_template_is_checked_again_before_delivery(): void
    {
        $this->enable();
        $version = ReimbursementVersion::factory()->create(['user_id' => $this->user->id]);
        $notice = $this->notice($version, 'approved');
        config(['approval_sms.templates.approved' => '']);
        SendApprovalSms::dispatchSync($notice->id);
        $this->assertSame('skipped', $notice->fresh()->sms_status);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'sms.volcengineapi.com'));
    }

    public function test_optional_authorization_and_unbind(): void
    {
        $this->getJson(self::URL)->assertJsonPath('prompt', true);
        $this->postJson(self::URL, ['action' => 'skip'])->assertJsonPath('prompt', false);
        $this->postJson(self::URL, ['action' => 'enable', 'phone' => '13800000000'])->assertUnprocessable();
        $this->postJson(self::URL, ['action' => 'enable', 'code' => 'wrong'])->assertUnprocessable();
        $this->enable();
        $this->postJson(self::URL, ['action' => 'disable'])->assertJsonPath('phone', null);
        $this->enable();
        app(WechatLogin::class)->unbind($this->user, $this->user);
        $this->assertDatabaseHas('wechat_account_bindings', ['user_id' => $this->user->id, 'sms_phone' => null, 'sms_version' => null]);
    }

    public function test_only_bound_session_can_change_phone(): void
    {
        $this->flushSession();
        $this->postJson(self::URL, ['action' => 'enable', 'code' => 'valid'])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_current_approver_and_applicant_receive_each_event_once(): void
    {
        $this->enable();
        $version = ReimbursementVersion::factory()->create(['status' => 'pending', 'flow' => ['nodes' => [['people' => [['id' => $this->user->id]]]]]]);
        $this->assertNull($this->notice($version, 'cc:submitted')->sms_status);
        $notice = $this->notice($version, 'approval:0');
        SendApprovalSms::dispatchSync($notice->id);
        SendApprovalSms::dispatchSync($notice->id);
        $this->assertSame('accepted', $notice->fresh()->sms_status);
        $this->assertSame('not_required', $notice->fresh()->delivery_status);
        foreach (['progress:1' => 'pending', 'approved' => 'approved', 'rejected' => 'rejected'] as $event => $status) {
            $application = ReimbursementVersion::factory()->create(['user_id' => $this->user->id, 'status' => $status, 'decisions' => [['node' => 0, 'user_id' => 99]]]);
            SendApprovalSms::dispatchSync($this->notice($application, $event)->id);
        }
        foreach (['pending', 'update', 'pass', 'reject'] as $template) {
            Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://sms.volcengineapi.com/') && $request['TemplateID'] === $template && $request['PhoneNumbers'] === '13800000000' && $request['Sign'] === '北京探渊科技' && $request->hasHeader('Authorization') && ! str_contains($request->body(), 'private'));
        }
        $this->assertCount(4, Http::recorded(fn ($request) => str_contains($request->url(), 'sms.volcengineapi.com')));
    }

    public function test_rotated_binding_withdrawal_and_disabled_channel_do_not_send(): void
    {
        $version = ReimbursementVersion::factory()->create(['user_id' => $this->user->id]);
        $this->assertNull($this->notice($version, 'progress:1')->sms_status);
        $this->enable();
        $old = $this->notice($version, 'approved');
        $this->enable();
        SendApprovalSms::dispatchSync($old->id);
        $this->assertSame('skipped', $old->fresh()->sms_status);
        $version->update(['status' => 'withdrawn']);
        SendApprovalSms::dispatchSync($this->notice($version, 'approval:0')->id);
        config(['approval_sms.enabled' => false]);
        $this->assertNull($this->notice($version, 'rejected')->sms_status);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'sms.volcengineapi.com'));
    }

    public function test_provider_failures_leave_wechat_delivery_and_approval_intact(): void
    {
        $this->enable();
        foreach (['denied' => 'failed', 'unclear' => 'unknown'] as $template => $expected) {
            config(['approval_sms.templates.approved' => $template]);
            $version = ReimbursementVersion::factory()->create(['user_id' => $this->user->id]);
            $notice = $this->notice($version, 'approved');
            $notice->update(['delivery_status' => 'pending']);
            SendApprovalSms::dispatchSync($notice->id);
            SendApprovalSms::dispatchSync($notice->id);
            $this->assertSame($expected, $notice->fresh()->sms_status);
            $this->assertSame('pending', $notice->fresh()->delivery_status);
            $this->assertSame('approved', $version->fresh()->status);
        }
        $this->assertCount(2, Http::recorded(fn ($request) => str_contains($request->url(), 'sms.volcengineapi.com')));
    }

    public function test_countersign_progress_and_final_result_follow_actual_decisions(): void
    {
        $this->enable();
        $people = User::factory()->count(2)->create();
        $version = ReimbursementVersion::factory()->create([
            'user_id' => $this->user->id,
            'status' => 'pending',
            'flow' => ['nodes' => [['mode' => 'all', 'people' => $people->map->only(['id', 'name'])->all()]], 'triggers' => [], 'cc' => []],
        ]);
        foreach ($people as $index => $person) {
            app(ReimbursementService::class)->decide($person, $version, ['node_index' => 0, 'decision' => 'approve']);
            $notice = ReimbursementNotice::where('version_id', $version->id)->where('event', $index ? 'approved' : 'progress:1')->sole();
            $this->assertSame($this->user->id, $notice->user_id);
            SendApprovalSms::dispatchSync($notice->id);
            $this->assertSame('accepted', $notice->fresh()->sms_status);
        }
        $this->assertSame('approved', $version->fresh()->status);
    }
}
