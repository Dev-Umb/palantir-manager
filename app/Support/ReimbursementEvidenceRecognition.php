<?php

namespace App\Support;

use App\Ai\Agents\ReimbursementEvidenceAgent;
use App\Models\StoredAttachment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Ai\Files\Image;
use UnexpectedValueException;

class ReimbursementEvidenceRecognition
{
    public function __construct(private InvoiceMemoryWorkspace $workspace) {}

    public function normalize(array $response, array $pages, bool $skipNonEvidence = false, bool $independentPages = false): array
    {
        $data = Validator::make($response, [
            'skipped_pages' => ['sometimes', 'array', 'max:50'],
            'skipped_pages.*' => ['required', 'integer', 'distinct', Rule::in($pages)],
            'items' => ['present', 'array', 'max:100'],
            'items.*.page' => ['required', 'integer', Rule::in($pages)],
            'items.*.region' => ['required', 'string', 'max:100'],
            'items.*.type' => ['sometimes', Rule::in(config('reimbursements.types'))],
            'items.*.lodging_nights' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'items.*.kind' => ['required', Rule::in(['invoice', 'receipt', 'payment'])],
            'items.*.status' => ['required', Rule::in(['issued', 'paid', 'unpaid', 'failed', 'refunded', 'unknown'])],
            'items.*.currency' => ['required', 'string', 'max:10'],
            'items.*.amount' => ['present', 'nullable', 'string', 'regex:/^(?:0|[1-9][0-9]{0,6})(?:\.[0-9]{1,2})?$/'],
            'items.*.date' => ['present', 'nullable', 'date_format:Y-m-d'],
            'items.*.number' => ['present', 'nullable', 'string', 'max:100'],
            'items.*.description' => ['required', 'string', 'max:200'],
            'items.*.uncertain' => ['required', 'boolean'],
            'items.*.warnings' => ['present', 'array', 'max:10'],
            'items.*.warnings.*' => ['string', 'max:200'],
            'page_issues' => ['present', 'array', 'max:100'],
            'page_issues.*.page' => ['required', 'integer', Rule::in($pages)],
            'page_issues.*.message' => ['required', 'string', 'max:300'],
        ])->validate();
        $items = [];
        $issues = $data['page_issues'];
        $counts = [];
        $numbers = [];
        foreach ($data['items'] as $item) {
            $page = $item['page'];
            $counts[$page] = ($counts[$page] ?? 0) + 1;
            $amount = $item['amount'];
            $warnings = $item['warnings'];
            $parts = explode('.', $amount ?? '0');
            $cents = (int) $parts[0] * 100 + (int) str_pad($parts[1] ?? '', 2, '0');
            if ($item['uncertain'] || $item['currency'] !== 'CNY' || $cents <= 0 || ! in_array($item['status'], match ($item['kind']) {
                'invoice' => ['issued'], 'receipt' => ['issued', 'paid'], default => ['paid']
            }, true)) {
                $amount = null;
                $warnings[] = '金额不确定、非人民币或不是有效支出，请手工核对。';
            } else {
                $amount = sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
            }
            $originalAmount = $amount;
            $numberKey = ($independentPages ? $page.':' : '').$item['number'];
            if ($item['number'] && isset($numbers[$numberKey])) {
                $amount = null;
                $warnings[] = '识别到重复凭证号，请核对是否为同一票据的重复联或截图。';
            }
            if ($item['number']) {
                $numbers[$numberKey] = true;
            }
            $nights = ($item['type'] ?? null) === '住宿费' && isset($item['lodging_nights']) ? (int) $item['lodging_nights'] : null;
            $lodgingNote = '';
            if (($item['type'] ?? null) === '住宿费' && $amount !== null) {
                if ($nights === null) {
                    $amount = null;
                    $warnings[] = '住宿晚数不明确，未自动填入金额，请核对晚数后手工填写。';
                    $lodgingNote = "\n原票金额：{$originalAmount} 元；住宿晚数待核对。";
                } else {
                    $amount = sprintf('%d.00', $nights * 100);
                    $lodgingNote = "\n原票金额：{$originalAmount} 元；住宿 {$nights} 晚，按每天固定 100 元自动填入 {$amount} 元，可手动修改。";
                }
            }
            $items[] = [
                'id' => $page.'-'.$counts[$page], 'page' => $page, 'region' => $item['region'],
                'original_amount' => $originalAmount, 'lodging_nights' => $nights,
                'type' => $item['type'] ?? '其他', 'kind' => $item['kind'], 'amount' => $amount, 'number' => $item['number'],
                'invoice_date' => $item['kind'] === 'invoice' ? $item['date'] : null,
                'payment_date' => $item['kind'] !== 'invoice' ? $item['date'] : null,
                'description' => $item['description'].$lodgingNote.($item['number'] ? "\n凭证号码：".$item['number'] : '').($item['kind'] !== 'invoice' && $item['date'] ? "\n支付日期：".$item['date'] : ''),
                'warnings' => $warnings,
            ];
            if ($warnings) {
                $issues[] = ['page' => $page, 'message' => $item['region'].'：'.implode('；', $warnings)];
            }
        }
        foreach ($pages as $page) {
            if (! isset($counts[$page]) && ! ($skipNonEvidence && in_array($page, $data['skipped_pages'] ?? [], true)) && ! collect($issues)->contains('page', $page)) {
                $issues[] = ['page' => $page, 'message' => '此页未识别到凭证，请核对原件。'];
            }
        }

        return ['items' => $items, 'issues' => $issues];
    }

