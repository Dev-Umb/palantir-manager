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

    public function enqueue(ReimbursementVersion $version): void
    {
        $groups = [];
        foreach ($this->sources->withRecognizedExpenses($version) as $index => $item) {
            $category = $this->categories->resolve($item);
            $groups[$category]['rows'][] = $index;
            foreach ($item['attachments'] as $file) {
                $groups[$category]['files'][$file['id']] = true;
            }
        }

        foreach ($groups as $category => $group) {
            if (empty($group['files'])) {
                continue;
            }
            $pdf = ReimbursementVoucherPdf::create([
                'version_id' => $version->id, 'category' => $category,
                'item_indexes' => $group['rows'], 'original_count' => count($group['files']),
            ]);
            DB::afterCommit(static function () use ($pdf): void {
                try {
                    BuildReimbursementVoucherPdf::dispatch($pdf->id);
                } catch (Throwable $error) {
                    // The committed pending row is recovered by reimbursements:reconcile-batches.
                    report($error);
                }
            });
        }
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
