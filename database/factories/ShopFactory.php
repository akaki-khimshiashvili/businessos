<?php

namespace Database\Factories;

use App\Enums\AppointmentKind;
use App\Enums\BusinessType;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Shop>
 */
class ShopFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'phone' => '+9955'.fake()->numerify('########'),
            'address' => fake()->streetAddress(),
            'city' => fake()->randomElement(['თბილისი', 'ბათუმი', 'ქუთაისი', 'რუსთავი']),
            'settings' => [],
        ];
    }

    public function responder(): static
    {
        return $this->state(['business_type' => BusinessType::Responder]);
    }

    public function clinic(): static
    {
        return $this->state(['business_type' => BusinessType::Clinic]);
    }

    public function appointments(AppointmentKind $kind = AppointmentKind::Barbershop): static
    {
        return $this->state(fn (array $attributes): array => [
            'business_type' => BusinessType::Appointments,
            'settings' => [...($attributes['settings'] ?? []), 'appointment_kind' => $kind->value],
        ]);
    }
}
