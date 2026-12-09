<?php

namespace App\Jobs;

use App\Integrations\Wechat\WechatClient;
use App\Models\ReimbursementBatch;
use App\Models\ReimbursementDraft;
use App\Models\User;
use App\Support\WechatBinding;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class NotifyReimbursementDraftsReady implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(public string $batchId)
    {
        $this->onQueue('integrations');
    }

    public function handle(WechatClient $client): void
    {
        $batch = ReimbursementBatch::find($this->batchId);
        if (! $batch || $batch->draft_notice_status !== 'pending') {
            return;
        }
        $openid = $batch->draft_notice_binding ? WechatBinding::openid($batch->user_id, $batch->draft_notice_binding) : null;
        $owner = User::find($batch->user_id);
        $template = config('wechat.notify.templates.reimbursement_result');
        $count = ReimbursementDraft::where('batch_id', $batch->id)->whereNull('version_id')->count();
        $pending = ReimbursementBatch::whereKey($batch->id)->where('draft_notice_status', 'pending');
        if (! $openid || ! $owner?->canDo('reimbursements.submit') || $owner->isTimebookOperator() || ! $count || ! config('wechat.notify.enabled') || empty($template['id']) || ! $client->configured()) {
            $pending->update(['draft_notice_status' => 'unavailable']);

            return;
        }
        $values = ['status' => '待核对', 'title' => '报销草稿已完成', 'time' => now('Asia/Shanghai')->format('Y年n月j日 H:i'), 'reason' => '请到体验版核对'.$count.'份报销草稿'];
        $data = array_map(fn ($source) => ['value' => $values[$source]], $template['fields']);
        if (! $pending->update(['draft_notice_status' => 'sending'])) {
            return;
        }
        try {
            $result = $client->sendSubscribeMessage($openid, $template['id'], $data, 'pages/login/login?notice=drafts', 'trial');
        } catch (Throwable $e) {
            // A transport error may follow a successful send. Preserve this uncertainty.
            $batch->forceFill(['draft_notice_status' => 'unknown'])->save();
            report($e);

            return;
        }
        if (in_array($result['errcode'], [-1, 40001, 42001, 40014], true) && $this->attempts() < $this->tries) {
            $batch->forceFill(['draft_notice_status' => 'pending'])->save();
            $this->release($this->backoff[max(0, $this->attempts() - 1)]);

            return;
        }
        $batch->forceFill(['draft_notice_status' => match ($result['errcode']) {
            0 => 'sent', 43101 => 'denied', default => 'failed',
        }])->save();
    }
}
