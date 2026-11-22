<?php

namespace App\Services\Chat;

use App\Enums\ChatIntent;

/**
 * What an analyzer understood from one chat.
 */
final readonly class ChatAnalysis
{
    /**
     * @param  list<ChatIntent>  $tags  Other topics the chat also touches
     * @param  int  $confidence  0–100
     * @param  string  $language  Language the buyer writes in: ka or en
     * @param  list<array{author: string|null, fromShop: bool, text: string, time: string|null}>  $messages
     * @param  list<array{productId: int|null, name: string, size: string|null, color: string|null, quantity: int}>  $items
     */
    public function __construct(
        public ChatIntent $intent,
        public array $tags,
        public int $confidence,
        public string $language,
        public array $messages,
        public ?string $buyerName,
        public ?string $phone,
        public ?string $city,
        public ?string $address,
        public array $items,
    ) {}

    /**
     * @return array{phone: string|null, city: string|null, address: string|null, items: list<array{productId: int|null, name: string, size: string|null, color: string|null, quantity: int}>}
     */
    public function extracted(): array
    {
        return [
            'phone' => $this->phone,
            'city' => $this->city,
            'address' => $this->address,
            'items' => $this->items,
        ];
    }
}
