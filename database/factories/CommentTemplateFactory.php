<?php

namespace Database\Factories;

use App\Enums\CommentTopic;
use App\Models\CommentTemplate;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CommentTemplate>
 */
class CommentTemplateFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'title' => 'ფასი',
            'topic' => CommentTopic::Price,
            'keywords' => [],
            'body' => '{პროდუქტი} ღირს {ფასი}.',
            'is_enabled' => true,
            'position' => 0,
        ];
    }
}
