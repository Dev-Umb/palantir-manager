<?php

namespace Database\Factories;

use App\Models\InvoiceStationItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<InvoiceStationItem> */
class InvoiceStationItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'id' => (string) Str::uuid(), 'user_id' => User::factory(), 'original_name' => '发票.pdf',
            'disk' => 'local', 'object_key' => fn (array $values): string => 'invoice-station/'.$values['user_id'].'/'.$values['id'],
            'size' => 100, 'mime' => 'application/pdf',
        ];
    }
}
