<?php

namespace Database\Factories;

use App\Models\SavedReply;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SavedReply>
 */
class SavedReplyFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'title' => 'კვირას დაკეტილია',
            'body' => 'კვირას არ ვმუშაობთ, ორშაბათს გიპასუხებთ 😊',
        ];
    }
}
