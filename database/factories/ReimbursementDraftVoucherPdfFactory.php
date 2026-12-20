<?php

namespace Database\Factories;

use App\Models\ReimbursementDraft;
use App\Models\ReimbursementDraftVoucherPdf;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<ReimbursementDraftVoucherPdf> */
class ReimbursementDraftVoucherPdfFactory extends Factory
{
    public function definition(): array
    {
        return [
            'draft_id' => fn () => ReimbursementDraft::create([
                'id' => (string) Str::uuid(), 'user_id' => User::factory()->create()->id,
                'revision' => 1, 'payload' => ['items' => [], 'cc' => []],
            ])->id,
            'category' => '加油费', 'fingerprint' => hash('sha256', fake()->uuid()),
        ];
    }
}
