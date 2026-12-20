<?php

namespace App\Actions;

use App\Jobs\BuildDraftVoucherPdf;
use App\Models\ReimbursementDraft;
use App\Models\ReimbursementDraftVoucherPdf;
use App\Models\ReimbursementUpload;
use App\Models\StoredAttachment;
use App\Models\User;
use App\Support\ReimbursementEvidenceSources;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class ReimbursementDraftVoucherPdfs
{
    public function __construct(
        private ReimbursementDraftService $drafts,
        private ReimbursementEvidenceSources $sources,
        private ReimbursementVoucherPdfs $vouchers,
    ) {}

    /** @return list<array<string,mixed>> */
    public function prepare(User $actor, string $id, int $revision, bool $retryFailed = false): array
    {
        return DB::transaction(function () use ($actor, $id, $revision, $retryFailed): array {
            $draft = ReimbursementDraft::lockForUpdate()->findOrFail($id);
            $this->authorize($actor, $draft, $revision);
            $groups = $this->groups($draft);
            $existing = ReimbursementDraftVoucherPdf::where('draft_id', $id)->lockForUpdate()->get()->keyBy('category');
            foreach ($existing as $category => $pdf) {
                if (! isset($groups[$category])
                    || $pdf->fingerprint !== $groups[$category]['fingerprint']
                    || ($pdf->status === 'ready' && ! $pdf->isAvailable())
                    || ($pdf->status === 'failed' && $retryFailed)) {
                    $pdf->discard();
                    $existing->forget($category);
                }
            }

            $result = [];
            foreach ($groups as $category => $group) {
                $data = ['category' => $category, 'rows' => $group['rows'], 'original_count' => $group['count']];
                if (! $group['originals']) {
                    $result[] = $data + ['status' => 'failed'];

                    continue;
                }
                $pdf = $existing->get($category) ?? $this->enqueue($draft, $category, $group['fingerprint']);
                $data['status'] = $pdf->status;
                if ($pdf->isAvailable()) {
                    $url = route('reimbursements.drafts.voucher-pdfs.file', [$draft, $pdf, 'revision' => $revision], false);
                    $data += [
                        'expires_in' => max(1, $pdf->updated_at->addHours(ReimbursementDraftVoucherPdf::LIFETIME_HOURS)->timestamp - now()->timestamp),
                        'name' => $pdf->filename(), 'page_count' => $pdf->page_count, 'size' => $pdf->size,
                        'preview_url' => $url.'&inline=1', 'download_url' => $url,
                    ];
                }
                $result[] = $data;
            }

            return $result;
        });
    }

    public function file(User $actor, ReimbursementDraft $draft, int $revision, string $id): ReimbursementDraftVoucherPdf
    {
        $this->authorize($actor, $draft, $revision);
        $pdf = ReimbursementDraftVoucherPdf::where('draft_id', $draft->id)->findOrFail($id);
        abort_unless($pdf->isAvailable() && $this->matchingFiles($draft, $pdf), 404);

        return $pdf;
    }

    /** @return list<StoredAttachment> */
    public function workerFiles(ReimbursementDraftVoucherPdf $pdf, bool $lock = false): array
    {
        $draft = ReimbursementDraft::when($lock, fn ($query) => $query->lockForUpdate())->find($pdf->draft_id);
        if (! $draft || ! ($actor = User::find($draft->user_id))) {
            return [];
        }
        try {
            $this->authorize($actor, $draft, $draft->revision);
        } catch (HttpExceptionInterface|ModelNotFoundException) {
            return [];
        }

        return $this->matchingFiles($draft, $pdf);
    }

    private function authorize(User $actor, ReimbursementDraft $draft, int $revision): void
    {
        $this->drafts->authorize($actor, $draft);
        abort_if($actor->isCashier() || ! $actor->canDo('reimbursements.submit'), 403);
        abort_if($draft->version_id !== null || $draft->revision !== $revision, 409, '草稿已更新或提交，请重新打开。');
        $this->drafts->checkSource($actor, $draft->payload);
    }

    /** @return list<StoredAttachment> */
    private function matchingFiles(ReimbursementDraft $draft, ReimbursementDraftVoucherPdf $pdf): array
    {
        $group = $this->groups($draft)[$pdf->category] ?? null;

        return $group && $pdf->fingerprint === $group['fingerprint'] ? $group['originals'] : [];
    }

    /** @return array<string,array{rows:list<int>, count:int, originals:list<StoredAttachment>, fingerprint:string}> */
    private function groups(ReimbursementDraft $draft): array
    {
        $parent = $draft->payload['reimbursement_id'] ?? null;
        $uploads = ReimbursementUpload::where('user_id', $draft->user_id)->whereKey($draft->attachmentIds())
            ->where(function ($query) use ($draft, $parent): void {
                $query->where(fn ($q) => $q->whereNull('reimbursement_id')->where('draft_id', $draft->id));
                if ($parent) {
                    $query->orWhere('reimbursement_id', $parent);
                }
            })->get()->keyBy('id');
        $stored = StoredAttachment::whereKey($uploads->pluck('stored_attachment_id')->all())
            ->where('status', StoredAttachment::STATUS_ATTACHED)->get()->keyBy('id');
        $items = $this->sources->withRecognizedItems($draft->payload['items'], $uploads);
        $groups = $this->vouchers->groups($items);
        $result = [];
        foreach (config('reimbursements.categories') as $category) {
            if (! isset($groups[$category])) {
                continue;
            }
            $group = $groups[$category];
            $originals = $identity = [];
            foreach (array_keys($group['files']) as $id) {
                $file = $stored->get($uploads->get($id)?->stored_attachment_id);
                $identity[] = [$id, $file?->id, $file?->sha256, $file?->size, $file?->mime_type];
                if ($file) {
                    $originals[] = $file;
                }
            }
            $count = count($group['files']);
            $result[$category] = [
                'rows' => $group['rows'], 'count' => $count,
                'originals' => count($originals) === $count ? $originals : [],
                'fingerprint' => hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR)),
            ];
        }

        return $result;
    }

    private function enqueue(ReimbursementDraft $draft, string $category, string $fingerprint): ReimbursementDraftVoucherPdf
    {
        $pdf = ReimbursementDraftVoucherPdf::create([
            'draft_id' => $draft->id, 'category' => $category, 'fingerprint' => $fingerprint,
        ]);
        DB::afterCommit(static function () use ($pdf): void {
            try {
                BuildDraftVoucherPdf::dispatch($pdf->id);
            } catch (Throwable $error) {
                report($error);
            }
        });

        return $pdf;
    }
}
