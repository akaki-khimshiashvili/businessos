<?php

namespace App\Enums;

/**
 * What someone asks in a comment under a post, recognised from the same words as leads (see SignalReader).
 */
enum CommentTopic: string
{
    case Price = 'price';
    case Size = 'size';
    case Details = 'details';
    case Delivery = 'delivery';
    case Payment = 'payment';
    case Order = 'order';

    public static function of(LeadSignal $signal): ?self
    {
        return match ($signal) {
            LeadSignal::AsksPrice => self::Price,
            LeadSignal::AsksSize, LeadSignal::NamedProduct => self::Size,
            LeadSignal::AsksDetails => self::Details,
            LeadSignal::AsksDelivery => self::Delivery,
            LeadSignal::AsksPayment, LeadSignal::AsksInstalments => self::Payment,
            LeadSignal::WantsToOrder => self::Order,
            default => null,
        };
    }

    /**
     * English label (translation key).
     */
    public function label(): string
    {
        return match ($this) {
            self::Price => 'Price',
            self::Size => 'Sizes and options',
            self::Details => 'Product details',
            self::Delivery => 'Delivery',
            self::Payment => 'Payment',
            self::Order => 'Wants to buy',
        };
    }

    /**
     * Comments it recognises without any words from the owner.
     *
     * @return list<string>
     */
    public function examples(ShopType $type): array
    {
        return match ($this) {
            self::Price => ['ფასი?', 'რა ღირს?', 'fasi', 'price?'],
            self::Size => match ($type) {
                ShopType::Clothing, ShopType::Shoes => ['ზომები?', 'M გაქვთ?', 'zoma?', 'size?'],
                ShopType::Jewelry => ['17 ზომა გაქვთ?', 'სიგრძე?', 'size?'],
                ShopType::Cosmetics => ['რამდენი მლ არის?', 'რა ტონებია?', '50 ml?'],
                ShopType::Electronics => ['256 გბ გაქვთ?', 'რომელი მოდელია?', '128 gb?'],
                ShopType::Food => ['რამდენ კაცზეა?', 'რა წონაა?', '2 kg?'],
                ShopType::Home => ['სიგანე რამდენია?', '120 სმ გაქვთ?', 'dimensions?'],
                ShopType::Other => ['რა ზომებია?', 'გაქვთ?', 'size?'],
            },
            self::Details => ['ორიგინალია?', 'რა მასალაა?', 'xarisxi?'],
            self::Delivery => ['მიტანა გაქვთ?', 'ბათუმში აგზავნით?', 'mitana?'],
            self::Payment => ['ბარათით შეიძლება?', 'განვადება?', 'ganvadeba?'],
            self::Order => ['ვიყიდი', 'როგორ შევუკვეთო?', 'avigeb'],
        };
    }
}
