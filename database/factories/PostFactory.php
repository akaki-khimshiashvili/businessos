<?php

namespace Database\Factories;

use App\Models\Post;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Post>
 */
class PostFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'product_id' => null,
            'created_by' => null,
            'caption' => "✨ შავი საღამოს კაბა\n📩 შესაკვეთად მოგვწერეთ პირადში!",
            'media' => [['path' => 'posts/test/photo.jpg', 'width' => 1080, 'height' => 1350]],
            'status' => Post::PUBLISHING,
            'scheduled_at' => null,
            'published_at' => null,
        ];
    }
}
