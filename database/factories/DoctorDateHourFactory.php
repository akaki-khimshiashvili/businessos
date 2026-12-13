<?php

namespace Database\Factories;

use App\Models\Doctor;
use App\Models\DoctorDateHour;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DoctorDateHour>
 */
class DoctorDateHourFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'doctor_id' => Doctor::factory(),
            'date' => now()->toDateString(),
            'starts_at' => '10:00',
            'ends_at' => '18:00',
        ];
    }
}
