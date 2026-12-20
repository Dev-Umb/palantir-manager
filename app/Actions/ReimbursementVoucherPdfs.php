<?php

namespace App\Actions;

use App\Jobs\BuildReimbursementVoucherPdf;
use App\Models\ReimbursementVersion;
use App\Models\ReimbursementVoucherPdf;
use App\Support\ReimbursementEvidenceSources;
use App\Support\ReimbursementExpenseCategory;
use Illuminate\Support\Facades\DB;
use Throwable;

class ReimbursementVoucherPdfs
{
    public function __construct(private ReimbursementExpenseCategory $categories, private ReimbursementEvidenceSources $sources) {}

    /**
     * @param  list<array<string,mixed>>  $items
     * @return array<string,array{rows:list<int>,files:array<string,true>}>
     */
    public function groups(array $items): array
    {
        $groups = [];
        foreach ($items as $index => $item) {
            $category = $this->categories->resolve($item);
            $groups[$category]['rows'][] = $index;
            foreach ($item['attachments'] as $file) {
                $groups[$category]['files'][is_array($file) ? $file['id'] : $file] = true;
            }
        }

        return array_filter($groups, static fn (array $group): bool => ! empty($group['files']));
    }

    /** @return array<string,array{rows:list<int>,files:array<string,true>}> */
    public function missingGroups(ReimbursementVersion $version): array
    {
        $groups = $this->groups($this->sources->withRecognizedExpenses($version));
        $existing = ReimbursementVoucherPdf::where('version_id', $version->id)->pluck('category')->all();

        return array_diff_key($groups, array_flip($existing));
    }

    public function enqueue(ReimbursementVersion $version): int
    {
        $created = 0;
        foreach ($this->missingGroups($version) as $category => $group) {
            $pdf = ReimbursementVoucherPdf::firstOrCreate([
                'version_id' => $version->id, 'category' => $category,
            ], [
                'item_indexes' => $group['rows'], 'original_count' => count($group['files']),
            ]);
            if (! $pdf->wasRecentlyCreated) {
                continue;
            }
            $created++;
            DB::afterCommit(static function () use ($pdf): void {
                try {
                    BuildReimbursementVoucherPdf::dispatch($pdf->id);
                } catch (Throwable $error) {
                    // The committed pending row is recovered by reimbursements:reconcile-batches.
                    report($error);
                }
            });
        }

        return $created;
    }

    /** @return list<array{category:string, rows:list<int>, original_count:int, status:string, page_count?:int, name?:string, size?:int, preview_url?:string, download_url?:string}> */
    public function present(ReimbursementVersion $version): array
    {
        return ReimbursementVoucherPdf::where('version_id', $version->id)
            ->with('storedAttachment:id,size,mime_type,status')->orderBy('id')->get()
            ->map(function (ReimbursementVoucherPdf $pdf) use ($version): array {
                $data = [
                    'category' => $pdf->category, 'rows' => $pdf->item_indexes,
                    'original_count' => $pdf->original_count, 'status' => $pdf->status,
                ];
                if (! $pdf->hasCompletePdf()) {
                    if ($pdf->status === 'ready') {
                        $data['status'] = 'failed';
                    }

                    return $data;
                }
                $url = route('reimbursements.voucher-pdfs.file', [$version, $pdf], false);

                return $data + [
                    'page_count' => $pdf->page_count, 'name' => $pdf->filename($version),
                    'size' => (int) $pdf->storedAttachment->size, 'preview_url' => $url.'?inline=1', 'download_url' => $url,
                ];
            })->all();
    }
}
