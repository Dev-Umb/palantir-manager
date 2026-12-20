<?php

namespace App\Jobs;

use App\Models\ReimbursementVoucherPdf;
use App\Models\StoredAttachment;
use App\Support\BusinessFileStorage;
use App\Support\VoucherPdfMerger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Throwable;
use UnexpectedValueException;

class BuildReimbursementVoucherPdf implements ShouldQueue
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
        return [(new WithoutOverlapping('voucher-pdf-'.$this->pdfId))->dontRelease()->expireAfter(210)];
    }

    public function handle(VoucherPdfMerger $merger): void
    {
        $pdf = ReimbursementVoucherPdf::with('version')->find($this->pdfId);
        if (! $pdf || $pdf->status !== 'pending') {
            return;
        }
        try {
            $result = $merger->build($pdf);
        } catch (UnexpectedValueException $error) {
            $this->failed($error);

            return;
        }

        DB::transaction(function () use ($result): void {
            $locked = ReimbursementVoucherPdf::lockForUpdate()->findOrFail($this->pdfId);
            if ($locked->status !== 'pending') {
                return;
            }
            $file = StoredAttachment::create($result['file']);
            $locked->forceFill([
                'stored_attachment_id' => $file->id, 'page_count' => $result['pages'], 'status' => 'ready',
            ])->save();
        });
    }

    public function failed(?Throwable $exception): void
    {
        $failed = ReimbursementVoucherPdf::whereKey($this->pdfId)->where('status', 'pending')->update(['status' => 'failed']);
        if ($failed && ! ($exception instanceof UnexpectedValueException)) {
            app(BusinessFileStorage::class)->deleteUploaded(ReimbursementVoucherPdf::storageKey($this->pdfId));
        }
    }
}
