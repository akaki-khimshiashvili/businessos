<?php

namespace Database\Factories;

use App\Enums\PromotionType;
use App\Models\Promotion;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Promotion>
 */
class PromotionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'name' => 'შავი პარასკევი',
            'type' => PromotionType::Percent,
            'settings' => ['percent' => 20],
            'all_products' => true,
            'starts_on' => null,
            'ends_on' => null,
            'is_active' => true,
            'note' => null,
        ];
    }

    /**
     * @param  array<string, int|null>  $settings
     */
    public function ofType(PromotionType $type, array $settings): static
    {
        return $this->state(['type' => $type, 'settings' => $settings]);
    }
}
