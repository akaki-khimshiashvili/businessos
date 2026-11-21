<?php

namespace Database\Factories;

use App\Enums\ExpenseCategory;
use App\Enums\ExpenseFrequency;
use App\Models\RecurringExpense;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RecurringExpense>
 */
class RecurringExpenseFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'name' => 'ოფისის ქირა',
            'category' => ExpenseCategory::Rent,
            'amount' => 60000,
            'frequency' => ExpenseFrequency::Monthly,
            'starts_on' => now()->startOfMonth()->toDateString(),
            'next_due_on' => now()->startOfMonth()->addMonth()->toDateString(),
            'ends_on' => null,
            'is_active' => true,
        ];
    }
}
