<?php

namespace Database\Seeders;

use App\Models\WebsiteMailbox;
use Illuminate\Database\Seeder;

class WebsiteMailboxSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('testing')) {
            if (! WebsiteMailbox::sales()) {
                WebsiteMailbox::factory()->create();
            }
        }
    }
}
