<?php

namespace App\Jobs;

use App\Actions\InvoiceStationService;
use App\Exceptions\InvoiceRecognitionBusy;
use App\Models\InvoiceStationItem;
use App\Models\StoredAttachment;
use App\Support\ReimbursementEvidenceRecognition;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;
use UnexpectedValueException;

class RecognizeStationInvoice implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 180;

    public array $backoff = [30, 120];

    public function __construct(public string $itemId, public int $revision = 0, public int $deferrals = 0)
    {
        $this->onConnection('invoice_batches')->onQueue('invoice-batches');
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('station-invoice-'.$this->itemId))->releaseAfter(30)->expireAfter(210)];
    }

    public function handle(ReimbursementEvidenceRecognition $recognizer, InvoiceStationService $station): void
    {
        $pending = InvoiceStationItem::whereKey($this->itemId)->where('revision', $this->revision)
            ->whereIn('recognition_status', ['queued', 'processing']);
        $pending->update(['recognition_status' => 'processing']);
        $item = $pending->first();
        if (! $item) {
            return;
        }
        try {
            $result = $recognizer->recognize(StoredAttachment::findOrFail($item->stored_attachment_id), $item->recognition_result ?? [], batch: true);
            $station->recordRecognition($item, $result);
        } catch (UnexpectedValueException $error) {
            $station->fail($item, $error->getMessage());
        } catch (Throwable $error) {
            $busy = InvoiceRecognitionBusy::fromFailure($error);
            if (! $busy) {
                throw $error;
            }
            self::dispatch($item->id, $item->revision, min(4, $this->deferrals + 1))
                ->delay(now()->addSeconds($busy->delaySeconds($this->deferrals)));
        }
    }

    public function failed(?Throwable $exception): void
    {
        $item = InvoiceStationItem::where('revision', $this->revision)->find($this->itemId);
        if ($item) {
            app(InvoiceStationService::class)->fail($item, '识别暂未完成，请重试或对照原件手工补录。');
        }
    }
}
