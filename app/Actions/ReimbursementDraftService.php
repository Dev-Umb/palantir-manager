<?php

namespace App\Actions;

use App\Models\Reimbursement;
use App\Models\ReimbursementBatch;
use App\Models\ReimbursementBatchFile;
use App\Models\ReimbursementDraft;
use App\Models\ReimbursementUpload;
use App\Models\ReimbursementVersion;
use App\Models\StoredAttachment;
use App\Models\User;
use App\Support\ReimbursementEvidenceSources;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReimbursementDraftService
{
    public function __construct(private ReimbursementBatchService $batches, private InvoiceStationDrafts $station) {}

    public function authorize(User $actor, ReimbursementDraft $draft): void
    {
        abort_unless(! $actor->isTimebookOperator() && $actor->id === $draft->user_id, 403);
    }

    public function fromWithdrawal(ReimbursementVersion $version): ReimbursementDraft
    {
        $items = array_map(static fn (array $item): array => [
            ...Arr::only($item, ['description', 'amount', 'invoice_date', 'category', 'kind', 'voucher_label', 'payment_date', 'evidence_source']),
            'attachments' => array_column($item['attachments'], 'id'),
        ], $version->items);

        return ReimbursementDraft::create([
            'id' => (string) Str::uuid(),
            'user_id' => $version->user_id,
            'revision' => 1,
            'payload' => [
                ...$version->only(['title', 'type', 'note', 'reimbursement_id']),
                'expected_version' => $version->number,
                'items' => $items,
                'cc' => array_column($version->cc, 'id'),
            ],
        ]);
    }

    public function withdrawalDraft(ReimbursementVersion $version): ?ReimbursementDraft
    {
        return ReimbursementDraft::where('user_id', $version->user_id)->whereNull('version_id')
            ->where('payload->reimbursement_id', $version->reimbursement_id)
            ->where('payload->expected_version', $version->number)
            ->oldest()->first();
    }

    public function checkSource(User $actor, array $payload): void
    {
        if (! empty($payload['reimbursement_id'])) {
            $parent = Reimbursement::findOrFail($payload['reimbursement_id']);
            abort_unless($parent->user_id === $actor->id, 403);
            abort_unless(ReimbursementVersion::where('reimbursement_id', $parent->id)->where('number', $parent->latest_version)->where('number', $payload['expected_version'])->whereIn('status', ['rejected', 'withdrawn'])->exists(), 409, '此申请已变化，不能继续修改重提。');
        }
    }

    public function save(User $actor, string $id, array $data, bool $create = false): ReimbursementDraft
    {
        return DB::transaction(function () use ($actor, $id, $data, $create): ReimbursementDraft {
            User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $draft = ReimbursementDraft::withTrashed()->lockForUpdate()->find($id);
            if ($draft) {
                $this->authorize($actor, $draft);
                abort_if($draft->trashed(), 409, '草稿已删除，请返回草稿清单。');
                abort_if($draft->version_id !== null, 409, '草稿已提交，请查看报销清单。');
                // Retrying an acknowledged-lost save is safe only for the exact same payload.
                if ($draft->revision === (int) $data['revision'] + 1 && $draft->payload === $data['payload']) {
                    return $draft;
                }
                abort_unless($draft->revision === (int) $data['revision'], 409, '草稿已在其他页面更新，请重新打开草稿，当前输入不会自动覆盖。');
                abort_unless(($draft->payload['reimbursement_id'] ?? null) === ($data['payload']['reimbursement_id'] ?? null) && ($draft->payload['expected_version'] ?? null) === ($data['payload']['expected_version'] ?? null), 409);
            } else {
                abort_unless($create && (int) $data['revision'] === 0, 404);
            }
            $this->checkSource($actor, $data['payload']);
            $ids = collect($data['payload']['items'])->flatMap(fn ($item) => $item['attachments'])->all();
            foreach ($ids as $uploadId) {
                $upload = ReimbursementUpload::find($uploadId);
                if (! $upload || $upload->user_id !== $actor->id || ($upload->draft_id !== null && $upload->draft_id !== $id && $upload->reimbursement_id === null) || ($upload->reimbursement_id !== null && $upload->reimbursement_id !== ($data['payload']['reimbursement_id'] ?? null))) {
                    throw ValidationException::withMessages(['payload.items' => '附件不属于此草稿或已用于其他申请。']);
                }
            }
            $this->station->validateAssignment($ids, $id, $data['payload']['reimbursement_id'] ?? null);
            app(ReimbursementEvidenceSources::class)->validate($data['payload']['items']);
            $draft ??= new ReimbursementDraft(['id' => $id, 'user_id' => $actor->id]);
            $removed = $draft->batch_id && array_diff($draft->attachmentIds(), $ids);
            $draft->fill(['payload' => $data['payload'], 'revision' => $draft->revision + 1])->save();
            if ($draft->batch_id) {
                $this->station->releaseRemoved($draft, $ids);
                if ($removed) {
                    $batch = ReimbursementBatch::findOrFail($draft->batch_id);
                    if ($batch->source !== 'invoice_station' && $batch->status === 'attention') {
                        $this->batches->syncStatus($batch);
                    }
                }
            }
            ReimbursementUpload::whereIn('id', $ids)->whereNull('draft_id')->update(['draft_id' => $id]);

            return $draft;
        });
    }

    public function delete(User $actor, string $id, int $revision): void
    {
        DB::transaction(function () use ($actor, $id, $revision): void {
            User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $draft = ReimbursementDraft::lockForUpdate()->findOrFail($id);
            $this->authorize($actor, $draft);
            abort_if($draft->version_id !== null, 409, '草稿已提交，不能删除。');
            abort_unless($draft->revision === $revision, 409, '草稿已更新，请刷新后再删除。');
            $draft->delete();
            if ($draft->batch_id !== null) {
                $this->station->releaseRemoved($draft);
                $this->batches->syncStatus(ReimbursementBatch::findOrFail($draft->batch_id));
            }
        });
    }

    public function open(ReimbursementDraft $draft): array
    {
        $record = $this->present($draft);
        if ($record['unread']) {
            ReimbursementDraft::withoutTimestamps(fn () => ReimbursementDraft::whereKey($draft->id)
                ->whereNull('version_id')->whereNull('viewed_at')->update(['viewed_at' => now()]));
            $record['unread'] = false;
        }

        return $record;
    }

    public function present(ReimbursementDraft $draft, bool $includeVoucherUrl = true): array
    {
        $payload = $draft->payload;
        $ids = $draft->attachmentIds();
        $batchSource = $draft->batch?->source;
        $stationUploads = $batchSource === 'invoice_station'
            ? $draft->loadMissing('stationItems:id,draft_id,upload_id')->stationItems->pluck('upload_id')->flip()
            : collect();
        $uploads = ReimbursementUpload::whereIn('id', $ids)->get()->keyBy('id');
        $stored = StoredAttachment::whereIn('id', $uploads->pluck('stored_attachment_id'))->get()->keyBy('id');
        foreach ($payload['items'] as &$item) {
            $item['attachments'] = array_map(function ($id) use ($uploads, $stored, $draft, $stationUploads): array {
                $upload = $uploads->get($id);
                $file = $stored->get($upload?->stored_attachment_id);

                return ['from_invoice_station' => $stationUploads->has($id),
                    'evidence_status' => $upload?->evidence_status, 'evidence_result' => $upload?->evidence_result, 'id' => $id, 'name' => $file?->original_name ?? '附件不可用', 'mime' => $file?->mime_type, 'size' => $file?->size, 'url' => route('reimbursements.drafts.file', [$draft->id, $id], false)];
            }, $item['attachments']);
        }

        $manualCount = $draft->batch_id ? collect($payload['items'])->filter(fn ($row) => empty($row['amount'])
            || collect($row['attachments'])->contains(fn ($file) => in_array($file['evidence_status'], ['attention', 'failed'], true)))->count() : 0;

        $batchIssues = $draft->batch_id ? ReimbursementBatchFile::whereIn('upload_id', $ids)->awaitingReview()
            ->get(['name', 'issues'])->flatMap(fn ($file) => collect($file->issues ?? [])->map(fn ($issue) => $file->name.'：'.$issue))->all() : [];
        $batchPendingReview = $draft->batch_id ? ReimbursementBatchFile::where('draft_id', $draft->id)->whereIn('upload_id', $ids)
            ->whereIn('status', ['recognized', 'failed'])->awaitingReview()->count() : 0;

        return [
            ...($includeVoucherUrl ? ['voucher_pdfs_url' => route('reimbursements.drafts.voucher-pdfs.prepare', $draft, false)] : []),
            'batch_source' => $batchSource, 'manual_review_count' => $manualCount, 'unread' => $draft->batch_id !== null && $draft->viewed_at === null, 'batch_issues' => $batchIssues, 'batch_id' => $draft->batch_id, 'batch_pending_review' => $batchPendingReview, 'source_version_id' => empty($payload['reimbursement_id']) ? null : ReimbursementVersion::where('reimbursement_id', $payload['reimbursement_id'])->where('number', $payload['expected_version'])->value('id'), 'id' => $draft->id, 'revision' => $draft->revision, 'payload' => $payload, 'updated_at' => $draft->updated_at->toISOString(), 'url' => route('reimbursements.drafts.show', $draft->id, false)];
    }
}
