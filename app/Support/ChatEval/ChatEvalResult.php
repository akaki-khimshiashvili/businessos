<?php

namespace App\Support\ChatEval;

use Carbon\CarbonImmutable;

/**
 * What one scenario run produced: every buyer message with the AI's replies, the appointments and orders the chat
 * made, and how the conversation ended. The checks of a scenario read only this.
 *
 * Appointment rows are plain arrays in the business's own clock: id, doctor, doctor_id, service, minutes, date,
 * time, end, weekday (1 Monday ... 7 Sunday), day (days from the frozen today), name, phone, status.
 */
final class ChatEvalResult
{
    /**
     * @param  list<array{buyer: string, replies: list<string>}>  $turns
     * @param  list<array<string, mixed>>  $appointments  This chat's appointments, cancelled ones included
     * @param  list<array<string, mixed>>  $allAppointments  Everything in the business, seeded rows included
     * @param  list<array<string, mixed>>  $orders  Orders made from this chat: number, status, items (names with sizes)
     * @param  list<string>  $errors  Exceptions thrown while the messages went through
     * @param  list<string>  $names  The business's, services', specialists' and products' own names (they may stay English)
     * @param  array<string, mixed>|null  $orderDraft  The order the assistant handed to the team (the chat's extracted data: phone, city, address, items)
     */
    public function __construct(
        public array $turns,
        public array $appointments,
        public array $allAppointments,
        public array $orders,
        public ?string $handler,
        public ?string $handoffReason,
        public CarbonImmutable $now,
        public array $errors = [],
        public array $names = [],
        public ?array $orderDraft = null,
    ) {}

    /**
     * Every AI reply of the chat, in order.
     *
     * @return list<string>
     */
    public function replies(): array
    {
        return array_merge(...array_map(fn (array $turn): array => $turn['replies'], $this->turns)) ?: [];
    }

    public function replyCount(): int
    {
        return count($this->replies());
    }

    public function handedOff(): bool
    {
        return $this->handoffReason !== null;
    }
}
