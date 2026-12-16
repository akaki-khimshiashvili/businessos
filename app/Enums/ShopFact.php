<?php

namespace App\Enums;

/**
 * Optional facts an owner writes on Shop details, in their own words, so the AI assistant can answer buyers instead of
 * handing the chat to the team. The value is the key in shops.settings and the field of the form.
 */
enum ShopFact: string
{
    case About = 'about';
    case OpeningHours = 'opening_hours';
    case ReplyHours = 'reply_hours';
    case DeliveryTimeCity = 'delivery_time_city';
    case DeliveryTimeElsewhere = 'delivery_time_elsewhere';
    case DeliveryAbroad = 'delivery_abroad';
    case Authenticity = 'authenticity';
    case Warranty = 'warranty';
    case SizeGuide = 'size_guide';
    case Discounts = 'discounts_note';
    case GiftWrapping = 'gift_wrapping';
    case PreOrders = 'preorders';
    case Wholesale = 'wholesale';
    case ExtraInfo = 'extra_info';

    /**
     * Longest text the owner may write.
     */
    public function maxLength(): int
    {
        return match ($this) {
            self::SizeGuide, self::ExtraInfo => 1500,
            self::About => 1000,
            self::OpeningHours, self::ReplyHours => 200,
            self::DeliveryTimeCity, self::DeliveryTimeElsewhere => 150,
            self::DeliveryAbroad, self::GiftWrapping => 300,
            self::Authenticity, self::Warranty, self::Discounts, self::PreOrders, self::Wholesale => 400,
        };
    }

    /**
     * What belongs in the fact, for the model that drafts it from the shop's accounts and website.
     */
    public function draftingDescription(): string
    {
        return match ($this) {
            self::About => 'what the shop sells, in 1-3 sentences',
            self::OpeningHours => 'the days and hours the shop is open',
            self::ReplyHours => 'when the team answers messages from buyers, and how fast',
            self::DeliveryTimeCity => 'how long delivery takes inside the main city (Tbilisi for a shop in Georgia); time only, never a price',
            self::DeliveryTimeElsewhere => 'how long delivery takes outside the main city; time only, never a price',
            self::DeliveryAbroad => 'whether the shop delivers to other countries, and to which',
            self::Authenticity => 'whether the items are original or authentic, and where they come from',
            self::Warranty => 'the warranty the shop gives',
            self::SizeGuide => 'the size guide and how items fit',
            self::Discounts => 'the standing rules on discounts and bargaining (not a one-off or expired sale)',
            self::GiftWrapping => 'whether the shop wraps gifts, and how',
            self::PreOrders => 'pre-orders and custom orders',
            self::Wholesale => 'whether the shop sells wholesale, and from what quantity',
            self::ExtraInfo => 'anything else useful to buyers that fits no other field (never bank accounts, card or payment details, or delivery prices)',
        };
    }

    /**
     * How the assistant's instructions name the fact; null for the delivery times, which belong to the delivery lines.
     */
    public function instructionLabel(): ?string
    {
        return match ($this) {
            self::About => 'What the shop sells',
            self::OpeningHours => 'Opening hours',
            self::ReplyHours => 'When the team replies',
            self::DeliveryTimeCity, self::DeliveryTimeElsewhere => null,
            self::DeliveryAbroad => 'Delivery abroad',
            self::Authenticity => 'Whether items are original or authentic',
            self::Warranty => 'Warranty',
            self::SizeGuide => 'Size guide and how items fit (answer size and fit questions from it)',
            self::Discounts => 'Discounts and bargaining (say only what this says; never offer or invent a discount or change a price or total yourself: the only discounted prices are the running sales under "Sales")',
            self::GiftWrapping => 'Gift wrapping',
            self::PreOrders => 'Pre-orders and custom orders',
            self::Wholesale => 'Wholesale',
            self::ExtraInfo => 'Anything else the owner wants you to know',
        };
    }
}
