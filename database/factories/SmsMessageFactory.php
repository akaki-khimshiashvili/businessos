<?php

namespace Database\Factories;

use App\Models\Appointment;
use App\Models\SmsMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SmsMessage>
 */
class SmsMessageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'appointment_id' => Appointment::factory(),
            'shop_id' => fn (array $attributes): int => Appointment::withoutGlobalScopes()->findOrFail($attributes['appointment_id'])->shop_id,
            'kind' => 'confirmed',
            'phone' => '995555123456',
            'text' => 'Smile Clinic: ჩაწერა დადასტურებულია 23 დეკ. 10:00.',
            'length' => 52,
            'segments' => 1,
            'status' => 'sent',
            'provider_id' => fake()->uuid(),
            'sent_at' => now(),
        ];
    }
}