    public function recognize(StoredAttachment $attachment, array $previous = [], bool $skipNonEvidence = false): array
    {
        [$pages, $done, $selected, $images, $imagePages, $issues] = $this->workspace->run(function (string $directory) use ($attachment, $previous, $skipNonEvidence): array {
            $path = $directory.'/source';
            $this->copyVerified($attachment, $path, $skipNonEvidence ? 100 * 1024 * 1024 : 20 * 1024 * 1024);
            $pages = 1;
            if ($attachment->mime_type === 'application/pdf') {
                $info = $this->run(['pdfinfo', $path]);
                if (! preg_match('/^Pages:\s+(\d+)/m', $info, $match) || (int) $match[1] < 1 || (int) $match[1] > 50) {
                    throw new UnexpectedValueException('每份 PDF 支持 1–50 页。');
                }
                $pages = (int) $match[1];
            } elseif (! in_array($attachment->mime_type, ['image/jpeg', 'image/png'], true)) {
                throw new UnexpectedValueException('仅支持 PDF、JPG、PNG。');
            }
            $done = $previous['done_pages'] ?? [];
            $selected = array_slice(array_values(array_diff(range(1, $pages), $done)), 0, 5);
            $images = [];
            $imagePages = [];
            $issues = $previous['issues'] ?? [];
            foreach ($selected as $page) {
                try {
                    $image = $path;
                    if ($attachment->mime_type === 'application/pdf') {
                        $prefix = $directory.'/page-'.$page;
                        $this->run(['pdftoppm', '-f', (string) $page, '-l', (string) $page, '-singlefile', '-scale-to', '1500', '-jpeg', '-jpegopt', 'quality=75', $path, $prefix]);
                        $image = $prefix.'.jpg';
                    }
                    $mime = $attachment->mime_type === 'application/pdf' ? 'image/jpeg' : $attachment->mime_type;
                    if ($attachment->mime_type !== 'application/pdf' && filesize($image) > 12 * 1024 * 1024) {
                        $preview = $directory.'/preview.jpg';
                        $this->run(['python3', '-c', 'from PIL import Image, ImageOps; import sys; im=Image.open(sys.argv[1]); im.thumbnail((2200,2200)); ImageOps.exif_transpose(im).convert("RGB").save(sys.argv[2],quality=85)', $image, $preview]);
                        $image = $preview;
                        $mime = 'image/jpeg';
                    }
                    $images[] = Image::fromBase64(base64_encode(file_get_contents($image)), $mime);
                    $imagePages[] = $page;
                } catch (UnexpectedValueException $error) {
                    $issues[] = ['page' => $page, 'message' => $error->getMessage()];
                }
            }

            return [$pages, $done, $selected, $images, $imagePages, $issues];
        });
        $items = $previous['items'] ?? [];
        if ($images) {
            $response = ReimbursementEvidenceAgent::make(skipNonEvidence: $skipNonEvidence)->prompt('按附件顺序对应原文件页码：'.implode('、', $imagePages).'。输出这些原始页码，逐页提取所有独立凭证。', attachments: $images, provider: 'aimon', model: config('reimbursements.batch_vision_model'), timeout: 100);
            $result = $this->normalize(json_decode($response->text, true, flags: JSON_THROW_ON_ERROR), $imagePages, $skipNonEvidence);
            foreach ($result['items'] as $item) {
                $index = collect($items)->search(fn ($old) => $old['id'] === $item['id']);
                if ($index === false) {
                    $items[] = $item;
                } elseif ($items[$index]['amount'] === null) {
                    $items[$index] = $item;
                }
            }
            $issues = [...$issues, ...$result['issues']];
        }
        $done = array_values(array_unique([...$done, ...$selected]));
        $complete = count($done) === $pages;

        return ['tier' => 'vision', 'status' => ! $complete ? 'processing' : ($issues ? 'attention' : 'completed'), 'items' => $items, 'issues' => $issues, 'pages' => $pages, 'done_pages' => $done];

    }

