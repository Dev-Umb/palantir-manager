<?php

namespace App\Jobs;

use App\Actions\ReimbursementBatchService;
use App\Models\ReimbursementBatch;
use App\Models\ReimbursementBatchFile;
use App\Models\ReimbursementUpload;
use App\Models\StoredAttachment;
use App\Support\ReimbursementEvidenceRecognition;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProcessReimbursementInvoiceGroup implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 200;

    public bool $textFirst = false;

    /** @param list<string> $fileIds */
    public function __construct(public string $batchId, public array $fileIds, bool $textFirst = false)
    {
        $this->textFirst = $textFirst;
        $this->onConnection('invoice_batches')->onQueue('invoice-batches');
    }

    public function handle(ReimbursementEvidenceRecognition $recognizer, ReimbursementBatchService $service): void
    {
        $files = ReimbursementBatchFile::where('batch_id', $this->batchId)->whereKey($this->fileIds)->where('status', 'queued')->get();
        $uploads = ReimbursementUpload::whereKey($files->pluck('upload_id'))->get()->keyBy('id');
        $stored = StoredAttachment::whereKey($uploads->pluck('stored_attachment_id'))->get()->keyBy('id');
        $attachments = [];
        foreach ($files as $file) {
            $attachments[$file->id] = $stored->get($uploads->get($file->upload_id)?->stored_attachment_id);
        }
        $attachments = array_filter($attachments);
        $results = $this->textFirst ? $recognizer->recognizeTextGroup($attachments) : $recognizer->recognizeSinglePageGroup($attachments);
        $visualGroup = [];
        foreach ($files as $file) {
            if (! isset($results[$file->id]) || count($results[$file->id]['items']) > 50) {
                if ($this->textFirst && $file->size <= 2 * 1024 * 1024) {
                    $visualGroup[] = $file->id;
                } else {
                    ProcessReimbursementInvoice::dispatch($file->id);
                }

                continue;
            }
            DB::transaction(function () use ($file, $service, $uploads, $results): void {
                $locked = ReimbursementBatchFile::lockForUpdate()->findOrFail($file->id);
                if ($locked->status === 'queued') {
                    $service->recordRecognition($locked, $uploads[$file->upload_id], $results[$file->id]);
                }
            });
        }
        foreach (array_chunk($visualGroup, 5) as $ids) {
            self::dispatch($this->batchId, $ids);
        }
        $service->finish(ReimbursementBatch::findOrFail($this->batchId));
    }

    public function failed(?Throwable $exception): void
    {
        $remaining = ReimbursementBatchFile::where('batch_id', $this->batchId)->whereKey($this->fileIds)->where('status', 'queued')->pluck('id');
        foreach ($remaining as $id) {
            ProcessReimbursementInvoice::dispatch($id);
        }
    }
}
