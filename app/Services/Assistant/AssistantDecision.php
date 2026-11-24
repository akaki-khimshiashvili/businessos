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
     */
    public function __construct(public ?string $reply, public ?HandoffReason $handoff = null, public ?string $tag = null) {}

    public static function answer(string $reply): self
    {
        return new self($reply);
    }

    public static function handOff(HandoffReason $reason, ?string $reply = null): self
    {
        return new self($reply, $reason);
    }
}
