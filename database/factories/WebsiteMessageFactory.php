<?php

namespace Database\Factories;

use App\Models\WebsiteInquiry;
use App\Models\WebsiteMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<WebsiteMessage> */
class WebsiteMessageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'website_inquiry_id' => WebsiteInquiry::factory(), 'request_id' => fake()->uuid(),
            'sender' => 'visitor', 'body' => 'Please confirm the drawing list.', 'delivery' => 'online',
        ];
    }
}
