<?php

namespace App\Enums;

/**
 * Order lifecycle. Revenue counts only once an order is delivered.
 *
 * Stock is taken when an order is confirmed and given back when it is cancelled, returned or reopened,
 * so the catalog always shows what is really on the shelf.
 */
enum OrderStatus: string
{
    case New = 'new';
    case Confirmed = 'confirmed';
    case Packed = 'packed';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Returned = 'returned';
    case Cancelled = 'cancelled';

    /**
     * Orders still moving towards the buyer.
     *
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::New, self::Confirmed, self::Packed, self::Sent];
    }

    /**
     * Orders that did not end in a sale: they don't count as a purchase in insights.
     *
     * @return list<self>
     */
    public static function notSold(): array
    {
        return [self::Cancelled, self::Returned];
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $status): string => $status->value, self::cases());
    }

    /**
     * English label (translation key).
     */
    public function label(): string
    {
        return match ($this) {
            self::New => 'New',
            self::Confirmed => 'Confirmed',
            self::Packed => 'Packed',
            self::Sent => 'With courier',
            self::Delivered => 'Delivered',
            self::Returned => 'Returned',
            self::Cancelled => 'Cancelled',
        };
    }

    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }

    /**
     * The items of an order in this status have left the shelf (taken from stock).
     */
    public function holdsStock(): bool
    {
        return in_array($this, [self::Confirmed, self::Packed, self::Sent, self::Delivered], true);
    }

    /**
     * Items, prices and the buyer can still change: nothing has gone to the courier yet.
     */
    public function isEditable(): bool
    {
        return in_array($this, [self::New, self::Confirmed, self::Packed], true);
    }

    /**
     * The usual next step, offered as the main button.
     */
    public function next(): ?self
    {
        return match ($this) {
            self::New => self::Confirmed,
            self::Confirmed => self::Packed,
            self::Packed => self::Sent,
            self::Sent => self::Delivered,
            default => null,
        };
    }

    /**
     * The steps of the happy path, in order (the progress bar on the order page).
     *
     * @return list<self>
     */
    public static function flow(): array
    {
        return [self::New, self::Confirmed, self::Packed, self::Sent, self::Delivered];
    }

    /**
     * Where an order can go from here. Along the happy path any step can be picked, forwards or back
     * (tapping a step on the progress bar; stock, payment and the customer follow whatever the move is).
     * Cancelling is possible until the courier has the order; a return once the courier has it.
     *
     * @return list<self>
     */
    public function transitions(): array
    {
        $otherSteps = array_values(array_filter(self::flow(), fn (self $step): bool => $step !== $this));

        return match ($this) {
            self::New, self::Confirmed, self::Packed => [...$otherSteps, self::Cancelled],
            self::Sent, self::Delivered => [...$otherSteps, self::Returned],
            self::Returned => [self::Sent, self::Delivered],
            self::Cancelled => [self::New, self::Confirmed],
        };
    }

    public function canMoveTo(self $status): bool
    {
        return in_array($status, $this->transitions(), true);
    }
}
