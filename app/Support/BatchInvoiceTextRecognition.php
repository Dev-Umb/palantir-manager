<?php

namespace App\Support;

use App\Ai\Agents\ReimbursementEvidenceAgent;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class BatchInvoiceTextRecognition
{
    public function __construct(private StandardInvoiceParser $parser) {}

    public function local(string $text, ReimbursementEvidenceRecognition $recognizer): ?array
    {
        $text = mb_convert_kana($text, 'as', 'UTF-8');
        if (preg_match('/红字|作废|负数|退款|外币|美元|USD|EUR|港币|HKD/iu', $text)) {
            return null;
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
        foreach ($lines as [, $category, $item]) {
            $type = match (true) {
                in_array($category, ['汽油', '乙醇汽油', '柴油'], true) || (str_contains($category, '成品油') && preg_match('/汽油|柴油/u', $item)) => '加油费',
                str_contains($category, '电信服务') => '话费',
                preg_match('/生产生活服务|经营租赁|交通运输/u', $category) && preg_match('/通行费|高速公路/u', $item) => '高速费',
                preg_match('/运输服务|交通运输/u', $category) && preg_match('/客运|旅客运输|客票/u', $item) => '差旅交通',
                $category === '印刷品' && str_contains($item, '名片') => '办公采购',
                default => null,
            };
            if (! $type) {
                return null;
            }
            $types[$type] = $item;
        }
        if (count($types) !== 1) {
            return null;
        }
        $cents = $fields['total_cents'];

        return $this->invoice($recognizer, array_key_first($types), reset($types), sprintf('%d.%02d', intdiv($cents, 100), $cents % 100), $fields['invoice_number'], $fields['invoice_date']);
    }

    private function invoice(ReimbursementEvidenceRecognition $recognizer, string $type, string $description, string $amount, string $number, string $date): array
    {
        $candidate = ['page' => 1, 'region' => '整页', 'kind' => 'invoice', 'status' => 'issued', 'type' => $type,
            'amount' => $amount, 'currency' => 'CNY', 'date' => $date, 'number' => $number,
            'description' => $description, 'uncertain' => false, 'warnings' => []];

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
            $source = mb_convert_kana(implode("\n", $pages), 'as', 'UTF-8');
            $figures = preg_replace('/[,，]/u', '', $source);
            if (collect($value['items'])->contains(fn ($item) => ! preg_match('/(?<![0-9.])'.preg_quote($item['original_amount'], '/').'(?![0-9.])/', $figures))) {
                continue;
            }
            $fields = $this->parser->parse($source)['fields'];
            if ($fields['invoice_number'] && ! in_array($fields['invoice_number'], array_column($value['items'], 'number'), true)) {
                continue;
            }
            $sum = collect($value['items'])->sum(fn ($item) => (int) str_replace('.', '', $item['original_amount']));
            if ($fields['total_cents'] !== null && $fields['total_cents'] !== $sum) {
                continue;
            }
            $accepted[$id] = $this->result($value, count($pages), 'text');
        }

        return $accepted;
    }

    private function result(array $value, int $pages, string $tier): array
    {
        return [...$value, 'status' => 'completed', 'pages' => $pages, 'done_pages' => range(1, $pages), 'tier' => $tier];
    }
}
