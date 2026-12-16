<?php

namespace Database\Factories;

use App\Models\WebsiteInquiry;
use App\Support\WebsiteInbox;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<WebsiteInquiry> */
class WebsiteInquiryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'reference' => WebsiteInbox::reference(), 'channel' => 'chat', 'visitor_hash' => hash('sha256', random_bytes(32)),
            'contact' => ['name' => fake()->firstName(), 'email' => fake()->safeEmail()],
            'subject' => 'Steel formwork enquiry', 'language' => 'en', 'source' => '/products.html',
            'expires_at' => now()->addDays(14), 'last_activity_at' => now(),
        ];
    }
}
