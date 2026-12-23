<?php

namespace App\Services\Booking;

use App\Models\Appointment;
use App\Models\BookingChat;
use App\Models\ChatConversation;

/**
 * Keeps the words of the chat a visit was booked in, next to the visit. Photos and voice messages are not kept.
 */
class BookingChatKeeper
{
    private const MAX_MESSAGES = 200;

    /**
     * Saves or refreshes the visit's chat. Does nothing for a visit that was not booked from a chat.
     */
    public function keep(Appointment $appointment): ?BookingChat
    {
        if ($appointment->chat_conversation_id === null) {
            return null;
        }

        $conversation = ChatConversation::query()->find($appointment->chat_conversation_id);

        // Deleted, or its messages were (chats are kept for a few days): what was saved with the visit stays.
        if ($conversation === null || $conversation->words_deleted_at !== null) {
            return BookingChat::query()->where('appointment_id', $appointment->id)->first();
        }

        return BookingChat::query()->updateOrCreate(
            ['appointment_id' => $appointment->id],
            [
                'shop_id' => $appointment->shop_id,
                'chat_conversation_id' => $conversation->id,
                'channel' => $conversation->channel->value,
                'contact_name' => $conversation->buyer_name,
                'messages' => $this->words($conversation),
            ],
        );
    }

    /**
     * @return list<array{fromShop: bool, text: string, at: string|null, byAssistant: bool}>
     */
    private function words(ChatConversation $conversation): array
    {
        return collect($conversation->messages)
            ->filter(fn (array $message): bool => trim((string) ($message['text'] ?? '')) !== '' && empty($message['comment']))
            ->map(fn (array $message): array => [
                'fromShop' => (bool) $message['fromShop'],
                'text' => (string) $message['text'],
                'at' => $message['at'] ?? $message['time'] ?? null,
                'byAssistant' => (bool) ($message['byAssistant'] ?? false),
            ])
            ->slice(-self::MAX_MESSAGES)
            ->values()
            ->all();
    }
}
