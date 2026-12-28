<?php

namespace App\Enums;

/**
 * One thing a buyer of an online shop showed about how likely they are to order. Each is worth points (see LeadRanker);
 * points of one group add up only to the group's limit, so asking the price ten times never looks like an order.
 */
enum LeadSignal: string
{
    // Ready to buy.
    case WantsToOrder = 'wants_to_order';
    case AsksPayment = 'asks_payment';
    case AsksInstalments = 'asks_instalments';
    case GavePhone = 'gave_phone';
    case GaveAddress = 'gave_address';
    case HasDeadline = 'has_deadline';

    // Interest.
    case ChoseProduct = 'chose_product';
    case NamedProduct = 'named_product';
    case AsksDelivery = 'asks_delivery';
    /** Which size, volume, weight, model or dimensions. */
    case AsksSize = 'asks_size';
    /** Color, material, ingredients, warranty and the like. */
    case AsksDetails = 'asks_details';
    case AsksPrice = 'asks_price';

    // History.
    case BoughtBefore = 'bought_before';
    case DueToOrder = 'due_to_order';

    // Activity.
    case FromAd = 'from_ad';
    case KeepsReplying = 'keeps_replying';

    // Doubts.
    case TooExpensive = 'too_expensive';
    case DeliveryTooExpensive = 'delivery_too_expensive';
    case JustLooking = 'just_looking';
    case WillThink = 'will_think';
    case SizeUnavailable = 'size_unavailable';

    // Not going to buy.
    case Refuses = 'refuses';
    case NotABuyer = 'not_a_buyer';

    /**
     * What the AI assistant reports from the chat. The rest is known from the order, the shop's records or the clock.
     *
     * @return list<self>
     */
    public static function readByAssistant(): array
    {
        return [
            self::WantsToOrder, self::AsksPayment, self::AsksInstalments, self::HasDeadline, self::AsksDelivery, self::AsksSize, self::AsksDetails, self::AsksPrice,
            self::TooExpensive, self::DeliveryTooExpensive, self::JustLooking, self::WillThink, self::Refuses, self::NotABuyer,
        ];
    }

    public function group(): string
    {
        return match ($this) {
            self::WantsToOrder, self::AsksPayment, self::AsksInstalments, self::GavePhone, self::GaveAddress, self::HasDeadline => 'ready',
            self::ChoseProduct, self::NamedProduct, self::AsksDelivery, self::AsksSize, self::AsksDetails, self::AsksPrice => 'interest',
            self::BoughtBefore, self::DueToOrder => 'history',
            self::FromAd, self::KeepsReplying => 'activity',
            self::TooExpensive, self::DeliveryTooExpensive, self::JustLooking, self::WillThink, self::SizeUnavailable => 'doubts',
            self::Refuses, self::NotABuyer => 'stop',
        };
    }

    /**
     * Says they want something: enough to start a new request after an order, or to undo an earlier "no".
     */
    public function isBuying(): bool
    {
        return in_array($this->group(), ['ready', 'interest'], true);
    }

    /**
     * What they did, as a short English line (translation key), in words that fit what the shop sells; null for what is not
     * worth telling.
     */
    public function label(ShopType $type): ?string
    {
        return match ($this) {
            self::WantsToOrder => 'Wants to order',
            self::AsksPayment => 'Asked how to pay',
            self::AsksInstalments => 'Asked about instalments',
            self::GavePhone => 'Gave a phone number',
            self::GaveAddress => 'Gave an address',
            self::HasDeadline => 'Needs it by a date',
            self::ChoseProduct => 'Chose a product',
            self::NamedProduct => 'Asked about a product',
            self::AsksDelivery => 'Asked about delivery',
            self::AsksSize => match ($type) {
                ShopType::Clothing, ShopType::Shoes, ShopType::Jewelry => 'Asked about the size',
                ShopType::Cosmetics => 'Asked about the volume or shade',
                ShopType::Electronics => 'Asked about the model',
                ShopType::Food => 'Asked about the amount',
                ShopType::Home => 'Asked about the dimensions',
                ShopType::Other => 'Asked which options there are',
            },
            self::AsksDetails => 'Asked about the details',
            self::AsksPrice => 'Asked the price',
            default => null,
        };
    }

    /**
     * Why someone who got this far stopped (translation key).
     */
    public function stopLabel(ShopType $type): ?string
    {
        return match ($this) {
            self::TooExpensive => 'the price',
            self::DeliveryTooExpensive => 'the delivery cost',
            self::SizeUnavailable => $type->sellsByFit() ? 'their size is sold out' : 'what they wanted is sold out',
            self::WillThink => 'they are thinking about it',
            self::JustLooking => 'they were only looking',
            default => null,
        };
    }
}
