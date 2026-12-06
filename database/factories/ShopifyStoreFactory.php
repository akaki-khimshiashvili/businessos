<?php

namespace Database\Factories;

use App\Models\Shop;
use App\Models\ShopifyStore;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ShopifyStore>
 */
class ShopifyStoreFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'domain' => fake()->unique()->lexify('shop-????????').'.myshopify.com',
            'name' => 'Nino Boutique',
            'currency' => 'GEL',
            'access_token' => 'shpat_'.fake()->lexify('????????????'),
            'scopes' => 'read_products,write_products,read_inventory,write_inventory,read_locations,read_orders,write_orders,read_merchant_managed_fulfillment_orders,write_merchant_managed_fulfillment_orders',
            'status' => ShopifyStore::STATUS_ACTIVE,
        ];
    }
}
