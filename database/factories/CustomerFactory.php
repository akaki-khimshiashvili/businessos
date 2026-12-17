<?php

namespace Database\Factories;

use App\Enums\CustomerStage;
use App\Enums\LeadLevel;
use App\Enums\OrderChannel;
use App\Models\Customer;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Customer>
 */
class CustomerFactory extends Factory
{
    private const FIRST_NAMES = ['ნინო', 'მარიამ', 'ანა', 'თამარ', 'ელენე', 'ნათია', 'სალომე', 'ქეთევან', 'გიორგი', 'ლევან', 'დავით', 'ნიკა', 'ლუკა', 'თეონა', 'ეკა', 'მაკა'];

    private const LAST_NAMES = ['ბერიძე', 'კაპანაძე', 'გელაშვილი', 'მაისურაძე', 'ლომიძე', 'ჯავახიშვილი', 'ხარაიშვილი', 'წიკლაური', 'ქავთარაძე', 'მამულაშვილი', 'ცერცვაძე', 'ნოზაძე'];

    private const STREETS = ['ჭავჭავაძის გამზ.', 'რუსთაველის გამზ.', 'პეკინის ქ.', 'წერეთლის გამზ.', 'ვაჟა-ფშაველას გამზ.', 'გორგასლის ქ.', 'აღმაშენებლის გამზ.', 'ყაზბეგის გამზ.', 'ნინოშვილის ქ.', 'ბარათაშვილის ქ.'];

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'name' => fake()->randomElement(self::FIRST_NAMES).' '.fake()->randomElement(self::LAST_NAMES),
            'phone' => '+9955'.fake()->unique()->numerify('########'),
            'instagram_handle' => fake()->optional(0.6)->userName(),
            'facebook_id' => null,
            'city' => fake()->randomElement(['თბილისი', 'თბილისი', 'თბილისი', 'ბათუმი', 'ქუთაისი', 'რუსთავი', 'ზუგდიდი', 'გორი']),
            'address' => fake()->optional(0.8)->passthrough(
                fake()->randomElement(self::STREETS).' '.fake()->numberBetween(1, 120).(fake()->boolean(40) ? ', ბ. '.fake()->numberBetween(1, 90) : ''),
            ),
            'notes' => null,
        ];
    }

    /**
     * Wrote to the shop but has not bought yet.
     */
    public function lead(): static
    {
        return $this->state(fn (): array => [
            'stage' => CustomerStage::Lead,
            'source_channel' => OrderChannel::Instagram,
            'last_contacted_at' => now()->subHours(fake()->numberBetween(1, 72)),
        ]);
    }

    /**
     * A lead ready to buy or book.
     */
    public function hot(?string $reason = null): static
    {
        return $this->leadAt(LeadLevel::Hot, $reason);
    }

    /**
     * A lead still considering.
     */
    public function warm(?string $reason = null): static
    {
        return $this->leadAt(LeadLevel::Warm, $reason);
    }

    private function leadAt(LeadLevel $level, ?string $reason): static
    {
        return $this->lead()->state(fn (): array => ['lead_updated_at' => now()])->afterMaking(function (Customer $customer) use ($level, $reason): void {
            $customer->forceFill(['lead_level' => $level, 'lead_reason' => $reason]);
        });
    }

    public function risky(int $refusals = 2): static
    {
        return $this->afterMaking(function (Customer $customer) use ($refusals): void {
            $customer->refused_count = $refusals;
        });
    }
}
