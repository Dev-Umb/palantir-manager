<?php

namespace Database\Seeders;

use App\Actions\ReimbursementVoucherPdfs;
use App\Models\ReimbursementVersion;
use App\Models\ReimbursementVoucherPdf;
use Illuminate\Database\Seeder;

class ReimbursementVoucherPdfSeeder extends Seeder
{
    public const PREFIX = '报销审批演示 · ';

    public function run(ReimbursementVoucherPdfs $pdfs): void
    {
        if (! app()->environment('local', 'testing') || config('services.business_files.disk') !== 'local') {
            return;
        }

        ReimbursementVersion::where('title', 'like', self::PREFIX.'%')
            ->whereNotIn('id', ReimbursementVoucherPdf::select('version_id'))
            ->eachById($pdfs->enqueue(...));
    }
}
