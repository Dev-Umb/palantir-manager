<?php

namespace App\Jobs;

use App\Models\ExcelQuotationMessage;
use App\Models\ExcelQuotationSession;
use App\Models\User;
use App\Support\ExcelQuotationPlanner;
use App\Support\QuotationAccess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class RunExcelQuotationTurn implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 215;

    public bool $failOnTimeout = true;

    public function __construct(public string $messageId)
    {
        $this->onConnection('ai_database')->onQueue('ai');
    }

    public function handle(ExcelQuotationPlanner $planner): void
    {
        $message = ExcelQuotationMessage::findOrFail($this->messageId);
        $session = ExcelQuotationSession::findOrFail($message->session_id);
        if (! ExcelQuotationMessage::whereKey($message->id)->where('status', 'queued')->update(['status' => 'running'])) {
            return;
        }
        $session->update(['active_run_status' => 'running']);
        abort_unless(config('quotation.excel_assistant.enabled') === true && QuotationAccess::allows(User::find($session->user_id)), 403);
        [$ledger,$cards,$plan] = $planner->turn($session, $message);
        DB::transaction(function () use ($session, $message, $ledger, $cards, $plan): void {
            $current = ExcelQuotationSession::lockForUpdate()->findOrFail($session->id);
            if ($message->refresh()->status !== 'running') {
                return;
            }
            $message->update(['status' => 'completed']);
            $current->update(['active_run_status' => 'completed', 'parameter_ledger' => $ledger]);
            if ($cards) {
                $current->messages()->create(['role' => 'assistant', 'cards' => $cards]);
            }
            if ($plan) {
                $current->publishPlan($plan, $ledger);
            }
        });
    }

    public function failed(?Throwable $error): void
    {
        DB::transaction(function () use ($error): void {
            $message = ExcelQuotationMessage::find($this->messageId);
            if (! $message || ! ExcelQuotationMessage::whereKey($message->id)->whereIn('status', ['queued', 'running'])->update(['status' => 'failed'])) {
                return;
            }
            ExcelQuotationSession::whereKey($message->session_id)->update(['status' => 'failed', 'active_run_status' => 'failed',
                'active_run_error' => $error instanceof ValidationException ? $error->getMessage() : '本轮处理失败，请重新发送或补充明确的报价参数。']);
        });
    }
}
