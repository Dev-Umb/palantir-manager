<?php

namespace Database\Factories;

use App\Models\ReimbursementVersion;
use App\Models\ReimbursementVoucherPdf;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ReimbursementVoucherPdf> */
class ReimbursementVoucherPdfFactory extends Factory
{
    public function definition(): array
    {
        return [
            'version_id' => ReimbursementVersion::factory(),
            'category' => '加油费', 'item_indexes' => [0], 'original_count' => 1,
        ];
    }
}
