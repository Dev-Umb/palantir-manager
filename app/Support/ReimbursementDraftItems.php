<?php

namespace App\Support;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

class ReimbursementDraftItems
{
    /** @return list<array<string, mixed>> */
    public function build(string $uploadId, string $name, array $result, bool $manual = false): array
    {
        if (empty($result['sources'])) {
            $legacy = array_key_exists('sources', $result) ? [] : $result;

            return [['description' => $legacy['description'] ?? '', 'amount' => $legacy['amount'] ?? '',
                'invoice_date' => $legacy['invoice_date'] ?? null, 'attachments' => [$uploadId]]];
        }

        return array_map(function (array $source) use ($uploadId, $name, $manual): array {
            $description = $source['description'];
            if (! $manual) {
                $description .= "\n来源：".$name.'，第 '.$source['page'].' 页 '.($source['region'] ?? '');
            }

            return [
                'description' => mb_substr($description, 0, 500),
                ...array_filter(Arr::only($source, ['category', 'voucher_label', 'payment_date', 'kind'])),
                'amount' => $source['amount'] ?? '', 'invoice_date' => $source['invoice_date'] ?? null,
                'attachments' => [$uploadId], 'evidence_source' => ['upload_id' => $uploadId, 'candidate_id' => $source['id']],
            ];
        }, $result['sources']);
    }

    public function ordered(Collection $items): array
    {
        $order = array_flip(config('reimbursements.categories'));

        return $items->sortBy(fn (array $row): int => $order[$row['category'] ?? '其他费用'] ?? $order['其他费用'])->values()->all();
    }
}
