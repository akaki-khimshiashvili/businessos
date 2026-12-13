<?php

namespace Database\Factories;

use App\Models\KnowledgeEntry;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KnowledgeEntry>
 */
class KnowledgeEntryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory()->clinic(),
            'title' => 'პარკინგი',
            'body' => 'კლინიკის ეზოში უფასო პარკინგია.',
        ];
    }
}
