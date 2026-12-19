<?php

namespace App\Support;

use App\Models\InvoiceStationItem;
use Illuminate\Support\Arr;

class InvoiceStationDetails
{
    private const TYPES = [
        '加油费' => '加油费', '住宿费' => '住宿费', '高速过路费' => '高速费', '交通费' => '差旅交通',
        '通信话费' => '话费', '餐饮招待费' => '客户招待', '办公打印费' => '办公采购',
    ];

    public function recognizedLines(array $result): array
    {
        return array_map(function (array $source): array {
            $category = $source['category'] ?? null;

            return [
                'id' => $source['id'],
                'category' => in_array($category, config('reimbursements.categories'), true)
                    ? $category : (array_search($source['type'] ?? '', self::TYPES, true) ?: '其他费用'),
                'amount' => $source['amount'] ?? null,
                'occurred_on' => $source['invoice_date'] ?? $source['payment_date'] ?? null,
                'voucher_label' => $source['voucher_label'] ?? null,
                'summary' => mb_substr(explode("\n", $source['description'] ?? '')[0], 0, 200),
                'invoice_number' => $source['number'] ?? null,
            ];
        }, $result['items'] ?? []);
    }

    public function manualLines(InvoiceStationItem $item, array $data): array
    {
        $previous = $item->manual_items ?: ($item->recognition_result['items'] ?? []);
        $known = array_column($previous, null, 'id');
        $lines = [];
        $used = [];
        $next = 1;
        foreach ($data['items'] ?? [$data] as $index => $row) {
            $id = $row['id'] ?? $previous[$index]['id'] ?? null;
            if (! isset($known[$id]) || isset($used[$id])) {
                do {
                    $id = '1-'.$next++;
                } while (isset($known[$id]) || isset($used[$id]));
            }
            $used[$id] = true;
            $lines[] = [
                'id' => $id, 'category' => $row['category'], 'amount' => (string) $row['amount'],
                'occurred_on' => $row['occurred_on'] ?? null, 'voucher_label' => $row['voucher_label'] ?? null,
                'summary' => $row['summary'], 'invoice_number' => $row['invoice_number'] ?? null,
            ];
        }

        return $lines;
    }

    public function reviewedEvidence(array $lines): array
    {
        $items = array_map(function (array $row): array {
            $kind = match ($row['voucher_label']) {
                '微信支付' => 'payment', '纸质收据', '快递发货单' => 'receipt', default => 'invoice',
            };

            return [
                ...Arr::only($row, ['id', 'category', 'amount', 'voucher_label']),
                'kind' => $kind, 'type' => self::TYPES[$row['category']] ?? '其他',
                'description' => $row['summary'], 'number' => $row['invoice_number'],
                'invoice_date' => $kind === 'invoice' ? $row['occurred_on'] : null,
                'payment_date' => $kind === 'invoice' ? null : $row['occurred_on'],
                'warnings' => [],
            ];
        }, $lines);

        return ['status' => 'reviewed', 'items' => $items, 'issues' => []];
    }

    public function aggregate(array $lines): array
    {
        $rows = collect($lines);
        $categories = $rows->pluck('category')->unique();
        $labels = $rows->pluck('voucher_label')->filter()->unique();
        $amounts = $rows->pluck('amount')->filter();
        $category = $categories->count() > 1 ? '多类费用' : ($categories->first() ?? '其他费用');

        return [
            'category' => $category, 'expense_type' => self::TYPES[$category] ?? '其他',
            'voucher_label' => $labels->count() > 1 ? '多种凭证' : $labels->first(),
            'occurred_on' => $rows->pluck('occurred_on')->filter()->first(),
            'amount_cents' => $amounts->isEmpty() || $amounts->count() !== $rows->count() ? null : $amounts->sum(function (string $amount): int {
                $parts = explode('.', $amount);

                return (int) $parts[0] * 100 + (int) str_pad($parts[1] ?? '', 2, '0');
            }),
            'item_count' => $rows->count(), 'invoice_number' => $rows->pluck('invoice_number')->filter()->first(),
            'summary' => $rows->first()['summary'] ?? null,
        ];
    }

    public function warnings(InvoiceStationItem $item, array $lines): array
    {
        $others = InvoiceStationItem::where('user_id', $item->user_id)->whereKeyNot($item->id);
        $issues = [];
        if ($item->sha256 && (clone $others)->where('sha256', $item->sha256)->exists()) {
            $issues[] = '已有相同文件，请勿重复报销。';
        }
        $numbers = array_filter(array_column($lines, 'invoice_number'));
        if ($numbers && ((clone $others)->whereIn('invoice_number', $numbers)->exists()
            || $others->where('item_count', '>', 1)->select(['manual_items', 'recognition_result'])->cursor()
                ->contains(fn (InvoiceStationItem $other): bool => (bool) array_intersect($numbers, array_column(
                    $other->manual_items ?: $this->recognizedLines($other->recognition_result ?? []), 'invoice_number'
                ))))) {
            $issues[] = '其他文件存在相同发票号码，请核对。';
        }

        return $issues;
    }

    public function present(InvoiceStationItem $item): array
    {
        $lines = $item->manual_items ?: $this->recognizedLines($item->recognition_result ?? []);

        return [
            ...$item->only(['id', 'original_name', 'size', 'mime', 'recognition_status', 'reimbursement_status',
                'category', 'expense_type', 'voucher_label', 'amount_cents', 'item_count', 'invoice_number', 'summary',
                'revision', 'is_manually_edited', 'manual_items', 'issues', 'error_message', 'draft_id',
                'reimbursement_id', 'reimbursement_version_id', 'submitted_at', 'reimbursed_at', 'archived_at']),
            'occurred_on' => $item->occurred_on?->toDateString(), 'month' => ($item->occurred_on ?? $item->created_at)->format('Y-m'),
            'name' => $item->original_name, 'uploaded_on' => $item->created_at->toDateString(),
            'reimbursement_code' => $item->reimbursement_id ? 'BX-'.$item->reimbursement_id : null,
            'current_version' => $item->current_version_id === $item->reimbursement_version_id,
            'version_status' => $item->version_status, 'items' => $lines, 'editable' => $item->editable(),
            'preview_url' => route('reimbursements.invoice-station.preview', $item->id, false),
        ];
    }
}
