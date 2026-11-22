<?php

namespace App\Enums;

/**
 * What a buyer's chat is mainly about. Each one is a tab in the inbox.
 */
enum ChatIntent: string
{
    case Order = 'order';
    case Size = 'size';
    case Price = 'price';
    case Stock = 'stock';
    case Delivery = 'delivery';
    case Return = 'return';
    case Info = 'info';

    /**
     * English label (translation key).
     */
    public function label(): string
    {
        return match ($this) {
            self::Order => 'Wants to order',
            self::Size => 'Size question',
            self::Price => 'Price question',
            self::Stock => 'Is it available?',
            self::Delivery => 'Delivery question',
            self::Return => 'Return or exchange',
            self::Info => 'Other question',
        };
    }

    /**
     * Higher wins when two intents score the same: an order is the most urgent thing in the inbox.
     */
    public function priority(): int
    {
        return match ($this) {
            self::Order => 7,
            self::Return => 6,
            self::Size => 5,
            self::Stock => 4,
            self::Price => 3,
            self::Delivery => 2,
            self::Info => 1,
        };
    }

    /**
     * Inbox section the chat lives in. Owners work in three piles: orders to send, questions to answer
     * and problems to sort out. Question topics are filters inside "questions", not sections of their own.
     */
    public function section(): string
    {
        return match ($this) {
            self::Order => 'orders',
            self::Return => 'returns',
            default => 'questions',
        };
    }

    /**
     * @return list<self>
     */
    public static function questions(): array
    {
        return [self::Size, self::Price, self::Stock, self::Delivery, self::Info];
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $intent): string => $intent->value, self::cases());
    }
}
