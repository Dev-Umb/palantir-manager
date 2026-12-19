<?php

namespace App\Actions;

use App\Models\InvoiceStationItem;
use App\Models\ReimbursementBatch;
use App\Models\ReimbursementDraft;
use App\Models\ReimbursementUpload;
use App\Models\ReimbursementVersion;
use App\Models\User;
use App\Support\InvoiceStationDetails;
use App\Support\ReimbursementDraftItems;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InvoiceStationDrafts
{
    public function __construct(private InvoiceStationDetails $details, private ReimbursementDraftItems $builder) {}

    public function createDraft(User $owner, array $ids): ReimbursementDraft
    {
        return DB::transaction(function () use ($owner, $ids): ReimbursementDraft {
            User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
            $items = InvoiceStationItem::where('user_id', $owner->id)->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($items->count() === count($ids) && $items->every->editable(), 409, '发票已被选用或正在识别，请刷新。');
            abort_if($items->sum('size') > config('reimbursements.max_submission_bytes'), 422, '所选发票合计超过单次报销大小限制。');
            $rows = $items->flatMap(function (InvoiceStationItem $item): array {
                $manual = $item->is_manually_edited && $item->manual_items;
                $sources = $manual ? $this->details->reviewedEvidence($item->manual_items)['items'] : ($item->recognition_result['items'] ?? []);

                return $this->builder->build($item->upload_id, $item->original_name, ['sources' => $sources], $manual);
            });
            abort_if($rows->count() > config('reimbursements.max_items'), 422, '费用明细过多，请分次选票。');
            $type = $items->pluck('expense_type')->unique()->count() === 1 ? ($items->first()->expense_type ?: '其他') : '其他';
            $batch = new ReimbursementBatch([
                'user_id' => $owner->id, 'source' => 'invoice_station',
                'status' => $items->every(fn (InvoiceStationItem $item): bool => $item->recognition_status === 'recognized') ? 'completed' : 'attention',
            ]);
            $batch->forceFill(['finished_at' => now()])->save();
            $draft = new ReimbursementDraft([
                'id' => (string) Str::uuid(), 'batch_id' => $batch->id, 'user_id' => $owner->id, 'revision' => 1,
                'payload' => ['title' => $type.'批量报销 '.now()->format('m-d'), 'type' => $type, 'note' => '',
                    'cc' => [], 'items' => $this->builder->ordered($rows)],
            ]);
            $draft->forceFill(['viewed_at' => now()])->save();
            $assigned = ReimbursementUpload::whereKey($items->pluck('upload_id'))->where('user_id', $owner->id)
                ->whereNull('reimbursement_id')->whereNull('draft_id')->update(['draft_id' => $draft->id]);
            abort_unless($assigned === $items->count(), 409, '部分原件已用于其他草稿或报销单。');
            InvoiceStationItem::whereKey($ids)->update(['reimbursement_status' => 'in_draft', 'draft_id' => $draft->id]);

            return $draft;
        }, 3);
    }

    public function validateAssignment(array $ids, ?string $draftId, ?int $reimbursementId): void
    {
        $items = InvoiceStationItem::withTrashed()->whereIn('upload_id', $ids)->lockForUpdate()->get();
        foreach ($items as $item) {
            $assigned = $draftId && $item->reimbursement_status === 'in_draft' && $item->draft_id === $draftId;
            $resubmitting = $reimbursementId && $item->reimbursement_status === 'submitted' && $item->reimbursement_id === $reimbursementId;
            abort_unless(! $item->trashed() && ($assigned || $resubmitting), 409, '请从发票站选票或在关联单据中继续操作。');
        }
    }

    public function releaseRemoved(ReimbursementDraft $draft, array $retained = []): void
    {
        $removed = InvoiceStationItem::where('draft_id', $draft->id)->where('reimbursement_status', 'in_draft')
            ->whereNotIn('upload_id', $retained)->lockForUpdate()->pluck('upload_id');
        if ($removed->isEmpty()) {
            return;
        }
        ReimbursementUpload::whereKey($removed)->where('draft_id', $draft->id)->whereNull('reimbursement_id')->update(['draft_id' => null]);
        InvoiceStationItem::whereIn('upload_id', $removed)->where('draft_id', $draft->id)
            ->update(['draft_id' => null, 'reimbursement_status' => 'available']);
    }

    public function submitted(ReimbursementVersion $version, ?ReimbursementDraft $draft, array $ids): void
    {
        InvoiceStationItem::where('user_id', $version->user_id)->whereIn('upload_id', $ids)->update([
            'reimbursement_status' => 'submitted', 'draft_id' => null, 'reimbursement_id' => $version->reimbursement_id,
            'reimbursement_version_id' => $version->id, 'submitted_at' => now(),
        ]);
        if ($draft?->batch_id) {
            $this->releaseRemoved($draft, $ids);
        }
    }

    public function archive(ReimbursementVersion $version): void
    {
        $ids = collect($version->items)->flatMap(fn (array $row): array => array_column($row['attachments'], 'id'));
        InvoiceStationItem::where('reimbursement_id', $version->reimbursement_id)->whereIn('upload_id', $ids)
            ->where('reimbursement_status', 'submitted')->update([
                'reimbursement_status' => 'reimbursed', 'reimbursement_version_id' => $version->id,
                'reimbursed_at' => now(), 'archived_at' => now(),
            ]);
    }
}
