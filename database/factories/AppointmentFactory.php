<?php

namespace Database\Factories;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<Appointment>
 */
class AppointmentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $start = now()->addDay()->setTime(10, 0);

        return [
            'shop_id' => Shop::factory()->clinic(),
            'doctor_id' => Doctor::factory(),
            'patient_name' => 'მარიამ ლომიძე',
            'patient_phone' => '+9955'.fake()->numerify('########'),
            'starts_at' => $start,
            'ends_at' => $start->copy()->addMinutes(30),
            'status' => AppointmentStatus::Confirmed,
            'source' => AppointmentSource::Staff,
        ];
    }

    /**
     * A website booking waiting for its code (the code is 123456).
     */
    public function awaitingVerification(int $minutes = 5): static
    {
        return $this->state(fn (): array => [
            'status' => AppointmentStatus::Pending,
            'source' => AppointmentSource::Online,
            'verification_code_hash' => Hash::make('123456'),
            'verification_expires_at' => now()->addMinutes($minutes),
            'verification_sent_at' => now(),
        ]);
    }
}
