<?php

namespace App\Jobs;

use App\Actions\InvoiceStationService;
use App\Actions\ReimbursementBatchService;
use App\Exceptions\InvoiceRecognitionBusy;
use App\Models\InvoiceStationItem;
use App\Models\StoredAttachment;
use App\Support\ReimbursementEvidenceRecognition;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RecognizeStationInvoiceGroup implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 200;

    /** @param list<string> $itemIds */
    public function __construct(public array $itemIds, public int $revision = 0, public int $deferrals = 0, public bool $visual = false)
    {
        $this->onConnection('invoice_batches')->onQueue('invoice-batches');
    }

    public function handle(ReimbursementEvidenceRecognition $recognizer, InvoiceStationService $station): void
    {
        $items = InvoiceStationItem::whereKey($this->itemIds)->where('revision', $this->revision)->where('recognition_status', 'queued')->get();
        if ($items->isEmpty()) {
            return;
        }
        $stored = StoredAttachment::whereKey($items->pluck('stored_attachment_id'))->get()->keyBy('id');
        $attachments = $items->mapWithKeys(fn (InvoiceStationItem $item): array => [$item->id => $stored->get($item->stored_attachment_id)])->filter()->all();
        $busy = null;
        try {
            $results = $this->visual ? $recognizer->recognizeSinglePageGroup($attachments) : $recognizer->recognizeTextGroup($attachments);
        } catch (Throwable $error) {
            $busy = InvoiceRecognitionBusy::fromFailure($error);
            $results = $busy?->completed ?? [];
        }
        $waiting = [];
        $visual = [];
        foreach ($items as $item) {
            $result = $results[$item->id] ?? null;
            if ($result && count($result['items']) <= ReimbursementBatchService::MAX_FILE_ITEMS) {
                $station->recordRecognition($item, $result);
            } elseif ($busy) {
                $waiting[] = $item->id;
            } elseif (! $this->visual && $item->size <= 2 * 1024 * 1024) {
                $visual[] = $item->id;
            } else {
                RecognizeStationInvoice::dispatch($item->id, $this->revision);
            }
        }
        if ($waiting) {
            self::dispatch($waiting, $this->revision, min(4, $this->deferrals + 1), $this->visual)
                ->delay(now()->addSeconds($busy->delaySeconds($this->deferrals)));
        }
        foreach (array_chunk($visual, 5) as $group) {
            self::dispatch($group, $this->revision, visual: true);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $remaining = InvoiceStationItem::whereKey($this->itemIds)->where('revision', $this->revision)->where('recognition_status', 'queued')->pluck('id');
        foreach ($remaining as $id) {
            RecognizeStationInvoice::dispatch($id, $this->revision);
        }
    }
}
