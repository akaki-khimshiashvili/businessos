<?php

namespace Database\Factories;

use App\Models\ChannelConnection;
use App\Models\PostProductScan;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PostProductScan>
 */
class PostProductScanFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'user_id' => null,
            'channel_connection_id' => ChannelConnection::factory(),
            'status' => PostProductScan::READING,
            'posts_read' => 0,
            'items' => null,
            'by_ai' => false,
            'error' => null,
        ];
    }

    public function ready(): static
    {
        return $this->state(['status' => PostProductScan::READY]);
    }
}
