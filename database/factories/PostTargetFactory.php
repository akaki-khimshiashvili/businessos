<?php

namespace Database\Factories;

use App\Enums\ChannelProvider;
use App\Models\Post;
use App\Models\PostTarget;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PostTarget>
 */
class PostTargetFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'post_id' => Post::factory(),
            'channel_connection_id' => null,
            'provider' => ChannelProvider::Instagram,
            'account_name' => '@ninos.boutique',
            'status' => PostTarget::PENDING,
        ];
    }
}
