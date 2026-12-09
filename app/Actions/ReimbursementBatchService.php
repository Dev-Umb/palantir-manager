<?php

namespace App\Actions;

use App\Events\ReimbursementBatchFinished;
use App\Jobs\NotifyReimbursementDraftsReady;
use App\Jobs\ProcessReimbursementInvoice;
use App\Jobs\ProcessReimbursementInvoiceGroup;
use App\Models\ReimbursementBatch;
use App\Models\ReimbursementBatchFile;
use App\Models\ReimbursementDraft;
use App\Models\ReimbursementUpload;
use App\Models\StoredAttachment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ReimbursementBatchService
{
    public const int MAX_FILE_ITEMS = 100;

    public function authorize(User $user, ReimbursementBatch $batch): void
    {
        abort_unless($user->canDo('reimbursements.submit') && ! $user->isTimebookOperator() && $batch->user_id === $user->id, 403);
    }

    public function files(ReimbursementBatch $batch): Builder
    {
        return ReimbursementBatchFile::where('batch_id', $batch->id);
    }

    public function reserve(ReimbursementBatch $batch, array $data): ReimbursementBatchFile
    {
        return $this->reserveMany($batch, [$data])[0];
    }

    /** @return list<ReimbursementBatchFile> */
    public function reserveMany(ReimbursementBatch $batch, array $files): array
    {
        return DB::transaction(function () use ($batch, $files) {
            $batch = ReimbursementBatch::lockForUpdate()->findOrFail($batch->id);
            abort_unless($batch->status === 'uploading', 409, '批次已开始处理。');
            $existing = $this->files($batch)->get()->keyBy('id');
            $new = collect($files)->reject(fn ($data) => $existing->has($data['id']));
            abort_if($existing->count() + $new->count() > 300 || $existing->sum('size') + $new->sum('size') > 1073741824, 422, '每批最多 300 份、累计 1 GB。');
            abort_if($new->isNotEmpty() && ReimbursementBatchFile::whereKey($new->pluck('id'))->exists(), 409);
            $reserved = [];
            foreach ($files as $data) {
                $file = $existing->get($data['id']);
                if ($file) {
                    abort_unless($file->name === $data['name'] && $file->size === $data['size'] && $file->mime === $data['mime'], 409);
                } else {
                    $file = ReimbursementBatchFile::create([...$data, 'batch_id' => $batch->id, 'disk' => config('services.business_files.disk', 'contract_tos'), 'object_key' => 'invoice-batches/'.$batch->id.'/'.$data['id']]);
                }
                $reserved[] = $file;
            }

            return $reserved;
        });
    }

    public function confirm(ReimbursementBatchFile $file): void
    {
        $lock = Cache::lock('invoice-confirm:'.$file->id, 3600);
        abort_unless($lock->get(), 409, '此文件正在校验，请稍后重试。');
        try {
            $file->refresh();
            if ($file->status !== 'uploading') {
                return;
            }
            $batch = ReimbursementBatch::findOrFail($file->batch_id);
            abort_unless($batch->status === 'uploading', 409);
            $disk = Storage::disk($file->disk);
            $staging = $file->object_key.'.upload';
            abort_unless($disk->exists($staging) && $disk->size($staging) === $file->size, 422, '上传未完成或文件大小不符。');
            $disk->getDriver()->copy($staging, $file->object_key, ['visibility' => 'private']);
            $stream = $disk->readStream($file->object_key);
            abort_unless(is_resource($stream), 422);
            try {
                $header = fread($stream, 8192);
                abort_unless(is_string($header) && (new \finfo(FILEINFO_MIME_TYPE))->buffer($header) === $file->mime, 422, '文件格式不符。');
                $digest = hash_init('sha256');
                hash_update($digest, $header);
                $remaining = hash_update_stream($digest, $stream, $file->size - strlen($header) + 1);
                abort_unless(strlen($header) + $remaining === $file->size, 422, '文件大小不符。');
                $hash = hash_final($digest);
            } finally {
                fclose($stream);
            }
            DB::transaction(function () use ($file, $hash): void {
                $batch = ReimbursementBatch::lockForUpdate()->findOrFail($file->batch_id);
                $file = ReimbursementBatchFile::lockForUpdate()->findOrFail($file->id);
                if ($file->status !== 'uploading') {
                    return;
                }
                abort_unless($batch->status === 'uploading', 409);
                $stored = StoredAttachment::create(['logical_path' => $file->object_key, 'disk' => $file->disk, 'object_key' => $file->object_key, 'original_name' => $file->name, 'mime_type' => $file->mime, 'size' => $file->size, 'sha256' => $hash, 'status' => StoredAttachment::STATUS_ATTACHED]);
                $upload = ReimbursementUpload::create(['user_id' => $batch->user_id, 'stored_attachment_id' => $stored->id]);
                $file->update(['status' => 'uploaded', 'sha256' => $hash, 'upload_id' => $upload->id, 'issues' => []]);
            });
        } finally {
            $lock->release();
        }
    }

    public function start(ReimbursementBatch $batch, array $ids, bool $subscribed = false): void
    {
        DB::transaction(function () use ($batch, $ids, $subscribed): void {
            $batch = ReimbursementBatch::lockForUpdate()->findOrFail($batch->id);
            if ($batch->status !== 'uploading') {
                return;
            }
            $files = $this->files($batch)->where('status', 'uploaded')->get();
            abort_if($this->files($batch)->where('status', 'uploading')->exists() || $files->isEmpty()
                || $files->count() !== count($ids) || $files->pluck('id')->diff($ids)->isNotEmpty(), 422, '请等本批全部文件上传成功后再开始识别。');
            $binding = $subscribed ? DB::table('wechat_account_bindings')->where('user_id', $batch->user_id)
                ->where('appid', config('wechat.appid'))->whereNotNull('openid_encrypted')->value('version') : null;
            $batch->forceFill(['status' => 'processing', 'draft_notice_status' => $binding ? 'waiting' : null, 'draft_notice_binding' => $binding])->save();
            $this->files($batch)->whereIn('id', $files->pluck('id'))->update(['status' => 'queued']);
            [$pdfs, $individual] = $files->partition(fn ($file) => $file->mime === 'application/pdf');
            $jobs = [];
            foreach ($pdfs->chunk(config('reimbursements.text_batch_size')) as $group) {
                $jobs[] = new ProcessReimbursementInvoiceGroup($batch->id, $group->pluck('id')->all(), textFirst: true);
            }
            foreach ($individual as $file) {
                $jobs[] = new ProcessReimbursementInvoice($file->id);
            }
            $queueDatabase = config('queue.connections.invoice_batches.connection') ?? DB::getDefaultConnection();
            foreach ($jobs as $job) {
                $job->afterCommit = $queueDatabase !== DB::getDefaultConnection();
                dispatch($job);
            }
        });
    }

    public function recordRecognition(ReimbursementBatchFile $file, ReimbursementUpload $upload, array $result): void
    {
        if (count($result['items']) > self::MAX_FILE_ITEMS) {
            throw new \UnexpectedValueException('单个文件最多识别 100 项费用。');
        }
        $types = collect($result['items'])->pluck('type')->filter()->unique();
        $issues = array_map(fn ($issue) => '第 '.$issue['page'].' 页：'.$issue['message'], $result['issues']);
        $upload->forceFill(['evidence_status' => $result['status'], 'evidence_result' => $result])->save();
        $file->update([
            'status' => 'recognized', 'reviewed' => ! $issues, 'issues' => array_values(array_unique($issues)), 'error' => null,
            'result' => ['type' => $types->count() === 1 ? $types->first() : '其他', 'sources' => $result['items'], 'recognition' => $result],
        ]);
    }

    public function finish(ReimbursementBatch $batch): void
    {
        if ($this->files($batch)->whereIn('status', ['queued', 'processing'])->exists()) {
            return;
        }
        DB::transaction(function () use ($batch): void {
            User::whereKey($batch->user_id)->lockForUpdate()->firstOrFail();
            $batch = ReimbursementBatch::lockForUpdate()->findOrFail($batch->id);
            if ($batch->status === 'uploading' || $this->files($batch)->whereIn('status', ['queued', 'processing'])->exists()) {
                return;
            }
            $pending = $this->files($batch)->availableForDraft()->whereIn('status', ['recognized', 'failed'])
                ->orderBy('created_at')->orderBy('id')->get();
            foreach ($pending as $file) {
                if ($file->status === 'failed' || (($file->result['sources'] ?? null) === [] && ! $file->issues)) {
                    $reason = $file->error ?: '未识别出可填写的费用。';
                    $message = $reason.' 原件已保留，请对照原件手工补录。';
                    $file->update(['reviewed' => false, 'issues' => [$message], 'result' => [...($file->result ?? []), 'type' => '其他', 'sources' => []]]);
                    ReimbursementUpload::whereKey($file->upload_id)->update(['evidence_status' => 'attention', 'evidence_result' => ['items' => [], 'issues' => [['page' => 1, 'message' => $message]]]]);
                }
            }
            if ($pending->isNotEmpty()) {
                $draft = ReimbursementDraft::where('batch_id', $batch->id)->whereNull('version_id')
                    ->whereJsonLength('payload->items', '>', 0)->oldest()->orderBy('id')->lockForUpdate()->first();
                $types = $pending->map(fn ($file) => $file->result['type'] ?? '其他')->unique();
                $type = $types->count() === 1 ? $types->first() : '其他';
                $draft ??= new ReimbursementDraft(['id' => (string) Str::uuid(), 'batch_id' => $batch->id, 'user_id' => $batch->user_id]);
                $payload = $draft->payload ?? ['title' => $type.'批量报销 '.$batch->created_at->format('m-d'), 'type' => $type, 'note' => '', 'cc' => [], 'items' => []];
                $categoryOrder = array_flip(config('reimbursements.categories'));
                $newItems = $pending->flatMap(function ($file) {
                    if (! array_key_exists('sources', $file->result)) {
                        return [['description' => $file->result['description'] ?? '', 'amount' => $file->result['amount'] ?? '', 'invoice_date' => $file->result['invoice_date'] ?? null, 'attachments' => [$file->upload_id]]];
                    }
                    if (! $file->result['sources']) {
                        return [['description' => '', 'amount' => '', 'invoice_date' => null, 'attachments' => [$file->upload_id]]];
                    }

                    return array_map(fn ($source) => ['description' => mb_substr($source['description']."\n来源：".$file->name.'，第 '.$source['page'].' 页 '.($source['region'] ?? ''), 0, 500), ...array_filter(Arr::only($source, ['category', 'voucher_label', 'payment_date', 'kind'])), 'amount' => $source['amount'] ?? '', 'invoice_date' => $source['invoice_date'] ?? null, 'attachments' => [$file->upload_id], 'evidence_source' => ['upload_id' => $file->upload_id, 'candidate_id' => $source['id']]], $file->result['sources']);
                })->sortBy(fn ($item) => $categoryOrder[$item['category'] ?? '其他费用'] ?? $categoryOrder['其他费用']);
                $payload['items'] = [...$payload['items'], ...$newItems->values()->all()];
                $draft->fill(['payload' => $payload, 'revision' => $draft->revision + 1])->save();
                $this->files($batch)->whereIn('id', $pending->pluck('id'))->update(['draft_id' => $draft->id]);
                ReimbursementUpload::whereKey($pending->pluck('upload_id'))->update(['draft_id' => $draft->id]);
            }
            $batch->update(['status' => $this->finishedStatus($batch)]);
            if (! $batch->finished_at && $pending->isNotEmpty()) {
                $batch->forceFill(['finished_at' => now()])->save();
                ReimbursementBatchFinished::dispatch($batch->id);
            }
            if ($batch->draft_notice_status === 'waiting' && $pending->isNotEmpty()) {
                $batch->forceFill(['draft_notice_status' => 'pending'])->save();
                NotifyReimbursementDraftsReady::dispatch($batch->id)->afterCommit();
            }
        });
    }

    private function activeDraftIds(ReimbursementBatch $batch): Collection
    {
        return ReimbursementDraft::where('batch_id', $batch->id)->whereNull('version_id')
            ->whereJsonLength('payload->items', '>', 0)->pluck('id');
    }

    private function outstandingFiles(ReimbursementBatch $batch, Collection $activeDraftIds): Builder
    {
        return $this->files($batch)->where(function (Builder $files) use ($activeDraftIds): void {
            $files->where(fn (Builder $unassigned) => $unassigned->where('status', 'failed')->whereNull('draft_id'))
                ->orWhere(fn (Builder $assigned) => $assigned->whereIn('draft_id', $activeDraftIds)
                    ->whereIn('status', ['failed', 'recognized'])->awaitingReview());
        });
    }

    private function finishedStatus(ReimbursementBatch $batch): string
    {
        return $this->outstandingFiles($batch, $this->activeDraftIds($batch))->exists() ? 'attention' : 'completed';
    }

    public function syncStatus(ReimbursementBatch $batch): void
    {
        DB::transaction(function () use ($batch): void {
            $locked = ReimbursementBatch::lockForUpdate()->findOrFail($batch->id);
            if ($locked->status === 'attention' && $this->finishedStatus($locked) === 'completed') {
                $locked->update(['status' => 'completed']);
            }
        });
    }

    public function present(ReimbursementBatch $batch, bool $details = true): array
    {
        $activeDraftIds = $this->activeDraftIds($batch);
        $files = $this->files($batch)->orderBy('created_at')->get(['id', 'name', 'size', 'mime', 'status', 'draft_id', 'reviewed', 'upload_id']);
        $outstanding = $files->only($this->outstandingFiles($batch, $activeDraftIds)->pluck('id')->all());
        $status = ! in_array($batch->status, ['uploading', 'processing'], true) && $outstanding->isEmpty()
            ? 'completed' : $batch->status;

        return [
            'id' => $batch->id, 'status' => $status, 'created_at' => $batch->created_at->toISOString(),
            'total' => $files->where('status', '!=', 'excluded')->count(),
            'uploaded' => $files->where('status', 'uploaded')->count(),
            'processed' => $files->whereIn('status', ['recognized', 'failed'])->count(),
            'draft_count' => $activeDraftIds->count(),
            'draft_notice_requested' => $batch->draft_notice_status !== null,
            'failed_names' => $outstanding->whereNull('draft_id')->pluck('name')->values()->all(),
            'manual_names' => $outstanding->where('status', 'failed')->whereNotNull('draft_id')->pluck('name')->values()->all(),
            'files' => $details ? $files->map(fn ($file) => $file->only(['id', 'name', 'size', 'mime', 'status']))->all() : [],
        ];
    }
}
