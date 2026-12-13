<?php

namespace Database\Factories;

use App\Models\Doctor;
use App\Models\DoctorHour;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DoctorHour>
 */
class DoctorHourFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'doctor_id' => Doctor::factory(),
            'weekday' => 1,
            'starts_at' => '10:00',
            'ends_at' => '18:00',
        ];
    }
}
