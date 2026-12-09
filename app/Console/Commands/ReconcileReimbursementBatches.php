<?php

namespace App\Console\Commands;

use App\Actions\ReimbursementBatchService;
use App\Jobs\NotifyReimbursementDraftsReady;
use App\Models\ReimbursementBatch;
use App\Models\ReimbursementBatchFile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileReimbursementBatches extends Command
{
    protected $signature = 'reimbursements:reconcile-batches';

    protected $description = 'Recover interrupted invoice tasks and clear temporary memory files';

    public function handle(ReimbursementBatchService $service): int
    {
        $staleFiles = ReimbursementBatchFile::where('status', 'processing')->where('updated_at', '<', now()->subMinutes(20));
        $queue = config('queue.connections.invoice_batches');
        $staleFiles->clone()->select('id')->eachById(function (ReimbursementBatchFile $file) use ($staleFiles, $queue): void {
            $jobExists = DB::connection($queue['connection'])->table($queue['table'])
                ->where('queue', $queue['queue'])->whereLike('payload', '%'.$file->id.'%')->exists();
            if (! $jobExists) {
                $staleFiles->clone()->whereKey($file->id)->update(['status' => 'failed', 'error' => '处理已中断，请重试。']);
            }
        });
        $missingPdfs = ReimbursementBatchFile::availableForDraft()->where('mime', 'application/pdf')
            ->whereIn('status', ['failed', 'recognized'])->select('batch_id');
        ReimbursementBatch::where(fn ($batches) => $batches->where('status', 'processing')
            ->orWhere(fn ($query) => $query->whereIn('status', ['completed', 'attention'])->whereIn('id', $missingPdfs)))
            ->eachById(fn ($batch) => $service->finish($batch));
        ReimbursementBatch::where('draft_notice_status', 'pending')->where('updated_at', '<', now()->subMinutes(10))
            ->eachById(fn ($batch) => NotifyReimbursementDraftsReady::dispatch($batch->id));
        $root = realpath(config('reimbursements.batch_memory_path'));
        if ($root) {
            foreach (glob($root.'/job-*') as $dir) {
                if (is_dir($dir) && filemtime($dir) < time() - 3600) {
                    foreach (glob($dir.'/*') as $file) {
                        if (is_file($file)) {
                            unlink($file);
                        }
                    }rmdir($dir);
                }
            }
        }

        return self::SUCCESS;
    }
}
