<?php

namespace Database\Factories;

use App\Enums\WebsiteTemplate;
use App\Models\Shop;
use App\Models\ShopWebsite;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ShopWebsite>
 */
class ShopWebsiteFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'subdomain' => fake()->unique()->slug(2),
            'template' => WebsiteTemplate::Atelier,
            'settings' => ['tagline' => 'Dresses and more, delivered across Georgia'],
            'status' => ShopWebsite::DRAFT,
            'host' => 'local',
            'host_site_id' => null,
            'url' => null,
            'error' => null,
            'published_at' => null,
            'published_by' => null,
        ];
    }

    /**
     * Published and visible to buyers.
     */
    public function live(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => ShopWebsite::LIVE,
            'published_at' => now(),
            'url' => 'https://'.$attributes['subdomain'].'.netlify.app',
        ]);
    }
}
