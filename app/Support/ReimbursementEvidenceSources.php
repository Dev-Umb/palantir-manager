<?php

namespace App\Support;

use App\Models\ReimbursementUpload;
use App\Models\ReimbursementVersion;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ReimbursementEvidenceSources
{
    /** @return list<array<string, mixed>> */
    public function withRecognizedExpenses(ReimbursementVersion $version): array
    {
        $items = $version->items;
        $sourceIds = collect($items)->pluck('evidence_source.upload_id')->filter()->unique();
        if ($sourceIds->isEmpty()) {
            return $items;
        }

        $uploads = ReimbursementUpload::where('reimbursement_id', $version->reimbursement_id)
            ->whereKey($sourceIds->all())->get(['id', 'evidence_result'])->keyBy('id');

        return $this->withRecognizedItems($items, $uploads);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  Collection<string, ReimbursementUpload>  $uploads
     * @return list<array<string, mixed>>
     */
    public function withRecognizedItems(array $items, Collection $uploads): array
    {
        foreach ($items as $index => $item) {
            $source = $item['evidence_source'] ?? null;
            if ($source && ($upload = $uploads->get($source['upload_id']))) {
                $candidate = collect($upload->evidence_result['items'] ?? [])->firstWhere('id', $source['candidate_id']);
                if (isset($candidate['type'], $candidate['description'])) {
                    $items[$index]['recognized_expense'] = ['type' => $candidate['type'], 'description' => str($candidate['description'])->before("\n")->toString()];
                }
            }
        }

        return $items;
    }

    public function validate(array $items, bool $forSubmission = false): void
    {
        $seen = [];
        $numbers = [];
        foreach ($items as $item) {
            $source = $item['evidence_source'] ?? null;
            if ($source && ! in_array($source['upload_id'], $item['attachments'], true)) {
                throw ValidationException::withMessages(['items' => '费用来源必须是本项附件。']);
            }
            foreach ($item['attachments'] as $id) {
                $candidate = $source && $source['upload_id'] === $id ? $source['candidate_id'] : null;
                if ($candidate !== null) {
                    $upload = ReimbursementUpload::find($id);
                    $identified = collect($upload?->evidence_result['items'] ?? [])->firstWhere('id', $candidate);
                    if ($forSubmission && ($number = $identified['number'] ?? null)) {
                        if (isset($numbers[$number]) && $upload->evidence_status !== 'reviewed') {
                            throw ValidationException::withMessages(['items' => '存在相同凭证号，请核对并明确处理重复费用。']);
                        }
                        $numbers[$number] = true;
                    }
                    if (! collect($upload?->evidence_result['items'] ?? [])->contains('id', $candidate)) {
                        throw ValidationException::withMessages(['items' => '费用来源不存在，请重新核对附件。']);
                    }
                }
                if (isset($seen[$id]) && ($candidate === null || in_array(null, $seen[$id], true) || in_array($candidate, $seen[$id], true))) {
                    throw ValidationException::withMessages(['items' => '同一张凭证不能重复计入费用。']);
                }
                $seen[$id][] = $candidate;
            }
        }
    }
}
