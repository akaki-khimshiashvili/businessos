<?php

namespace App\Services\Assistant;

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
