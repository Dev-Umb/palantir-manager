<?php

namespace Database\Factories;

use App\Models\WebsiteMailbox;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<WebsiteMailbox> */
class WebsiteMailboxFactory extends Factory
{
    public function definition(): array
    {
        return [
            'address' => WebsiteMailbox::ADDRESS, 'password' => bin2hex(random_bytes(18)),
        ];
    }
}
