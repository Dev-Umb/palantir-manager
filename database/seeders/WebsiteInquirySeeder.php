<?php

namespace Database\Seeders;

use App\Models\WebsiteInquiry;
use App\Models\WebsiteMessage;
use Illuminate\Database\Seeder;

class WebsiteInquirySeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('testing')) {
            WebsiteInquiry::factory()->has(WebsiteMessage::factory(), 'messages')->create();
        }
    }
}
