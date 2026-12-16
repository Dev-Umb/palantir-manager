<?php

namespace Database\Seeders;

use App\Models\WebsiteMessage;
use Illuminate\Database\Seeder;

class WebsiteMessageSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('testing')) {
            WebsiteMessage::factory()->create();
        }
    }
}
