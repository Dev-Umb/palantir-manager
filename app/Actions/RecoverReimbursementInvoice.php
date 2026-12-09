<?php

namespace App\Actions;

use App\Models\ReimbursementBatch;
use App\Models\ReimbursementBatchFile;
use App\Models\ReimbursementDraft;
use App\Models\ReimbursementUpload;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class RecoverReimbursementInvoice
{
    public function __construct(private ReimbursementBatchService $batches) {}

    public function apply(ReimbursementBatch $batch, string $fileId, string $expectedHash, array $result): string
    {
        return DB::transaction(function () use ($batch, $fileId, $expectedHash, $result): string {
            User::whereKey($batch->user_id)->lockForUpdate()->firstOrFail();
            $file = ReimbursementBatchFile::where('batch_id', $batch->id)->lockForUpdate()->findOrFail($fileId);
            if ($file->status !== 'failed' || $file->reviewed || ! hash_equals($expectedHash, (string) $file->sha256)) {
                return 'protected';
            }
            $draft = ReimbursementDraft::where('user_id', $batch->user_id)->where('batch_id', $batch->id)
                ->whereNull('version_id')->lockForUpdate()->find($file->draft_id);
            $upload = ReimbursementUpload::where('user_id', $batch->user_id)->whereNull('reimbursement_id')
                ->where('draft_id', $file->draft_id)->lockForUpdate()->find($file->upload_id);
            if (! $draft || ! $upload || $upload->evidence_status === 'reviewed') {
                return 'protected';
            }
            $payload = $draft->payload;
            $rows = collect($payload['items'])->filter(fn ($row) => in_array($upload->id, $row['attachments'] ?? [], true));
            if ($rows->count() !== 1 || $rows->first()['attachments'] !== [$upload->id] || count($result['items']) !== 1
                || ! in_array($result['status'], ['completed', 'attention'], true)) {
                return 'protected';
            }
            $row = $rows->first();
            $source = $result['items'][0];
            $untouched = array_diff(array_keys($row), ['attachments', 'amount', 'description', 'invoice_date']) === []
                && collect(Arr::except($row, 'attachments'))->every(fn ($value) => $value === '' || $value === null);
            if ($untouched) {
                $payload['items'][$rows->keys()->first()] = [
                    ...$row,
                    ...array_filter(Arr::only($source, ['category', 'voucher_label', 'payment_date', 'kind'])),
                    'description' => mb_substr($source['description']."\n来源：".$file->name.'，第 '.$source['page'].' 页 '.($source['region'] ?? ''), 0, 500),
                    'amount' => $source['amount'] ?? '',
                    'invoice_date' => $source['invoice_date'] ?? null,
                    'evidence_source' => ['upload_id' => $upload->id, 'candidate_id' => $source['id']],
                ];
                $draft->update(['payload' => $payload, 'revision' => $draft->revision + 1]);
            } elseif (isset($row['amount']) && $row['amount'] !== '' && $source['amount'] !== null
                && number_format((float) $row['amount'], 2, '.', '') !== $source['amount']) {
                $result['issues'][] = ['page' => $source['page'], 'message' => '识别金额与草稿中已填写的金额不同，已保留草稿金额。'];
                $result['status'] = 'attention';
            }
            $this->batches->recordRecognition($file, $upload, $result);
            $this->batches->syncStatus($batch);

            return $untouched ? 'filled' : 'kept_edit';
        }, attempts: 3);
    }
}
