<?php

namespace App\Services\Comments;

use App\Enums\PaymentType;
use App\Models\Product;
use App\Models\Shop;
use App\Services\Catalog\PromotionPricer;
use App\Support\Money;
use Illuminate\Support\Str;

/**
 * The details an owner can put in a comment answer, written as {price} or {ფასი}, and filling them in from the shop's
 * own data. A detail that is not known (no price, sold out, no delivery fee) makes the answer unusable: a buyer never
 * gets a message with a gap or a guess in it.
 */
class CommentTemplateText
{
    /** Each detail with its Georgian name; both spellings work in any shop. */
    public const DETAILS = [
        'name' => 'სახელი', 'product' => 'პროდუქტი', 'price' => 'ფასი', 'sizes' => 'ზომები', 'colors' => 'ფერები',
        'description' => 'აღწერა', 'delivery' => 'მიტანა', 'payment' => 'გადახდა',
    ];

    /** These need to know which product the post shows. */
    private const ABOUT_PRODUCT = ['product', 'price', 'sizes', 'colors', 'description'];

    private const DETAIL = '/\{\s*([^{}\s]{1,30})\s*\}/u';

    public function __construct(private PromotionPricer $pricer) {}

    /**
     * Names in braces that are no detail, as the owner typed them.
     *
     * @return list<string>
     */
    public static function unknown(string $body): array
    {
        preg_match_all('/\{([^{}]*)\}/u', $body, $matches);

        return array_values(array_unique(array_filter($matches[1], fn (string $name): bool => self::key(trim($name)) === null)));
    }

    public static function needsProduct(string $body): bool
    {
        preg_match_all(self::DETAIL, $body, $matches);

        return array_any($matches[1], fn (string $name): bool => in_array(self::key($name), self::ABOUT_PRODUCT, true));
    }

    /**
     * The message with its details filled in; null when one of them is not known.
     *
     * @param  string|null  $locale  The language of the details; the shop's own when not given
     */
    public function fill(string $body, Shop $shop, ?Product $product, ?string $buyerName, ?string $locale = null): ?string
    {
        $missing = false;
        $values = $this->values($shop, $product, $buyerName, $locale);

        // A name that is not known only leaves out the name: "Hello {name}!" is then "Hello!".
        if ($values['name'] === null) {
            $body = (string) preg_replace('/[ ,]*\{\s*(?:name|სახელი)\s*\}/iu', '', $body);
        }

        $text = (string) preg_replace_callback(self::DETAIL, function (array $match) use ($values, &$missing): string {
            $key = self::key($match[1]);
            $value = $key === null ? null : $values[$key];
            $missing = $missing || $value === null;

            return (string) $value;
        }, $body);

        return $missing || trim($text) === '' ? null : trim($text);
    }

    /**
     * @return array<string, string|null>
     */
    public function values(Shop $shop, ?Product $product, ?string $buyerName, ?string $locale = null): array
    {
        $inEnglish = $locale === 'en' && $shop->isGeorgian();
        $locale ??= $shop->isGeorgian() ? 'ka' : 'en';
        $price = $product !== null ? $this->pricer->unitPrice($product) : 0;
        $inStock = $product?->variants->where('stock_qty', '>', 0);
        $list = fn (string $option): ?string => $inStock?->pluck($option)->filter()->unique()->implode(', ') ?: null;

        return [
            'name' => self::firstName($buyerName),
            'product' => $inEnglish && filled($product?->name_en) ? $product->name_en : $product?->name,
            'price' => $price > 0 ? Money::format($price, $locale) : null,
            'sizes' => $list('size'),
            'colors' => $list('color'),
            'description' => $product !== null && filled($product->description) ? Str::limit(trim(strip_tags((string) $product->description)), 300) : null,
            'delivery' => $this->delivery($shop, $locale),
            'payment' => implode(', ', array_map(fn (PaymentType $type): string => __($type->label(), [], $locale), $shop->paymentMethods())) ?: null,
        ];
    }

    private function delivery(Shop $shop, string $locale): ?string
    {
        $free = __('free of charge', [], $locale);
        $price = fn (int $fee): string => $fee > 0 ? Money::format($fee, $locale) : $free;
        $usual = $shop->deliveryFeeFor(null);
        // Places that cost the same as everywhere else need no mention.
        $zones = array_filter($shop->deliveryZones(), fn (array $zone): bool => $zone['fee'] !== $usual);

        if ($zones === []) {
            return $usual !== null ? $price($usual) : null;
        }

        return implode(', ', [
            ...($usual !== null ? [__('usually :price', ['price' => $price($usual)], $locale)] : []),
            ...array_map(fn (array $zone): string => $zone['name'].' — '.$price($zone['fee']), array_slice($zones, 0, 6)),
        ]);
    }

    /**
     * Greet by first name, but not by an Instagram handle ("nino.b_92").
     */
    private static function firstName(?string $name): ?string
    {
        return $name !== null && preg_match('/^\p{L}[\p{L}\-]+(?=\s|$)/u', $name, $match) === 1 && preg_match('/[._\d]/', $name) !== 1 ? $match[0] : null;
    }

    private static function key(string $name): ?string
    {
        $name = mb_strtolower($name);

        if (isset(self::DETAILS[$name])) {
            return $name;
        }

        $key = array_search($name, self::DETAILS, true);

        return $key === false ? null : $key;
    }
}
