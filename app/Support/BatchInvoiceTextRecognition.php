<?php

namespace App\Support;

use App\Ai\Agents\ReimbursementEvidenceAgent;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class BatchInvoiceTextRecognition
{
    public function __construct(private StandardInvoiceParser $parser) {}

    /** @return array{number: string, date?: string}|null */
    public static function invoiceHeader(string $text): ?array
    {
        $text = mb_convert_kana($text, 'as', 'UTF-8');
        if (preg_match_all('/(?:发票|票据)号码/u', $text) !== 1
            || ! preg_match('/(?:发票|票据)号码\s*[:：]\s*(\d{20}|\d{10}|\d{8})(?!\d)/u', $text, $number)) {
            return null;
        }
        $header = ['number' => $number[1]];
        if (preg_match_all('/开票日期/u', $text) === 1
            && preg_match('/开票日期\s*[:：]\s*(\d{4})(?:[年\/-](\d{1,2})[月\/-](\d{1,2})日?|(\d{2})(\d{2}))(?!\d)/u', $text, $date)) {
            $month = (int) ($date[4] ?? $date[2]);
            $day = (int) ($date[5] ?? $date[3]);
            if (checkdate($month, $day, (int) $date[1])) {
                $header['date'] = sprintf('%04d-%02d-%02d', $date[1], $month, $day);
            }
        }

        return $header;
    }

    /** @param  array{number: string, date?: string}  $header */
    public static function matchesInvoiceHeader(array $item, array $header): bool
    {
        return $item['number'] === $header['number']
            && (! isset($header['date']) || $item['invoice_date'] === $header['date']);
    }

    public function local(string $text, ReimbursementEvidenceRecognition $recognizer): ?array
    {
        $text = mb_convert_kana($text, 'as', 'UTF-8');
        if (preg_match('/红字|作废|负数|退款|外币|美元|USD|EUR|港币|HKD/iu', $text)) {
            return null;
        }
        if (preg_match('/^\h*(?:河北省收费公路车辆通行费票据|江苏省车辆通行费专用票据)[（(]电子[)）]\h*$/mu', $text)) {
            return $this->localTollReceipt($text, $recognizer);
        }
        if (preg_match('/电子发票[（(]铁路电子客票[)）]/u', $text)) {
            if (preg_match('/退票|改签|手续费/u', $text)
                || preg_match_all('/票价\s*[:：]\s*[¥￥]\s*([0-9]{1,7}\.[0-9]{2})(?![0-9])/u', $text, $fares) !== 1
                || preg_match_all('/发票号码\s*[:：]\s*([0-9]{20})(?![0-9])/u', $text, $numbers) !== 1
                || ! preg_match('/开票日期\s*[:：]\s*(\d{4})年(\d{1,2})月(\d{1,2})日/u', $text, $date)
                || ! checkdate((int) $date[2], (int) $date[3], (int) $date[1]) || (float) $fares[1][0] <= 0) {
                return null;
            }

            return $this->invoice($recognizer, '差旅交通', '铁路客票', $fares[1][0], $numbers[1][0], sprintf('%04d-%02d-%02d', $date[1], $date[2], $date[3]));
        }
        $fields = $this->parser->parse($text)['fields'];
        if (! $fields['total_cents'] || $fields['total_cents'] > 999999999 || ! $fields['invoice_date'] || ! $fields['seller'] || ! $fields['invoice_number']
            || ! preg_match('/电子发票|增值税.*发票/u', $text)
            || ! preg_match('/[￥¥]|人民币/u', $text)) {
            return null;
        }
        preg_match_all('/[*＊]([^*＊\r\n]{1,24})[*＊]([^\s*＊]{1,40})/u', $text, $lines, PREG_SET_ORDER);
        $types = [];
        $lodgingNights = null;
        foreach ($lines as [$label, $category, $item]) {
            $type = match (true) {
                in_array($category, ['生产生活服务', '生活服务', '住宿服务'], true) && in_array($item, ['住宿', '住宿费', '住宿服务', '房费', '客房费'], true) => '住宿费',
                in_array($category, ['汽油', '车用汽油', '乙醇汽油', '柴油', '车用柴油', '车用天然气', '充电服务'], true) || (str_contains($category, '成品油') && preg_match('/汽油|柴油/u', $item)) => '加油费',
                str_contains($category, '电信服务') => '话费',
                preg_match('/生产生活服务|经营租赁|交通运输/u', $category) && preg_match('/通行费|高速公路/u', $item) => '高速费',
                preg_match('/运输服务|交通运输/u', $category) && preg_match('/客运|旅客运输|客票/u', $item) => '差旅交通',
                $category === '印刷品' && str_contains($item, '名片') => '办公采购',
                default => null,
            };
            if (! $type) {
                return null;
            }
            if ($type === '住宿费') {
                // Additional stay details and multiple charge lines need the existing full-document reader.
                if (count($lines) !== 1 || preg_match('/入住|离店|退房|住客|住店|多间|多房|多人|[\d一二两三四五六七八九十]\h*(?:天|晚|夜|间|人)|\d{1,2}[月.\/-]\d{1,2}日?\h*(?:至|到|[-~～—])\h*(?:\d{4}[年.\/-])?\d{1,2}[月.\/-]\d{1,2}/u', $text)) {
                    return null;
                }
                $columns = trim(explode("\n", explode($label, $text, 2)[1], 2)[0]);
                $lodging = $this->lodgingDetail($columns);
                if ($lodging === null) {
                    return null;
                }
                [$lodgingNights, $basis] = $lodging;
                $item .= $basis;
            }
            $types[$type] = $item;
        }
        if (count($types) !== 1) {
            return null;
        }
        $cents = $fields['total_cents'];

        return $this->invoice($recognizer, array_key_first($types), reset($types), sprintf('%d.%02d', intdiv($cents, 100), $cents % 100), $fields['invoice_number'], $fields['invoice_date'], $lodgingNights);
    }

    private function localTollReceipt(string $text, ReimbursementEvidenceRecognition $recognizer): ?array
    {
        $header = self::invoiceHeader($text);
        if (! isset($header['date']) || preg_match_all('/金额合计/u', $text) !== 1
            || ! preg_match('/项目编码[^\n]*项目名称[^\n]*金额\h*[（(]元[)）][^\n]*\R\s*(\d+\h+(?:客车)?车辆通行费(?:[（(]限于政府还贷[)）])?)\h+次\h+1(?:\.0+)?\h+\d+(?:\.\d+)?\h+(\d{1,7}\.\d{2})\s*金额合计\h*[（(]大写[)）][^\n]+?[（(]小写[)）]\h*([0-9]+\.\d{2})\h*$/mu', $text, $line)
            || $line[2] !== $line[3] || (float) $line[2] <= 0) {
            return null;
        }

        return $this->invoice($recognizer, '高速费', '车辆通行费', $line[2], $header['number'], $header['date']);
    }

    /** @return array{int|null, string}|null */
    private function lodgingDetail(string $columns): ?array
    {
        // Rightmost columns are net amount, tax rate and tax amount. Only read a quantity to their left.
        $totals = '\d+\.\d{2}\h+(?:\d+(?:\.\d+)?%|免税|不征税)\h+(?:\d+\.\d{2}|\*{1,3})';
        if (preg_match('/^'.$totals.'$/u', $columns)) {
            return [1, '（未注明住宿天数、数量及入住离店日期，按约定默认1天）'];
        }
        if (! preg_match('/^(?:间\h+)?(天|晚|夜|间夜|间)\h+([1-9]\d{0,3})(?:\.0+)?\h+\d+(?:\.\d+)?\h+'.$totals.'$/u', $columns, $matches)) {
            return null;
        }
        $quantity = (int) $matches[2];
        if ($matches[1] === '间') {
            return $quantity === 1 ? [1, '（明细1间，未明确住宿日期，按约定计1天）'] : [null, ''];
        }

        return $quantity <= 3650 ? [$quantity, ''] : null;
    }

    private function invoice(ReimbursementEvidenceRecognition $recognizer, string $type, string $description, string $amount, string $number, string $date, ?int $lodgingNights = null): array
    {
        $candidate = ['page' => 1, 'region' => '整页', 'kind' => 'invoice', 'status' => 'issued', 'type' => $type,
            'amount' => $amount, 'category' => match ($type) {
                '差旅交通' => '交通费', '高速费' => '高速过路费', '话费' => '通信话费', '办公采购' => '办公打印费', default => $type,
            }, 'currency' => 'CNY', 'date' => $date, 'number' => $number,
            'description' => $description, 'lodging_nights' => $lodgingNights, 'uncertain' => false, 'warnings' => []];

        return $this->result($recognizer->normalize(['items' => [$candidate], 'page_issues' => []], [1]), 1, 'local');
    }

    /** @param array<string, list<string>> $documents */
    public function extract(array $documents, ReimbursementEvidenceRecognition $recognizer): array
    {
        if (! $documents) {
            return [];
        }
        $provider = config('ai.providers.aimon');
        $instructions = (new ReimbursementEvidenceAgent)->instructions()."\n输入为互相独立的文件，pages数组保留原件页序。每个文件分别执行以上规则。只输出 JSON 对象，results 是以输入文件 key 为键的对象，每个值为该文件的 items 和 page_issues，页码从1开始。不得跨文件引用。";
        $response = Http::withToken($provider['key'])->timeout(75)->post(rtrim($provider['url'], '/').'/chat/completions', [
            'model' => config('reimbursements.batch_text_model'), 'messages' => [
                ['role' => 'system', 'content' => $instructions],
                ['role' => 'user', 'content' => json_encode($documents, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ], 'response_format' => ['type' => 'json_object'], 'stream' => false,
        ])->throw();
        $raw = $response->json('choices.0.message.content');
        if (! is_string($raw) || $response->json('choices.0.finish_reason') !== 'stop') {
            return [];
        }
        $results = json_decode(trim(preg_replace('/^\s*```(?:json)?\s*|\s*```\s*$/i', '', $raw)), true, flags: JSON_THROW_ON_ERROR)['results'] ?? [];
        $accepted = [];
        foreach ($documents as $id => $pages) {
            if (! is_array($results[$id] ?? null)) {
                continue;
            }
            try {
                $value = $recognizer->normalize($results[$id], range(1, count($pages)));
            } catch (ValidationException) {
                continue;
            }
            if (! $value['items'] || $value['issues'] || collect($value['items'])->contains(fn ($item) => $item['amount'] === null)) {
                continue;
            }
            foreach ($value['items'] as $index => $item) {
                $page = mb_convert_kana($pages[$item['page'] - 1], 'as', 'UTF-8');
                if (! $this->isDeclaredWaybillValue($page, $item)) {
                    continue;
                }
                $message = '识别金额来自保价或代收货款，请对照原件填写实际运费。';
                $value['items'][$index]['amount'] = null;
                $value['items'][$index]['original_amount'] = null;
                $value['items'][$index]['warnings'][] = $message;
                $value['issues'][] = ['page' => $item['page'], 'message' => $message];
            }
            $source = mb_convert_kana(implode("\n", $pages), 'as', 'UTF-8');
            $figures = preg_replace('/[,，]/u', '', $source);
            if (collect($value['items'])->contains(fn ($item) => $item['original_amount'] !== null && ! preg_match('/(?<![0-9.])'.preg_quote($item['original_amount'], '/').'(?![0-9.])/', $figures))) {
                continue;
            }
            $fields = $this->parser->parse($source)['fields'];
            if ($fields['invoice_number'] && ! in_array($fields['invoice_number'], array_column($value['items'], 'number'), true)) {
                continue;
            }
            $sum = collect($value['items'])->sum(fn ($item) => (int) str_replace('.', '', $item['original_amount'] ?? '0'));
            if ($fields['total_cents'] !== null && $fields['total_cents'] !== $sum) {
                continue;
            }
            if (count($pages) === 1 && count($value['items']) === 1) {
                $header = self::invoiceHeader(reset($pages));
                if ($header && ! self::matchesInvoiceHeader($value['items'][0], $header)) {
                    continue;
                }
            }
            $accepted[$id] = $this->result($value, count($pages), 'text');
        }

        return $accepted;
    }

    private function isDeclaredWaybillValue(string $page, array $item): bool
    {
        if ($item['voucher_label'] !== '快递发货单' && ! preg_match('/快递|运单|运费/u', $page)) {
            return false;
        }
        $page = str_replace([',', '，'], '', $page);
        $amount = rtrim(rtrim($item['original_amount'], '0'), '.');
        $fraction = str_contains($amount, '.') ? '0*' : '(?:\.0+)?';
        $value = '(?:[\s:：¥￥]|人民币|[（(]元[）)])*'.preg_quote($amount, '/').$fraction.'(?![\d.])';
        $excluded = '(?:声明价值|申报价值|保价(?:金额|价值)?|代收货款(?:金额)?)';
        $charge = '(?:运费(?:合计|金额)?|实付(?:金额)?|费用合计|收费合计)';

        return preg_match('/'.$excluded.$value.'/u', $page) && ! preg_match('/'.$charge.$value.'/u', $page);
    }

    private function result(array $value, int $pages, string $tier): array
    {
        return [...$value, 'status' => $value['issues'] ? 'attention' : 'completed', 'pages' => $pages, 'done_pages' => range(1, $pages), 'tier' => $tier];
    }
}
