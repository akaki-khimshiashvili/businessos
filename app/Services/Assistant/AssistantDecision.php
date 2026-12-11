<?php

namespace App\Services\Assistant;

use App\Enums\HandoffReason;

/**
 * What the assistant does with a buyer's latest message: answer it, hand the chat to a person, or both
 * (it can answer what it knows and still pass the chat on).
 */
final readonly class AssistantDecision
{
    /**
     * @param  string|null  $tag  What the reply is for (e.g. "which_item"), remembered on the message so it is not asked twice
     * @param  array{phone: string|null, city: string|null, address: string|null, items: list<array{productId: int, name: string, size: string|null, color: string|null, quantity: int}>, delivery: string|null, payment: string|null}|null  $order  The order as the assistant understood it; replaces what the chat analyzer guessed
     * @param  list<int>  $photos  Ids of the products whose photo is sent to the buyer after the reply
     * @param  string|null  $language  The app locale ('ka' or 'en') of the buyer's latest message when the assistant could tell it; the app's own lines follow it
     */
    public function __construct(public ?string $reply, public ?HandoffReason $handoff = null, public ?string $tag = null, public ?array $order = null, public array $photos = [], public ?string $language = null) {}

    public static function answer(string $reply): self
    {
        return new self($reply);
    }

    public static function handOff(HandoffReason $reason, ?string $reply = null): self
    {
        return new self($reply, $reason);
    }
}
