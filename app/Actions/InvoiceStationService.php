<?php

namespace App\Actions;

use App\Jobs\RecognizeStationInvoice;
use App\Jobs\RecognizeStationInvoiceGroup;
use App\Models\InvoiceStationItem;
use App\Models\ReimbursementDraft;
use App\Models\ReimbursementUpload;
use App\Models\ReimbursementVersion;
use App\Models\User;
use App\Support\InvoiceStationDetails;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class InvoiceStationService
{
    public function __construct(
        private InvoiceStationDetails $details,
        private InvoiceStationUploads $uploads,
        private InvoiceStationDrafts $drafts,
    ) {}

    public function reserveMany(User $owner, array $files): array
    {
        $this->authorize($owner);
        abort_unless(count($files) >= 1 && count($files) <= 50, 422);

        return $this->uploads->reserveMany($owner, $files);
    }

    public function confirm(User $owner, array $ids): array
    {
        $this->authorize($owner);
        abort_unless(count($ids) >= 1 && count($ids) <= 30, 422);

        return $this->uploads->confirm($owner, $ids);
    }

    public function createDraft(User $owner, array $ids): ReimbursementDraft
    {
        $this->authorize($owner);
        abort_unless(count($ids) >= 1 && count($ids) <= config('reimbursements.max_batch_files'), 422);

        return $this->drafts->createDraft($owner, $ids);
    }

    private function canSubmit(User $user): bool
    {
        return $user->canDo('reimbursements.submit') && ! $user->isTimebookOperator() && ! $user->isCashier();
    }

    public function authorize(User $user): void
    {
        abort_unless($this->canSubmit($user), 403);
        abort_unless(config('reimbursements.invoice_station_enabled'), 503, '发票站暂未开放。');
    }

    private function owned(User $user): Builder
    {
        return InvoiceStationItem::where('user_id', $user->id)->where('recognition_status', '!=', 'uploading');
    }

    public function workspace(User $user): array
    {
        $enabled = config('reimbursements.invoice_station_enabled') && $this->canSubmit($user);
        $summary = $enabled ? $this->summary($user) : [];

        return [
            'invoice_station_enabled' => $enabled, 'station_available' => $summary['available_count'] ?? 0,
            'station_available_cents' => $summary['available_cents'] ?? 0, 'station_processing' => $summary['processing_count'] ?? 0,
        ];
    }

    private function summary(User $user): array
    {
        $stats = $this->owned($user)->selectRaw("
            SUM(CASE WHEN reimbursement_status = 'available' THEN 1 ELSE 0 END) AS available_count,
            SUM(CASE WHEN reimbursement_status = 'available' THEN amount_cents ELSE 0 END) AS available_cents,
            SUM(CASE WHEN recognition_status IN ('queued', 'processing') THEN 1 ELSE 0 END) AS processing_count,
            SUM(CASE WHEN reimbursement_status IN ('in_draft', 'submitted') THEN 1 ELSE 0 END) AS in_progress_count,
            SUM(CASE WHEN reimbursement_status = 'reimbursed' THEN 1 ELSE 0 END) AS reimbursed_count,
            SUM(CASE WHEN reimbursement_status = 'reimbursed' THEN amount_cents ELSE 0 END) AS reimbursed_cents
        ")->toBase()->first();

        return array_map('intval', (array) $stats);
    }

    public function listing(User $user, array $filters): array
    {
        $tab = $filters['tab'] ?? 'available';
        $query = $this->owned($user)->whereIn('reimbursement_status', $tab === 'in_progress' ? ['in_draft', 'submitted'] : [$tab]);
        $categories = (clone $query)->whereNotNull('category')->selectRaw('category AS name, COUNT(*) AS count')
            ->groupBy('category')->toBase()->get();
        $attention = (clone $query)->whereIn('recognition_status', ['attention', 'failed'])->count();
        $month = 'substr(CAST(COALESCE(occurred_on, DATE(created_at)) AS CHAR(10)), 1, 7)';
        $months = (clone $query)->selectRaw($month.' AS month')->distinct()->orderByDesc('month')->toBase()->pluck('month');
        if (! empty($filters['month'])) {
            $query->whereRaw($month.' = ?', [$filters['month']]);
        }
        if (! empty($filters['category'])) {
            $query->where('category', $filters['category']);
        }
        if (! empty($filters['recognition'])) {
            $query->whereIn('recognition_status', $filters['recognition'] === 'attention' ? ['attention', 'failed'] : [$filters['recognition']]);
        }
        if (isset($filters['q'])) {
            $pattern = '%'.$filters['q'].'%';
            $query->where(fn (Builder $builder) => $builder->whereLike('original_name', $pattern)
                ->orWhereLike('summary', $pattern)->orWhereLike('invoice_number', $pattern));
        }
        $monthTotals = (clone $query)->selectRaw($month.' AS month, COUNT(*) AS count, COALESCE(SUM(amount_cents), 0) AS cents')
            ->groupByRaw($month)->toBase()->get()->keyBy('month');
        match ($filters['sort'] ?? 'occurred_desc') {
            'amount_desc' => $query->orderByDesc('amount_cents'),
            'uploaded_desc' => $query->latest(),
            default => $query->orderByRaw('COALESCE(occurred_on, DATE(created_at)) DESC')->latest(),
        };
        $records = $query->addSelect([
            'version_status' => ReimbursementVersion::select('status')
                ->whereColumn('reimbursement_versions.id', 'invoice_station_items.reimbursement_version_id'),
            'current_version_id' => ReimbursementVersion::select('id')
                ->whereColumn('reimbursement_versions.reimbursement_id', 'invoice_station_items.reimbursement_id')
                ->orderByDesc('number')->limit(1),
        ])->orderByDesc('id')->paginate(20)->through($this->details->present(...));

        return [
            'summary' => $this->summary($user), 'categories' => $categories, 'months' => $months, 'records' => $records,
            'month_totals' => $monthTotals, 'attention_count' => $attention, 'category_options' => config('reimbursements.categories'),
            'voucher_labels' => config('reimbursements.voucher_labels'),
        ];
    }

    private function editable(User $user, string $id): InvoiceStationItem
    {
        User::whereKey($user->id)->lockForUpdate()->firstOrFail();
        $item = InvoiceStationItem::where('user_id', $user->id)->lockForUpdate()->find($id);
        abort_unless($item?->editable(), 409, '发票状态已变化，无法操作，请刷新。');

        return $item;
    }

    public function update(User $user, string $id, array $data): InvoiceStationItem
    {
        return DB::transaction(function () use ($user, $id, $data): InvoiceStationItem {
            $item = $this->editable($user, $id);
            abort_unless($item->revision === (int) $data['revision'], 409, '发票已更新，请重新打开后编辑。');
            $lines = $this->details->manualLines($item, $data);
            $item->forceFill([
                ...$this->details->aggregate($lines), 'manual_items' => $lines, 'is_manually_edited' => true,
                'manually_edited_at' => now(), 'revision' => $item->revision + 1, 'recognition_status' => 'recognized',
                'issues' => $this->details->warnings($item, $lines), 'error_message' => null,
            ])->save();
            $this->evidence($item, 'reviewed', $this->details->reviewedEvidence($lines));

            return $item;
        });
    }

    public function retry(User $user, string $id): InvoiceStationItem
    {
        return DB::transaction(function () use ($user, $id): InvoiceStationItem {
            $item = $this->editable($user, $id);
            $item->forceFill([
                ...$this->details->aggregate([]), 'category' => null, 'expense_type' => null, 'manual_items' => null, 'is_manually_edited' => false,
                'manually_edited_at' => null, 'revision' => $item->revision + 1, 'recognition_status' => 'queued',
                'recognition_result' => null, 'issues' => $this->details->warnings($item, []), 'error_message' => null,
            ])->save();
            $this->evidence($item, 'queued', null);
            if ($item->mime === 'application/pdf') {
                RecognizeStationInvoiceGroup::dispatch([$item->id], $item->revision)->afterCommit();
            } else {
                RecognizeStationInvoice::dispatch($item->id, $item->revision)->afterCommit();
            }

            return $item;
        });
    }

    public function delete(User $user, string $id): void
    {
        DB::transaction(function () use ($user, $id): void {
            $item = InvoiceStationItem::where('user_id', $user->id)->lockForUpdate()->findOrFail($id);
            abort_unless($item->reimbursement_status === 'available' && $item->recognition_status !== 'uploading', 409);
            $item->delete();
        });
    }

    private function evidence(InvoiceStationItem $item, string $status, ?array $result): void
    {
        ReimbursementUpload::where('user_id', $item->user_id)->whereNull('reimbursement_id')
            ->lockForUpdate()->findOrFail($item->upload_id)->forceFill(['evidence_status' => $status, 'evidence_result' => $result])->save();
    }

    public function recordRecognition(InvoiceStationItem $item, array $result, bool $onlyStale = false): void
    {
        DB::transaction(function () use ($item, $result, $onlyStale): void {
            User::whereKey($item->user_id)->lockForUpdate()->firstOrFail();
            $locked = InvoiceStationItem::where('revision', $item->revision)->whereIn('recognition_status', ['queued', 'processing'])
                ->when($onlyStale, fn (Builder $q) => $q->where('recognition_status', 'processing')->where('updated_at', '<', now()->subMinutes(20)))
                ->lockForUpdate()->find($item->id);
            if (! $locked) {
                return;
            }
            if (count($result['items'] ?? []) > ReimbursementBatchService::MAX_FILE_ITEMS) {
                throw new \UnexpectedValueException('单个文件最多识别 100 项费用。');
            }
            if ($result['status'] === 'processing') {
                $locked->forceFill(['recognition_status' => 'processing', 'recognition_result' => $result])->save();
                $this->evidence($locked, 'processing', $result);
                RecognizeStationInvoice::dispatch($locked->id, $locked->revision)->delay(now()->addSecond())->afterCommit();

                return;
            }
            $lines = $this->details->recognizedLines($result);
            $issues = array_map(fn (array $issue): string => '第 '.$issue['page'].' 页：'.$issue['message'], $result['issues'] ?? []);
            $status = match (true) {
                $result['status'] === 'failed' => 'failed',
                ! $lines || $issues || $result['status'] === 'attention' || collect($lines)->contains('amount', null) => 'attention',
                default => 'recognized',
            };
            if ($status === 'attention' && ! $issues) {
                $issues[] = '请对照原件补录费用。';
                $result['issues'][] = ['page' => 1, 'message' => $issues[0]];
            }
            $result['status'] = $status === 'recognized' ? 'completed' : $status;
            foreach ($lines as $index => $line) {
                $result['items'][$index]['category'] = $line['category'];
            }
            $locked->forceFill([
                ...$this->details->aggregate($lines), 'recognition_status' => $status, 'recognition_result' => $result,
                'issues' => array_values(array_unique([...$issues, ...$this->details->warnings($locked, $lines)])),
                'error_message' => $result['error_message'] ?? null,
            ])->save();
            $this->evidence($locked, $result['status'], $result);
        });
    }

    public function fail(InvoiceStationItem $item, string $message, bool $onlyStale = false): void
    {
        $this->recordRecognition($item, [
            'status' => 'failed', 'items' => [], 'issues' => [['page' => 1, 'message' => $message]], 'error_message' => $message,
        ], $onlyStale);
    }
}
