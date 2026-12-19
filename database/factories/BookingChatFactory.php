<?php

namespace Database\Factories;

use App\Models\Appointment;
use App\Models\BookingChat;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BookingChat>
 */
class BookingChatFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'appointment_id' => Appointment::factory(),
            'shop_id' => fn (array $attributes): int => Appointment::withoutGlobalScopes()->findOrFail($attributes['appointment_id'])->shop_id,
            'channel' => 'instagram',
            'contact_name' => 'მარიამ ლომიძე',
            'messages' => [
                ['fromShop' => false, 'text' => 'გამარჯობა, მინდა ჩაწერა', 'at' => null, 'byAssistant' => false],
                ['fromShop' => true, 'text' => 'გამარჯობა! ხვალ 10:00 თავისუფალია.', 'at' => null, 'byAssistant' => true],
            ],
        ];
    }
}
