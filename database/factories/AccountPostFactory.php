<?php

namespace Database\Factories;

use App\Models\AccountPost;
use App\Models\ChannelConnection;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AccountPost>
 */
class AccountPostFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $shortcode = fake()->unique()->regexify('[A-Za-z0-9]{11}');

        return [
            'shop_id' => Shop::factory(),
            'channel_connection_id' => ChannelConnection::factory(),
            'external_id' => fake()->unique()->numerify('179############'),
            'shortcode' => $shortcode,
            'permalink' => "https://www.instagram.com/p/{$shortcode}/",
            'caption' => 'ახალი კოლექცია ✨',
            'published_at' => now()->subDays(3),
        ];
    }
}
