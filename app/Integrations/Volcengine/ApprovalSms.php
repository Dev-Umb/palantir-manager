<?php

namespace App\Integrations\Volcengine;

use Illuminate\Support\Facades\Http;

class ApprovalSms
{
    private const HOST = 'sms.volcengineapi.com';

    private const QUERY = 'Action=SendSms&Version=2020-01-01';

    private const LABELS = [
        'approval' => '待审批',
        'progress' => '审批进展',
        'approved' => '审批通过',
        'rejected' => '审批驳回',
    ];

    /** @return array<string, string> */
    public static function availableTypes(): array
    {
        return array_filter(self::LABELS, fn (string $kind): bool => filled(config('approval_sms.templates.'.$kind)), ARRAY_FILTER_USE_KEY);
    }

    public static function enabled(?string $kind = null): bool
    {
        return config('approval_sms.enabled') === true
            && filled(config('approval_sms.access_key')) && filled(config('approval_sms.secret_key'))
            && filled(config('approval_sms.account')) && filled(config('approval_sms.sign'))
            && ($kind === null ? self::availableTypes() !== [] : isset(self::availableTypes()[$kind]));
    }

    public function send(string $phone, string $kind): string
    {
        $body = json_encode([
            'SmsAccount' => config('approval_sms.account'),
            'Sign' => config('approval_sms.sign'),
            'TemplateID' => config('approval_sms.templates.'.$kind),
            'TemplateParam' => '{}',
            'PhoneNumbers' => $phone,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $date = now('UTC')->format('Ymd\THis\Z');
        $hash = hash('sha256', $body);
        $headers = "content-type:application/json\nhost:".self::HOST."\nx-content-sha256:$hash\nx-date:$date\n";
        $signed = 'content-type;host;x-content-sha256;x-date';
        $canonical = "POST\n/\n".self::QUERY."\n$headers\n$signed\n$hash";
        $scope = substr($date, 0, 8).'/cn-north-1/volcSMS/request';
        $key = config('approval_sms.secret_key');
        foreach (explode('/', $scope) as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }
        $signature = hash_hmac('sha256', "HMAC-SHA256\n$date\n$scope\n".hash('sha256', $canonical), $key);
        $access = config('approval_sms.access_key');
        $response = Http::withoutRedirecting()->connectTimeout(3)->timeout(8)->withHeaders([
            'X-Date' => $date, 'X-Content-Sha256' => $hash,
            'Authorization' => "HMAC-SHA256 Credential=$access/$scope, SignedHeaders=$signed, Signature=$signature",
        ])->withBody($body, 'application/json')->post('https://'.self::HOST.'/?'.self::QUERY);
        if ($response->json('ResponseMetadata.Error.Code')) {
            return 'failed';
        }

        return $response->successful() && filled($response->json('Result.MessageID.0')) ? 'accepted' : 'unknown';
    }
}
