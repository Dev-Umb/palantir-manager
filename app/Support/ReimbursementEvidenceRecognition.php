<?php

namespace App\Support;

use App\Ai\Agents\ReimbursementEvidenceAgent;
use App\Exceptions\InvoiceRecognitionBusy;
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

    public function normalize(array $response, array $pages, bool $skipNonEvidence = false, bool $independentPages = false, array $qrHeaders = []): array
    {
        foreach (is_array($response['items'] ?? null) ? $response['items'] : [] as $index => $item) {
            if (! is_array($item)) {
                continue;
            }
            $date = $item['date'] ?? null;
            if (! is_string($date) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
                || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                $response['items'][$index]['date'] = null;
            }
            if (($item['kind'] ?? null) === 'toll_summary') {
                $response['items'][$index] = $this->tollSummaryFields($response['items'][$index]);
            }
        }
        $data = Validator::make($response, [
            'skipped_pages' => ['sometimes', 'array', 'max:50'],
            'skipped_pages.*' => ['required', 'integer', 'distinct', Rule::in($pages)],
            'items' => ['present', 'array', 'max:100'],
            'items.*.page' => ['required', 'integer', Rule::in($pages)],
            'items.*.region' => ['required', 'string', 'max:100'],
            'items.*.category' => ['sometimes', Rule::in(config('reimbursements.categories'))],
            'items.*.voucher_label' => ['sometimes', 'nullable', Rule::in(config('reimbursements.voucher_labels'))],
            'items.*.type' => ['sometimes', Rule::in(config('reimbursements.types'))],
            'items.*.lodging_nights' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'items.*.kind' => ['required', Rule::in(['invoice', 'receipt', 'payment', 'toll_summary'])],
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
        $issues = [];
        $pagesWithUnclearAmounts = [];
        $counts = [];
        $numbers = [];
        $itemsPerPage = $qrHeaders ? array_count_values(array_column($data['items'], 'page')) : [];
        $summaryRegions = [];
        foreach ($data['items'] as $item) {
            if ($item['kind'] === 'toll_summary') {
                $summaryRegions[$item['page']][] = $item['region'];
            }
        }
        foreach ($data['items'] as $item) {
            $page = $item['page'];
            $counts[$page] = ($counts[$page] ?? 0) + 1;
            $amount = $item['amount'];
            $warnings = $item['warnings'];
            if ($item['kind'] === 'toll_summary') {
                $item['kind'] = 'receipt';
                if ($amount === null) {
                    $warnings[] = '通行费汇总单的交易金额与价税合计未能核对一致，请对照原件确认。';
                }
            } elseif (isset($summaryRegions[$page])
                && (($item['type'] ?? null) === '高速费' || ($item['category'] ?? null) === '高速过路费')
                && (in_array($item['region'], $summaryRegions[$page], true) || in_array('整页', $summaryRegions[$page], true))) {
                $amount = null;
                $warnings[] = '这笔通行费可能已计入同页汇总单，请核对是否为独立凭证。';
            }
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
            $header = $qrHeaders[$page] ?? null;
            if ($header && $itemsPerPage[$page] === 1) {
                if ($item['kind'] === 'invoice' && $originalAmount === $header['qr_amount']
                    && ($item['number'] === $header['number'] || $item['date'] === $header['date'])) {
                    $item['number'] = $header['number'];
                    $item['date'] = $header['date'];
                } else {
                    $issues[] = ['page' => $page, 'message' => '请对照原件二维码核对凭证类型、票面金额及票号。'];
                }
            }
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
            if ($amount === null) {
                $pagesWithUnclearAmounts[$page] = true;
            } else {
                $warnings = array_values(array_filter($warnings, fn ($warning) => ! $this->isDateOnlyIssue($warning)));
            }
            $items[] = [
                'id' => $page.'-'.$counts[$page], 'page' => $page, 'region' => $item['region'],
                'category' => $item['category'] ?? null,
                'voucher_label' => $item['voucher_label'] ?? ($item['kind'] === 'invoice' ? '电子发票' : null),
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
        $pageIssues = array_filter($data['page_issues'], fn ($issue) => ! isset($counts[$issue['page']])
            || isset($pagesWithUnclearAmounts[$issue['page']]) || ! $this->isDateOnlyIssue($issue['message']));
        $issues = [...array_values($pageIssues), ...$issues];
        foreach ($pages as $page) {
            if (! isset($counts[$page]) && ! ($skipNonEvidence && in_array($page, $data['skipped_pages'] ?? [], true)) && ! collect($issues)->contains('page', $page)) {
                $issues[] = ['page' => $page, 'message' => '此页未识别到凭证，请核对原件。'];
            }
        }

        return ['items' => $items, 'issues' => $issues];
    }

    /** The summary's passage date is neither an invoice date nor a payment date. */
    private function tollSummaryFields(array $item): array
    {
        $number = $item['number'] ?? null;
        $amount = $this->tollAmount($item['amount'] ?? null);

        return [
            ...$item,
            'type' => '高速费', 'category' => '高速过路费', 'voucher_label' => null, 'lodging_nights' => null,
            'amount' => $amount === $this->tollAmount($item['total'] ?? null) ? $amount : null,
            'number' => (is_string($number) || is_int($number)) && preg_match('/^[0-9]{16}$/D', (string) $number) ? (string) $number : null,
            'date' => null, 'description' => '通行费汇总单'.($item['date'] ? ' '.$item['date'] : ''),
        ];
    }

    private function tollAmount(mixed $amount): ?string
    {
        if (! is_numeric($amount) || ! preg_match('/^(0|[1-9][0-9]{0,6})(?:\.([0-9]{1,2}))?$/D', (string) $amount, $parts)) {
            return null;
        }

        return $parts[1].'.'.str_pad($parts[2] ?? '', 2, '0');
    }

    private function isDateOnlyIssue(string $message): bool
    {
        // Require an explicit invoice/payment date and consume the entire observation.
        // Unknown wording may describe another issue on the same receipt.
        $date = '(?:(?:发票开票|开票|发票|支付|付款|交易)(?:的)?(?:日期|时间))';
        if (! preg_match('/'.$date.'/u', $message)) {
            return false;
        }
        $reading = '识别|提取|读取|读出|辨认|辨识|显示|印刷|填写|提供|标注|注明|记载|看清|看不清|确认|确定|准确|清晰|清楚|明确|核对|复核|核实|可见|遮挡';
        $problem = '模糊|缺失|缺少|缺漏|缺损|缺|为空|空白|有误|错误|异常|偏差|偏移|不符|不一致|无效|不完整|不标准|不规范|不明|不详|不清';
        $context = '未能|未|无法|不能|难以|不|可能|存在|疑似|有|的|与|或|及|和|原件|原票|文本层|票面|图像|文本|原文|字段|格式|仅|请|需要|需|建议|对照|人工|手工|手动|被|部分|信息|该|应为|为|YYYY-MM-DD';

        return preg_match('/^(?:'.$date.'|'.$reading.'|'.$problem.'|'.$context.'|[\s，,。；;：:、\/（）()\d.年月日\-])+$/iuD', trim($message)) === 1;
    }

    public function recognize(StoredAttachment $attachment, array $previous = [], bool $batch = false): array
    {
        [$pages, $done, $selected, $images, $imagePages, $issues, $headers, $summary] = $this->workspace->run(function (string $directory) use ($attachment, $previous, $batch): array {
            $path = $directory.'/source';
            $this->copyVerified($attachment, $path, $batch ? config('reimbursements.max_ai_bytes') : 20 * 1024 * 1024);
            $pages = 1;
            if ($attachment->mime_type === 'application/pdf') {
                $info = $this->pdfInfo($path, $batch);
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
            $summary = null;
            $issues = $previous['issues'] ?? [];
            foreach ($selected as $page) {
                try {
                    $image = $path;
                    if ($attachment->mime_type === 'application/pdf') {
                        $prefix = $directory.'/page-'.$page;
                        $this->run(['pdftoppm', '-f', (string) $page, '-l', (string) $page, '-singlefile', '-scale-to', (string) ($batch ? config('reimbursements.render_scale') : 2200), '-jpeg', '-jpegopt', 'quality='.($batch ? config('reimbursements.render_quality') : 85), $path, $prefix]);
                        $image = $prefix.'.jpg';
                    } elseif (($summary = $this->readTollSummary($path)) !== null) {
                        continue;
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

            $headers = $batch && $pages === 1 && $images && $attachment->mime_type === 'application/pdf'
                ? [1 => $this->readInvoiceHeader($path, $image)] : [];

            return [$pages, $done, $selected, $images, $imagePages, $issues, $headers, $summary];
        }, $attachment->size);
        $items = $previous['items'] ?? [];
        if ($summary || $images) {
            $result = $summary
                ? $this->normalize(['items' => [$summary], 'page_issues' => []], [1])
                : $this->visualResult('按附件顺序对应原文件页码：'.implode('、', $imagePages).'。逐页提取所有独立凭证。', $images, $imagePages, $batch, headers: $headers);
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

        return ['tier' => $summary ? 'local' : 'vision', 'status' => ! $complete ? 'processing' : ($issues ? 'attention' : 'completed'), 'items' => $items, 'issues' => $issues, 'pages' => $pages, 'done_pages' => $done];
    }

    private function readTollSummary(string $path): ?array
    {
        try {
            $output = $this->run(['python3', base_path('scripts/read_toll_summary.py'), $path]);
        } catch (UnexpectedValueException) {
            return null;
        }
        $fields = json_decode($output, true);
        if (! isset($fields['number'], $fields['amount'], $fields['date']) || ! array_key_exists('total', $fields)) {
            return null;
        }

        return [
            'page' => 1, 'region' => '整页', 'kind' => 'toll_summary', 'status' => 'issued',
            'currency' => 'CNY', 'uncertain' => false, 'warnings' => [],
            'number' => $fields['number'], 'amount' => $fields['amount'], 'total' => $fields['total'], 'date' => $fields['date'],
        ];
    }

    /** @param array<string, StoredAttachment> $attachments Indexed by batch file ID. */
    public function recognizeSinglePageGroup(array $attachments): array
    {
        [$files, $images, $headers] = $this->workspace->run(function (string $directory) use ($attachments): array {
            $files = [];
            $images = [];
            $headers = [];
            foreach ($attachments as $id => $attachment) {
                $path = $directory.'/'.$id;
                try {
                    $this->copyVerified($attachment, $path, 2 * 1024 * 1024);
                    if (! preg_match('/^Pages:\s+1\s*$/m', $this->pdfInfo($path, true))) {
                        continue;
                    }
                    $this->run(['pdftoppm', '-singlefile', '-scale-to', (string) config('reimbursements.render_scale'), '-jpeg', '-jpegopt', 'quality='.config('reimbursements.render_quality'), $path, $path]);
                    $images[] = Image::fromBase64(base64_encode(file_get_contents($path.'.jpg')), 'image/jpeg');
                    $files[count($images)] = $id;
                    $headers[count($images)] = $this->readInvoiceHeader($path, $path.'.jpg');
                } catch (UnexpectedValueException) {
                    continue;
                }
            }

            return [$files, $images, $headers];
        });
        if (! $images) {
            return [];
        }
        $pages = array_keys($files);
        $normalized = $this->visualResult('这些图片来自不同文件。按图片顺序编号 '.implode('、', $pages).'，以图片编号作为 page。独立提取，不跨文件合并。', $images, $pages, true, true, $headers);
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
                    $this->copyVerified($attachment, $path, config('reimbursements.max_ai_bytes'));
                    $info = $this->pdfInfo($path, true);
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
                }, $attachment->size);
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
            $busy = InvoiceRecognitionBusy::fromFailure($error, $results);
            if ($busy) {
                throw $busy;
            }
            logger()->warning('Invoice text extraction fell back to vision', ['reason' => $error::class, 'files' => count($documents)]);

            return $results;
        }
    }

    /** @return array{number: string, date?: string, qr_amount?: string}|null */
    private function readInvoiceHeader(string $path, string $image): ?array
    {
        try {
            $text = $this->run(['pdftotext', '-f', '1', '-l', '1', '-layout', '-enc', 'UTF-8', $path, '-']);
        } catch (UnexpectedValueException) {
            return null;
        }

        if (trim($text, " \n\r\t\f") !== '') {
            return BatchInvoiceTextRecognition::invoiceHeader($text);
        }
        try {
            $symbols = trim($this->run(['ZXingReader', '-formats', 'QRCode', '-1', $image]));
        } catch (UnexpectedValueException) {
            return null;
        }
        if (! preg_match('/\A[^\r\n]+ QRCode "01,32,,(\d{20}),(\d{1,7}\.\d{2}),(\d{4})(\d{2})(\d{2}),,[0-9A-Fa-f]{4}"\z/', $symbols, $fields)
            || ! checkdate((int) $fields[4], (int) $fields[5], (int) $fields[3])) {
            return null;
        }

        return ['number' => $fields[1], 'date' => $fields[3].'-'.$fields[4].'-'.$fields[5], 'qr_amount' => $fields[2]];
    }

    /** @param list<Image> $images
     * @param  list<int>  $pages
     * @param  array<int, array{number: string, date?: string, qr_amount?: string}|null>  $headers
     */
    private function visualResult(string $prompt, array $images, array $pages, bool $batch, bool $independentPages = false, array $headers = []): array
    {
        $headers = array_filter($headers);
        $textHeaders = array_filter($headers, fn ($header) => ! isset($header['qr_amount']));
        if ($textHeaders) {
            $prompt .= "\n以下为原 PDF 文本中唯一标注的票号及开票日期，键为图片页码。逐图核对票号，多凭证页不得共用票头。仅票号冲突时在 page_issues 标记。开票日期由系统从单票文本回填。".json_encode($textHeaders, JSON_THROW_ON_ERROR);
        }
        $model = $batch ? config('reimbursements.batch_vision_model') : null;
        $provider = $batch && str_starts_with($model, 'deepseek-') ? 'aimon-deepseek' : 'aimon';
        $agent = ReimbursementEvidenceAgent::make();
        try {
            $response = $agent->prompt($prompt, attachments: $images, provider: $provider, model: $model, timeout: 100);
        } catch (RequestException $error) {
            $fallback = config('reimbursements.vision_fallback_model');
            $reason = $error->response->json('error.message', '');
            if (! $batch || $error->response->status() !== 400 || $model === $fallback
                || ! is_string($reason) || ! preg_match('/(?:image|vision|multimodal|图像|图片)/iu', $reason)
                || ! preg_match('/unsupported|not support|not supported|text.only|only.*text|不支持/iu', $reason)) {
                throw $error;
            }
            $response = $agent->prompt($prompt, attachments: $images, provider: 'aimon', model: $fallback, timeout: 100);
        }
        $json = preg_replace('/^\s*```(?:json)?\s*|\s*```\s*$/i', '', $response->text);

        $result = $this->normalize(json_decode($json, true, flags: JSON_THROW_ON_ERROR), $pages, independentPages: $independentPages, qrHeaders: array_diff_key($headers, $textHeaders));
        foreach ($textHeaders as $page => $header) {
            $items = collect($result['items'])->where('page', $page);
            $item = $items->first();
            if ($items->count() !== 1) {
                continue;
            }
            if (! BatchInvoiceTextRecognition::matchesInvoiceHeader($item, $header)) {
                $result['issues'][] = ['page' => $page, 'message' => '票号与原件文本不一致，请对照原件核对。'];
            } elseif (isset($header['date']) && $item['kind'] === 'invoice') {
                $result['items'][$items->keys()->first()]['invoice_date'] = $header['date'];
            }
        }

        return $result;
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

    private function pdfInfo(string $path, bool $batch): string
    {
        $info = $this->run(['pdfinfo', $path]);
        if ($batch && preg_match('/^Encrypted:[ \t]+yes\b/im', $info)) {
            throw new UnexpectedValueException('PDF 已加密，请对照原件手工补录。');
        }

        return $info;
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
