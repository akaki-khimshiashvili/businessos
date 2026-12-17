<?php

namespace Database\Factories;

use App\Enums\CustomerEventType;
use App\Models\Customer;
use App\Models\CustomerEvent;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerEvent>
 */
class CustomerEventFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'customer_id' => Customer::factory(),
            'type' => CustomerEventType::Joined,
            'occurred_at' => now(),
        ];
    }
}
