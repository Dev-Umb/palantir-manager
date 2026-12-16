<?php

use App\Jobs\SendApprovalSms;
use App\Jobs\SendReimbursementWechatNotice;
use App\Models\ReimbursementNotice;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('xyc:sync-project-notifications')
    ->dailyAt('01:00')
    ->withoutOverlapping();

Schedule::command('xyc:sync-tender-notifications')
    ->dailyAt('07:40')
    ->withoutOverlapping();

Schedule::command('xyc:sync-tender-notifications')
    ->dailyAt('13:40')
    ->withoutOverlapping();

Schedule::command('reimbursements:prepare-daily-notices')->dailyAt('09:00')->timezone('Asia/Shanghai')->withoutOverlapping();

Schedule::call(function (): void {
    ReimbursementNotice::where('delivery_status', 'sending')->where('claimed_at', '<', now()->subMinutes(5))->update(['delivery_status' => 'unknown', 'delivery_error' => 'worker_interrupted']);
    ReimbursementNotice::where('delivery_day', now('Asia/Shanghai')->toDateString())->whereIn('delivery_status', ['pending', 'retry'])->where('attempts', '<', 3)->orderBy('id')->limit(100)->pluck('id')->each(function ($id): void {
        SendReimbursementWechatNotice::dispatch($id)->afterCommit();
    });
})->name('reimbursements:deliver-notices')->everyMinute()->withoutOverlapping();

Schedule::command('reimbursements:reconcile-batches')->everyFiveMinutes()->withoutOverlapping();

Schedule::call(function (): void {
    ReimbursementNotice::where('sms_status', 'sending')->where('updated_at', '<', now()->subMinutes(5))->update(['sms_status' => 'unknown']);
    ReimbursementNotice::where('sms_status', 'pending')->orderBy('id')->limit(100)->pluck('id')->each(function (int $id): void {
        SendApprovalSms::dispatch($id);
    });
})->name('reimbursements:approval-sms')->everyMinute()->withoutOverlapping();

Schedule::command('xyc:sync-website-mail')->everyMinute()->withoutOverlapping(3)->runInBackground();
