<?php

namespace App\Console\Commands;

use App\Actions\InvoiceStationService;
use App\Actions\InvoiceStationUploads;
use App\Actions\ReimbursementBatchService;
use App\Jobs\BuildDraftVoucherPdf;
use App\Jobs\BuildReimbursementVoucherPdf;
use App\Jobs\NotifyReimbursementDraftsReady;
use App\Models\InvoiceStationItem;
use App\Models\ReimbursementBatch;
use App\Models\ReimbursementBatchFile;
use App\Models\ReimbursementDraftVoucherPdf;
use App\Models\ReimbursementVoucherPdf;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ReconcileReimbursementBatches extends Command
{
    protected $signature = 'reimbursements:reconcile-batches';

    protected $description = 'Recover interrupted invoice tasks and clear temporary memory files';

    public function handle(ReimbursementBatchService $service, InvoiceStationService $station, InvoiceStationUploads $uploads): int
    {
        $staleFiles = ReimbursementBatchFile::where('status', 'processing')->where('updated_at', '<', now()->subMinutes(config('reimbursements.stale_minutes')));
        $queue = config('queue.connections.invoice_batches');
        $this->reconcileDraftPdfs($queue);
        ReimbursementVoucherPdf::where('status', 'pending')->where('updated_at', '<', now()->subMinutes(config('reimbursements.stale_minutes')))
            ->select('id')->eachById(function (ReimbursementVoucherPdf $pdf) use ($queue): void {
                if (! DB::connection($queue['connection'])->table($queue['table'])
                    ->where('queue', $queue['queue'])->whereLike('payload', '%'.$pdf->id.'%')->exists()) {
                    BuildReimbursementVoucherPdf::dispatch($pdf->id);
                }
            });
        $staleFiles->clone()->select('id')->eachById(function (ReimbursementBatchFile $file) use ($staleFiles, $queue): void {
            $jobExists = DB::connection($queue['connection'])->table($queue['table'])
                ->where('queue', $queue['queue'])->whereLike('payload', '%'.$file->id.'%')->exists();
            if (! $jobExists) {
                $staleFiles->clone()->whereKey($file->id)->update(['status' => 'failed', 'error' => '处理已中断，请重试。']);
            }
        });
        InvoiceStationItem::where('recognition_status', 'processing')->where('updated_at', '<', now()->subMinutes(20))
            ->eachById(function (InvoiceStationItem $item) use ($queue, $station): void {
                if (! DB::connection($queue['connection'])->table($queue['table'])
                    ->where('queue', $queue['queue'])->whereLike('payload', '%'.$item->id.'%')->exists()) {
                    $station->fail($item, '识别已中断，请点击重新识别。', onlyStale: true);
                }
            });
        InvoiceStationItem::where('recognition_status', 'uploading')->where('updated_at', '<', now()->subDay())
            ->eachById($uploads->discardExpired(...));
        $missingOriginals = ReimbursementBatchFile::availableForDraft()
            ->whereIn('status', ['failed', 'recognized'])->select('batch_id');
        ReimbursementBatch::where(fn ($batches) => $batches->where('status', 'processing')
            ->orWhere(fn ($query) => $query->whereIn('status', ['completed', 'attention'])->whereIn('id', $missingOriginals)))
            ->eachById(fn ($batch) => $service->finish($batch));
        ReimbursementBatch::where('draft_notice_status', 'pending')->where('updated_at', '<', now()->subMinutes(10))
            ->eachById(fn ($batch) => NotifyReimbursementDraftsReady::dispatch($batch->id));
        foreach ([config('reimbursements.batch_memory_path'), storage_path('app/private/tmp-invoices')] as $root) {
            if (! is_dir($root)) {
                continue;
            }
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

    private function reconcileDraftPdfs(array $queue): void
    {
        $cutoff = now()->subHours(ReimbursementDraftVoucherPdf::LIFETIME_HOURS);
        ReimbursementDraftVoucherPdf::where('updated_at', '<=', $cutoff)
            ->orWhereDoesntHave('draft', fn ($query) => $query->whereNull('version_id'))
            ->eachById(fn (ReimbursementDraftVoucherPdf $pdf) => $pdf->discard());
        ReimbursementDraftVoucherPdf::where('status', 'pending')->where('updated_at', '<', now()->subMinutes(config('reimbursements.stale_minutes')))
            ->select('id')->eachById(function (ReimbursementDraftVoucherPdf $pdf) use ($queue): void {
                if (! DB::connection($queue['connection'])->table($queue['table'])
                    ->where('queue', $queue['queue'])->whereLike('payload', '%'.$pdf->id.'%')->exists()) {
                    BuildDraftVoucherPdf::dispatch($pdf->id);
                }
            });

        $disk = Storage::disk('local');
        foreach ($disk->files(ReimbursementDraftVoucherPdf::DIRECTORY) as $key) {
            $id = pathinfo($key, PATHINFO_FILENAME);
            if (Str::isUuid($id) && str_ends_with($key, '.pdf') && $disk->exists($key)
                && $disk->lastModified($key) < $cutoff->timestamp && ! ReimbursementDraftVoucherPdf::whereKey($id)->exists()) {
                $disk->delete($key);
            }
        }
    }
}
