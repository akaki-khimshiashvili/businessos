<?php

namespace Database\Factories;

use App\Models\SupportMessage;
use App\Models\SupportRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SupportMessage>
 */
class SupportMessageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'support_request_id' => SupportRequest::factory(),
            'from_admin' => false,
            'body' => fake()->sentence(),
        ];
    }

    public function fromAdmin(): static
    {
        return $this->state(fn (): array => ['from_admin' => true, 'admin_email' => fake()->safeEmail()]);
    }
}
