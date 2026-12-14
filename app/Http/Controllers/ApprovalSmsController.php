<?php

namespace App\Http\Controllers;

use App\Integrations\Volcengine\ApprovalSms;
use App\Integrations\Wechat\WechatClient;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ApprovalSmsController extends Controller
{
    private function binding(Request $request): Builder
    {
        return DB::table('wechat_account_bindings')->where('user_id', $request->user()->id)
            ->where('appid', config('wechat.appid'))->whereNotNull('openid')
            ->where('id', $request->session()->get('wechat_binding.id'))
            ->where('version', $request->session()->get('wechat_binding.version'));
    }

    public function show(Request $request): JsonResponse
    {
        $row = $this->binding($request)->first();
        $phone = $row?->sms_phone ? Crypt::decryptString($row->sms_phone) : null;

        $available = $row !== null && ApprovalSms::enabled();

        return response()->json([
            'available' => $available,
            'types' => $available ? array_values(ApprovalSms::availableTypes()) : [],
            'prompt' => $row && ! $row->sms_prompted && ! $phone,
            'phone' => $phone ? substr_replace($phone, '****', 3, 4) : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, WechatClient $wechat): JsonResponse
    {
        $data = $request->validate(['action' => ['required', 'in:skip,enable,disable'], 'code' => ['required_if:action,enable', 'string', 'max:512']]);
        $query = $this->binding($request);
        abort_unless($query->exists(), 403);
        $changes = ['sms_prompted' => true];
        if ($data['action'] === 'enable') {
            abort_unless(ApprovalSms::enabled() && $wechat->configured(), 422, '短信服务暂不可用');
            try {
                $phone = $wechat->phoneNumber($data['code']);
            } catch (Throwable) {
                abort(422, '未能验证微信手机号，请重新授权中国大陆手机号');
            }
            $changes['sms_phone'] = Crypt::encryptString($phone);
            $changes['sms_version'] = (string) Str::uuid();
        } elseif ($data['action'] === 'disable') {
            $changes['sms_phone'] = null;
            $changes['sms_version'] = null;
        }
        $query->update($changes);

        return $this->show($request);
    }
}
