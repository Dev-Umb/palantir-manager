<?php

namespace App\Console\Commands;

use App\Actions\ReimbursementVoucherPdfs;
use App\Models\ReimbursementVersion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillRejectedReimbursementVouchers extends Command
{
    protected $signature = 'reimbursements:backfill-rejected-vouchers {--apply : Queue missing category PDFs}';

    protected $description = 'Preview or enqueue missing voucher PDFs for rejected reimbursement versions';

    public function handle(ReimbursementVoucherPdfs $pdfs): int
    {
        $apply = (bool) $this->option('apply');
        $total = $affected = $missing = 0;
        $rejected = ReimbursementVersion::where('status', 'rejected');
        foreach ($rejected->lazyById(50) as $version) {
            $total++;
            $count = $apply
                ? DB::transaction(function () use ($pdfs, $version): int {
                    $current = ReimbursementVersion::where('status', 'rejected')->lockForUpdate()->find($version->id);

                    return $current ? $pdfs->enqueue($current) : 0;
                })
                : count($pdfs->missingGroups($version));
            if ($count > 0) {
                $affected++;
                $missing += $count;
            }
        }

        $this->info(sprintf('%s rejected=%d affected=%d missing=%d', $apply ? 'applied' : 'dry-run', $total, $affected, $missing));

        return self::SUCCESS;
    }
}
