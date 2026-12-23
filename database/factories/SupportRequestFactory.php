<?php

namespace Database\Factories;

use App\Enums\Support\SupportCategory;
use App\Enums\Support\SupportStatus;
use App\Models\Shop;
use App\Models\SupportRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SupportRequest>
 */
class SupportRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'category' => fake()->randomElement(SupportCategory::choices()),
            'subject' => fake()->sentence(5),
            'message' => fake()->paragraph(),
            'status' => SupportStatus::New,
        ];
    }

    public function category(SupportCategory $category): static
    {
        return $this->state(fn (): array => ['category' => $category]);
    }
}
