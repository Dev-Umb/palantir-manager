<?php

namespace App\Jobs;

use App\Actions\ReimbursementDraftVoucherPdfs;
use App\Models\ReimbursementDraftVoucherPdf;
use App\Support\BusinessFileStorage;
use App\Support\VoucherPdfMerger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

class BuildDraftVoucherPdf implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 180;

    public array $backoff = [15, 60];

    public function __construct(public string $pdfId)
    {
        $this->onConnection('invoice_batches')->onQueue('invoice-batches');
    }

    /** @return list<WithoutOverlapping> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('draft-voucher-'.$this->pdfId))->dontRelease()->expireAfter(210)];
    }

    public function handle(ReimbursementDraftVoucherPdfs $drafts, VoucherPdfMerger $merger, BusinessFileStorage $storage): void
    {
        $pdf = ReimbursementDraftVoucherPdf::where('status', 'pending')->find($this->pdfId);
        if (! $pdf) {
            return;
        }
        $files = $drafts->workerFiles($pdf);
        if (! $files) {
            $pdf->discard();

            return;
        }

        try {
            $result = $merger->merge($files, function (string $path, int $pages, int $size, string $sha256) use ($pdf, $storage): array {
                $target = Storage::disk('local')->path($pdf->key());
                $directory = dirname($target);
                if (! is_dir($directory)) {
                    File::ensureDirectoryExists($directory, 0770);
                    chmod($directory, 02770);
                }
                if (! copy($path, $target) || ! chmod($target, 0640)) {
                    throw new RuntimeException('草稿合并件暂时无法保存。');
                }
                $storage->verify('local', $pdf->key(), $size, $sha256);

                return ['page_count' => $pages, 'size' => $size, 'sha256' => $sha256];
            });
        } catch (UnexpectedValueException $error) {
            $this->failed($error);

            return;
        }

        DB::transaction(function () use ($drafts, $pdf, $result): void {
            $current = $drafts->workerFiles($pdf, lock: true);
            $locked = ReimbursementDraftVoucherPdf::lockForUpdate()->find($pdf->id);
            if (! $locked) {
                Storage::disk('local')->delete($pdf->key());
            } elseif ($locked->status === 'pending') {
                if (! $current) {
                    $locked->discard();

                    return;
                }
                $locked->forceFill($result + ['status' => 'ready'])->save();
            }
        });
    }

    public function failed(?Throwable $exception): void
    {
        $pdf = ReimbursementDraftVoucherPdf::find($this->pdfId);
        if ($pdf && ReimbursementDraftVoucherPdf::whereKey($this->pdfId)->where('status', 'pending')->update(['status' => 'failed'])) {
            Storage::disk('local')->delete($pdf->key());
        }
    }
}
