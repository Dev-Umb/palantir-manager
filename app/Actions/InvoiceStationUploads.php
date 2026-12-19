<?php

namespace App\Actions;

use App\Jobs\RecognizeStationInvoice;
use App\Jobs\RecognizeStationInvoiceGroup;
use App\Models\InvoiceStationItem;
use App\Models\ReimbursementUpload;
use App\Models\StoredAttachment;
use App\Models\User;
use App\Support\InvoiceStationDetails;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToDeleteFile;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class InvoiceStationUploads
{
    public function __construct(private InvoiceStationDetails $details) {}

    public function reserveMany(User $owner, array $files): array
    {
        $reserved = DB::transaction(function () use ($owner, $files): array {
            User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
            $reserved = [];
            foreach ($files as $file) {
                $mime = match (strtolower(pathinfo($file['name'], PATHINFO_EXTENSION))) {
                    'pdf' => 'application/pdf', 'jpg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', default => null,
                };
                abort_unless($mime === $file['mime'], 422, '文件名与类型不符。');
                $item = InvoiceStationItem::withTrashed()->firstOrCreate(['id' => $file['id']], [
                    'user_id' => $owner->id, 'disk' => config('services.business_files.disk', 'contract_tos'),
                    'object_key' => 'invoice-station/'.$owner->id.'/'.$file['id'],
                    'original_name' => $file['name'], 'size' => (int) $file['size'], 'mime' => $mime,
                ]);
                abort_unless(! $item->trashed() && $item->user_id === $owner->id && $item->original_name === $file['name']
                    && $item->size === (int) $file['size'] && $item->mime === $mime, 409, '上传标识已使用。');
                $reserved[] = $item;
            }

            return $reserved;
        });

        return array_map($this->signedUpload(...), $reserved);
    }

    private function signedUpload(InvoiceStationItem $item): array
    {
        if ($item->recognition_status !== 'uploading') {
            return ['file_id' => $item->id, 'confirmed' => true];
        }
        $signed = Storage::disk($item->disk)->temporaryUploadUrl($item->object_key.'.upload', now()->addMinutes(10), [
            'ContentType' => $item->mime, 'ContentLength' => $item->size,
        ]);
        $headers = [];
        foreach ($signed['headers'] as $key => $value) {
            if (! in_array(strtolower($key), ['host', 'content-length', 'cookie', 'x-csrf-token'], true)) {
                $headers[$key] = is_array($value) ? implode(',', $value) : $value;
            }
        }

        return ['file_id' => $item->id, 'confirmed' => false, 'url' => $signed['url'], 'headers' => $headers];
    }

    public function confirm(User $owner, array $ids): array
    {
        $items = InvoiceStationItem::where('user_id', $owner->id)->whereKey($ids)->get()->keyBy('id');
        abort_unless($items->count() === count($ids), 404);
        $results = [];
        $pdfs = [];
        try {
            foreach ($ids as $id) {
                $item = $items[$id];
                try {
                    $confirmed = $this->confirmOne($item);
                    if ($confirmed && $item->mime === 'application/pdf') {
                        $pdfs[] = $item->id;
                    }
                    $results[] = ['file_id' => $item->id, 'confirmed' => true, 'item' => $this->details->present($item->fresh())];
                } catch (HttpExceptionInterface $exception) {
                    $results[] = ['file_id' => $item->id, 'confirmed' => false, 'message' => $exception->getMessage()];
                }
            }
        } finally {
            foreach (array_chunk($pdfs, config('reimbursements.text_batch_size')) as $group) {
                RecognizeStationInvoiceGroup::dispatch($group)->afterCommit();
            }
        }

        return $results;
    }

    private function confirmOne(InvoiceStationItem $item): bool
    {
        $lock = Cache::lock('station-invoice-confirm:'.$item->id, 3600);
        abort_unless($lock->get(), 409, '此文件正在校验，请稍后重试。');
        try {
            $item->refresh();
            abort_if($item->trashed(), 409, '此文件已删除。');
            if ($item->recognition_status !== 'uploading') {
                return false;
            }
            $disk = Storage::disk($item->disk);
            $staging = $item->object_key.'.upload';
            abort_unless($disk->exists($staging) && $disk->size($staging) === $item->size, 422, '上传未完成或文件大小不符。');
            $disk->getDriver()->copy($staging, $item->object_key, ['visibility' => 'private']);
            try {
                $this->cleanupTemporaryObjects($item, [$staging]);
            } catch (Throwable $exception) {
                report($exception);
            }
            $hash = $this->verify($item);

            return DB::transaction(function () use ($item, $hash): bool {
                User::whereKey($item->user_id)->lockForUpdate()->firstOrFail();
                $item = InvoiceStationItem::lockForUpdate()->findOrFail($item->id);
                abort_unless($item->recognition_status === 'uploading', 409);
                $stored = StoredAttachment::create([
                    ...$item->only(['disk', 'object_key', 'original_name', 'size']), 'logical_path' => $item->object_key,
                    'mime_type' => $item->mime, 'sha256' => $hash, 'status' => StoredAttachment::STATUS_ATTACHED,
                ]);
                $upload = new ReimbursementUpload(['user_id' => $item->user_id, 'stored_attachment_id' => $stored->id]);
                $upload->forceFill(['evidence_status' => 'queued'])->save();
                $item->forceFill(['stored_attachment_id' => $stored->id, 'upload_id' => $upload->id, 'sha256' => $hash,
                    'recognition_status' => 'queued', 'reimbursement_status' => 'available']);
                $item->issues = $this->details->warnings($item, []);
                $item->save();
                if ($item->mime !== 'application/pdf') {
                    RecognizeStationInvoice::dispatch($item->id, $item->revision)->afterCommit();
                }

                return true;
            });
        } finally {
            $lock->release();
        }
    }

    private function verify(InvoiceStationItem $item): string
    {
        $stream = Storage::disk($item->disk)->readStream($item->object_key);
        abort_unless(is_resource($stream), 422, '无法读取原件。');
        try {
            $header = fread($stream, 8192);
            abort_unless(is_string($header) && (new \finfo(FILEINFO_MIME_TYPE))->buffer($header) === $item->mime, 422, '文件格式不符。');
            $digest = hash_init('sha256');
            hash_update($digest, $header);
            $remaining = hash_update_stream($digest, $stream, $item->size - strlen($header) + 1);
            abort_unless(strlen($header) + $remaining === $item->size, 422, '文件大小不符。');

            return hash_final($digest);
        } finally {
            fclose($stream);
        }
    }

    /** @param list<string> $paths */
    private function cleanupTemporaryObjects(InvoiceStationItem $item, array $paths): bool
    {
        try {
            return Storage::disk($item->disk)->delete($paths);
        } catch (UnableToDeleteFile $exception) {
            $cause = $exception->getPrevious();
            if (! $cause || ! is_callable([$cause, 'getAwsErrorCode']) || $cause->getAwsErrorCode() !== 'AccessDenied') {
                throw $exception;
            }
            if (Cache::add('invoice-station:delete-denied:'.$item->disk, true, now()->addHour())) {
                Log::warning('Invoice station temporary objects retained because storage denied deletion.', ['disk' => $item->disk]);
            }

            return true;
        }
    }

    public function discardExpired(InvoiceStationItem $item): void
    {
        Cache::lock('station-invoice-confirm:'.$item->id, 3600)->get(function () use ($item): void {
            $item = InvoiceStationItem::where('recognition_status', 'uploading')->where('updated_at', '<', now()->subDay())->find($item->id);
            if (! $item || $item->stored_attachment_id) {
                return;
            }
            try {
                if ($this->cleanupTemporaryObjects($item, [$item->object_key.'.upload', $item->object_key])) {
                    $item->delete();
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
