<?php

namespace App\Jobs;

use App\Actions\ReimbursementService;
use App\Integrations\Volcengine\ApprovalSms;
use App\Models\Reimbursement;
use App\Models\ReimbursementNotice;
use App\Models\ReimbursementVersion;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class SendApprovalSms implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $noticeId)
    {
        $this->onQueue('integrations');
    }

    public function handle(ApprovalSms $sms): void
    {
        $notice = ReimbursementNotice::find($this->noticeId);
        if (! $notice || ! ReimbursementNotice::whereKey($this->noticeId)->where('sms_status', 'pending')->update(['sms_status' => 'sending'])) {
            return;
        }
        try {
            $status = $this->deliver($notice, $sms);
        } catch (Throwable) {
            $status = 'unknown';
        }
        $notice->sms_status = $status;
        $notice->saveQuietly();
    }

    private function deliver(ReimbursementNotice $notice, ApprovalSms $sms): string
    {
        $kind = Str::before($notice->event, ':');
        if (! ApprovalSms::enabled($kind) || ! $notice->sms_version || $notice->created_at->lt(now()->subHour())) {
            return 'skipped';
        }
        $version = ReimbursementVersion::find($notice->version_id);
        if (! $version || Reimbursement::find($version->reimbursement_id)?->latest_version !== $version->number || ! $this->current($notice, $version, $kind)) {
            return 'skipped';
        }
        $phone = DB::table('wechat_account_bindings')->where('user_id', $notice->user_id)
            ->where('appid', config('wechat.appid'))->whereNotNull('openid')
            ->where('sms_version', $notice->sms_version)->value('sms_phone');

        return $phone ? $sms->send(Crypt::decryptString($phone), $kind) : 'skipped';
    }

    private function current(ReimbursementNotice $notice, ReimbursementVersion $version, string $kind): bool
    {
        if ($kind === 'approval') {
            $actor = User::find($notice->user_id);

            return $actor && $notice->event === 'approval:'.$version->node_index && app(ReimbursementService::class)->canDecide($actor, $version);
        }

        return $version->user_id === $notice->user_id && User::whereKey($notice->user_id)->exists() && match ($kind) {
            'progress' => $version->status === 'pending' && $notice->event === 'progress:'.count($version->decisions),
            'approved','rejected' => $version->status === $kind,
            default => false,
        };
    }
}
