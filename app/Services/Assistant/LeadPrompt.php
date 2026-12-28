<?php

namespace App\Services\Assistant;

use App\Enums\LeadSignal;
use App\Models\Shop;

/**
 * The part of the assistant's instructions and answer that says how interested the person writing is (see LeadScoring).
 * Shops, clinics and AI responders are told the same thing, in their own word for the person.
 */
class LeadPrompt
{
    /**
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'description' => 'How interested the person writing is, judged from the whole chat so far. It is never shown to them.',
            'properties' => [
                'level' => ['type' => 'string', 'enum' => ['hot', 'warm', 'none']],
                'reason' => ['type' => 'string', 'description' => 'What they want, in at most about 8 words. Empty for "none".'],
            ],
            'required' => ['level', 'reason'],
            'additionalProperties' => false,
        ];
    }

    /**
     * An online shop's buyers: also what they showed, each of which the app gives its own points (see LeadRanker).
     *
     * @return array<string, mixed>
     */
    public static function shopSchema(): array
    {
        $schema = self::schema();
        $schema['properties']['signals'] = [
            'type' => 'array',
            'items' => ['type' => 'string', 'enum' => array_map(fn (LeadSignal $signal): string => $signal->value, LeadSignal::readByAssistant())],
            'description' => 'Everything on this list the buyer themselves clearly showed in the chat. Empty when nothing.',
        ];
        $schema['required'][] = 'signals';

        return $schema;
    }

    /**
     * What each signal means, after instructions() for an online shop.
     */
    public static function signalInstructions(): string
    {
        return <<<'TEXT'
            - "lead.signals": only what the buyer clearly said themselves, never guessed: "wants_to_order" (says they take, buy or order it, asks how to order, or wants a certain amount or something made for a day), "asks_payment" (how or where to pay), "asks_instalments" (paying in parts; then not also "asks_payment"), "has_deadline" (needs it by a day), "asks_delivery", "asks_size" (which size, volume, shade, weight, number of people, memory, model or dimensions), "asks_details" (color, material, ingredients, freshness, whether it is original, warranty, what it works with, assembly, engraving, gift box), "asks_price", "too_expensive", "delivery_too_expensive", "just_looking", "will_think" (will decide later), "refuses" (no longer wants to buy anything; not when they only turn down one item and still want another), "not_a_buyer" (a job seeker, an offer, spam). Questions and complaints about an order they already placed, a repair, or something they want to sell to the shop show none of these.
            TEXT;
    }

    /**
     * Static for one business, so it stays inside the cached instructions.
     */
    public static function instructions(Shop $shop, string $person): string
    {
        [$language, $example] = $shop->isGeorgian() ? ['Georgian', 'იკითხა შეღებვის ფასი'] : ['English', 'asked the price of hair dyeing'];

        return <<<TEXT
            How interested they are (the "lead" field, for the team only; it changes nothing about your reply). Judge the whole chat so far:
            - "hot": the {$person} is ready to buy, order, book, visit, pay or call, or gave their contact details for that. Asking where or how to pay, order or sign up is hot, in any language or script.
            - "warm": they are considering it: they ask about a price, availability, a specific service or product, discounts, or opening times because they might come.
            - "none": only a greeting, an emoji or thanks; spam; looking for a job; an offer of partnership or services; a complaint; anything unrelated; help with an order or visit they already have.
            - "lead.reason": what they want in at most about 8 words, in {$language} (for example "{$example}"). Empty for "none". Never put it in "reply".
            TEXT;
    }
}
