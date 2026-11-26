<?php

namespace Database\Factories;

use App\Models\DataDeletionRequest;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<DataDeletionRequest>
 */
class DataDeletionRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'confirmation_code' => Str::upper(Str::random(16)),
            'meta_user_id' => (string) fake()->numerify('##############'),
            'connections_deleted' => 0,
            'completed_at' => now(),
            'created_at' => now(),
        ];
    }
}
