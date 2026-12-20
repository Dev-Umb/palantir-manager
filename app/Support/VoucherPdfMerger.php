<?php

namespace App\Support;

use App\Models\ReimbursementUpload;
use App\Models\ReimbursementVoucherPdf;
use App\Models\StoredAttachment;
use Closure;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use UnexpectedValueException;

class VoucherPdfMerger
{
    public function __construct(private InvoiceMemoryWorkspace $workspace, private BusinessFileStorage $storage) {}

    /** @return array{pages:int, file:array{disk:string, logical_path:string, object_key:string, original_name:string, mime_type:string, size:int, sha256:string, status:string}} */
    public function build(ReimbursementVoucherPdf $pdf): array
    {
        $version = $pdf->version;
        $items = $version->items;
        $originals = [];
        foreach ($pdf->item_indexes as $index) {
            if (! isset($items[$index]['attachments'])) {
                throw new UnexpectedValueException('费用明细与提交记录不符。');
            }
            foreach ($items[$index]['attachments'] as $file) {
                $originals[$file['id']] ??= $file;
            }
        }
        if (! $originals || count($originals) !== $pdf->original_count) {
            throw new UnexpectedValueException('原件数量与提交记录不符。');
        }

        $uploads = ReimbursementUpload::where('reimbursement_id', $version->reimbursement_id)
            ->where('user_id', $version->user_id)->whereKey(array_keys($originals))->pluck('stored_attachment_id', 'id');
        $stored = StoredAttachment::whereKey($uploads->values()->all())->get()->keyBy('id');
        $files = [];
        foreach ($originals as $id => $original) {
            $file = $stored->get($uploads->get($id));
            if (! $file || $file->mime_type !== $original['mime'] || (int) $file->size !== $original['size']) {
                throw new UnexpectedValueException('原件与提交记录不符。');
            }
            $files[] = $file;
        }

        return $this->merge($files, function (string $path, int $pages, int $size, string $sha256) use ($pdf): array {
            $key = ReimbursementVoucherPdf::storageKey($pdf->id);
            $stream = fopen($path, 'rb');
            try {
                $this->storage->writeVerified($key, $stream, $size, $sha256, 'application/pdf');
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            return ['pages' => $pages, 'file' => [
                'logical_path' => $key, 'disk' => $this->storage->diskName(), 'object_key' => $key,
                'original_name' => $pdf->filename($pdf->version), 'mime_type' => 'application/pdf',
                'size' => $size, 'sha256' => $sha256, 'status' => StoredAttachment::STATUS_ATTACHED,
            ]];
        });
    }

    /**
     * @param  list<StoredAttachment>  $files
     * @param  Closure(string,int,int,string):array  $publish
     */
    public function merge(array $files, Closure $publish): array
    {
        if (! $files) {
            throw new UnexpectedValueException('没有可合并的凭证。');
        }
        $bytes = array_sum(array_map(static fn (StoredAttachment $file): int => (int) $file->size, $files));

        return $this->workspace->run(function (string $directory) use ($files, $publish): array {
            $inputs = [];
            foreach ($files as $file) {
                $extension = match ($file->mime_type) {
                    'application/pdf' => 'pdf',
                    'image/jpeg' => 'jpg',
                    'image/png' => 'png',
                    default => throw new UnexpectedValueException('凭证类型不支持合并。'),
                };
                $name = count($inputs).'.'.$extension;
                $this->copyOriginal($file, $directory.'/'.$name);
                $inputs[] = $name;
            }

            $process = Process::path($directory)->timeout(135)->run([
                'python3', base_path('scripts/merge_reimbursement_vouchers.py'), ...$inputs,
            ]);
            if ($process->exitCode() === 65) {
                throw new UnexpectedValueException('凭证无法完整合并。');
            }
            $path = $directory.'/merged.pdf';
            $pages = trim($process->output());
            if (! $process->successful() || ! ctype_digit($pages) || (int) $pages < count($inputs) || ! is_file($path) || ! filesize($path)) {
                throw new RuntimeException('凭证合并服务暂不可用。');
            }

            $size = filesize($path);
            $sha256 = hash_file('sha256', $path);

            return $publish($path, (int) $pages, $size, $sha256);
        }, $bytes);
    }

    private function copyOriginal(StoredAttachment $file, string $path): void
    {
        $source = Storage::disk($file->disk)->readStream($file->object_key);
        if (! is_resource($source)) {
            throw new RuntimeException('原件暂时无法读取。');
        }
        $output = null;
        try {
            $output = fopen($path, 'xb');
            if (! is_resource($output)) {
                throw new RuntimeException('凭证临时目录暂不可用。');
            }
            $bytes = stream_copy_to_stream($source, $output, (int) $file->size + 1);
        } finally {
            fclose($source);
            if (is_resource($output)) {
                fclose($output);
            }
        }
        if ($bytes !== (int) $file->size || ! hash_equals($file->sha256, hash_file('sha256', $path))) {
            throw new UnexpectedValueException('原件完整性校验失败。');
        }
    }
}
