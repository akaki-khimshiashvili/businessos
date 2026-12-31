<?php

namespace App\Services\Assistant;

use App\Enums\HandoffReason;
use App\Enums\LeadLevel;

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
     * @param  array{level: LeadLevel, reason: string|null, signals?: list<string>|null}|null  $lead  How interested the buyer is, as the assistant read the chat (see LeadScoring); null when it did not say
     * @param  bool  $morePhotos  The buyer wants further photos of those products: the ones not sent yet go (see PhotosToSend)
     * @param  bool  $teamTold  The reply already tells the buyer the team has been informed: the usual handover line is not added
     */
    public function __construct(public ?string $reply, public ?HandoffReason $handoff = null, public ?string $tag = null, public ?array $order = null, public array $photos = [], public ?string $language = null, public ?array $lead = null, public bool $teamTold = false, public bool $morePhotos = false) {}

    /**
     * @param  array{level: LeadLevel, reason: string|null, signals?: list<string>|null}|null  $lead
     */
    public function withLead(?array $lead): self
    {
        return $lead === null ? $this : new self($this->reply, $this->handoff, $this->tag, $this->order, $this->photos, $this->language, $lead, $this->teamTold, $this->morePhotos);
    }

    /**
     * The same decision without the handover.
     */
    public function withoutHandoff(): self
    {
        return new self($this->reply, null, $this->tag, $this->order, $this->photos, $this->language, $this->lead, $this->teamTold, $this->morePhotos);
    }

    public static function answer(string $reply): self
    {
        return new self($reply);
    }

    public static function handOff(HandoffReason $reason, ?string $reply = null): self
    {
        return new self($reply, $reason);
    }
}