    /** @param array<string, StoredAttachment> $attachments Indexed by batch file ID. */
    public function recognizeSinglePageGroup(array $attachments): array
    {
        [$files, $images] = $this->workspace->run(function (string $directory) use ($attachments): array {
            $files = [];
            $images = [];
            foreach ($attachments as $id => $attachment) {
                $path = $directory.'/'.$id;
                try {
                    $this->copyVerified($attachment, $path, 2 * 1024 * 1024);
                    if (! preg_match('/^Pages:\s+1\s*$/m', $this->run(['pdfinfo', $path]))) {
                        continue;
                    }
                    $this->run(['pdftoppm', '-singlefile', '-scale-to', '1500', '-jpeg', '-jpegopt', 'quality=75', $path, $path]);
                    $images[] = Image::fromBase64(base64_encode(file_get_contents($path.'.jpg')), 'image/jpeg');
                    $files[count($images)] = $id;
                } catch (UnexpectedValueException) {
                    continue;
                }
            }

            return [$files, $images];
        });
        if (! $images) {
            return [];
        }
        $pages = array_keys($files);
        $response = ReimbursementEvidenceAgent::make(skipNonEvidence: true)->prompt(
            '这些图片来自不同文件。按图片顺序编号 '.implode('、', $pages).'，以图片编号作为 page。每张独立提取，不跨图片合并费用。',
            attachments: $images, provider: 'aimon', model: config('reimbursements.batch_vision_model'), timeout: 100
        );
        $normalized = $this->normalize(json_decode($response->text, true, flags: JSON_THROW_ON_ERROR), $pages, true, independentPages: true);
        $results = [];
        foreach ($files as $page => $id) {
            $items = [];
            foreach (collect($normalized['items'])->where('page', $page) as $item) {
                $items[] = [...$item, 'page' => 1, 'id' => '1-'.(count($items) + 1)];
            }
            $issues = collect($normalized['issues'])->where('page', $page)->map(fn ($issue) => [...$issue, 'page' => 1])->values()->all();
            $results[$id] = ['tier' => 'vision', 'status' => $issues ? 'attention' : 'completed', 'items' => $items, 'issues' => $issues, 'pages' => 1, 'done_pages' => [1]];
        }

        return $results;
    }

    /** @param array<string, StoredAttachment> $attachments */
    public function recognizeTextGroup(array $attachments): array
    {
        $reader = app(BatchInvoiceTextRecognition::class);
        $results = [];
        $documents = [];
        foreach ($attachments as $id => $attachment) {
            try {
                $pages = $this->workspace->run(function (string $directory) use ($attachment): array {
                    $path = $directory.'/source';
                    $this->copyVerified($attachment, $path, 100 * 1024 * 1024);
                    $info = $this->run(['pdfinfo', $path]);
                    if (! preg_match('/^Pages:\s+([1-5])\s*$/m', $info, $match)) {
                        return [];
                    }
                    $text = $this->run(['pdftotext', '-layout', '-enc', 'UTF-8', $path, '-']);
                    $pages = explode("\f", rtrim($text, "\f\r\n"));
                    if (count($pages) !== (int) $match[1] || mb_strlen($text) > 2500
                        || collect($pages)->contains(fn ($page) => mb_strlen(preg_replace('/\s+/u', '', $page)) < 30)) {
                        return [];
                    }
                    $images = $this->run(['pdfimages', '-list', $path]);
                    if (collect(explode("\n", $images))->contains(fn ($line) => preg_match('/^\s*\d+\s+\d+\s+image\s+(\d+)\s+(\d+)/', $line, $size) && (int) $size[1] * (int) $size[2] >= 400000)) {
                        return [];
                    }

                    return $pages;
                });
                if ($pages) {
                    $local = count($pages) === 1 ? $reader->local($pages[0], $this) : null;
                    if ($local) {
                        $results[$id] = $local;
                    } else {
                        $documents[$id] = $pages;
                    }
                }
            } catch (UnexpectedValueException) {
                continue;
            }
        }
        try {
            return $results + $reader->extract($documents, $this);
        } catch (ConnectionException|RequestException|\JsonException $error) {
            logger()->warning('Invoice text extraction fell back to vision', ['reason' => $error::class, 'files' => count($documents)]);

            return $results;
        }
    }

    private function copyVerified(StoredAttachment $attachment, string $path, int $limit): void
    {
        if ($attachment->size > $limit) {
            throw new UnexpectedValueException('附件超过当前识别大小限制。');
        }
        $source = Storage::disk($attachment->disk)->readStream($attachment->object_key);
        if (! is_resource($source)) {
            throw new UnexpectedValueException('附件无法读取。');
        }
        $output = fopen($path, 'wb');
        try {
            $size = stream_copy_to_stream($source, $output, $attachment->size + 1);
        } finally {
            fclose($source);
            fclose($output);
        }
        if ($size !== $attachment->size || ! hash_equals($attachment->sha256, hash_file('sha256', $path))) {
            throw new UnexpectedValueException('附件完整性校验失败。');
        }
    }

    private function run(array $command): string
    {
        try {
            $result = Process::timeout(10)->run($command);
        } catch (ProcessTimedOutException $error) {
            throw new UnexpectedValueException('此页读取超时，请重试或手工补录。', previous: $error);
        }
        if (! $result->successful()) {
            throw new UnexpectedValueException('页面无法读取，请重试或手工补录。');
        }

        return $result->output();
    }
}
