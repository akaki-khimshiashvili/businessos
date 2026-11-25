<?php

namespace App\Services\Assistant;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use Illuminate\Support\Collection;

/**
 * Checks an order the AI assistant is about to hand to the team, in code and for free: the products exist, the size and
 * color are real options that are in stock, nothing needed is missing, and the total it told the buyer is right.
 *
 * Only an order that fails these checks is sent to the stronger (paid) reviewer model.
 */
class OrderCheck
{
    /**
     * @param  array{phone: string|null, city: string|null, address: string|null, items: list<array{productId: int, name: string, size: string|null, color: string|null, quantity: int}>, delivery: string|null, payment: string|null}  $order
     * @param  list<string>  $unmatched  Product names the assistant used that are not in the catalog
     * @return list<string> What is wrong, in plain English for the reviewer; empty when the order is right
     */
    public function issues(array $order, array $unmatched, ?string $reply, Shop $shop): array
    {
        $issues = array_map(fn (string $name): string => "The order names “{$name}”, which is not a product in the catalog.", $unmatched);
        $products = $this->products($order);

        if ($order['items'] === []) {
            $issues[] = 'The order has no items.';
        }

        foreach ($order['items'] as $item) {
            $product = $products->get($item['productId']);

            if ($product !== null) {
                array_push($issues, ...$this->itemIssues($product, $item));
            }
        }

        if ($order['phone'] === null) {
            $issues[] = 'The phone number is missing (or is not a Georgian mobile number).';
        }

        if ($order['delivery'] === null) {
            $issues[] = 'It is not settled whether the order goes by courier or is collected in person.';
        } elseif ($order['delivery'] === 'courier' && $order['address'] === null) {
            $issues[] = 'Courier delivery needs the delivery address.';
        }

        if ($order['payment'] === null) {
            $issues[] = 'The way to pay is missing.';
        }

        $total = $this->total($order, $shop, $products);
        $said = self::amounts((string) $reply);

        if ($total !== null && $said !== [] && ! in_array($total, $said, true)) {
            $issues[] = sprintf('The reply gives the buyer a total that is not right: the items plus delivery come to %s ₾.', self::lari($total));
        }

        return $issues;
    }

    /**
     * What the buyer pays, in tetri: the items at their catalog prices, plus the delivery fee for a courier delivery.
     * Null when it cannot be known (an unknown product, or courier delivery without a set fee).
     *
     * @param  array{items: list<array{productId: int, quantity: int}>, delivery: string|null}  $order
     * @param  Collection<int, Product>|null  $products
     */
    public function total(array $order, Shop $shop, ?Collection $products = null): ?int
    {
        $products ??= $this->products($order);
        $sum = 0;

        foreach ($order['items'] as $item) {
            $product = $products->get($item['productId']);

            if ($product === null) {
                return null;
            }

            $sum += $product->sell_price * $item['quantity'];
        }

        if ($order['delivery'] === 'courier') {
            $fee = $shop->settings['delivery_fee'] ?? null;

            if (! is_numeric($fee)) {
                return null;
            }

            $sum += (int) $fee;
        }

        return $sum;
    }

    /**
     * @param  array{productId: int, name: string, size: string|null, color: string|null, quantity: int}  $item
     * @return list<string>
     */
    private function itemIssues(Product $product, array $item): array
    {
        $variants = $product->variants;
        $usesSize = $variants->contains(fn (ProductVariant $variant): bool => $variant->size !== null);
        $usesColor = $variants->contains(fn (ProductVariant $variant): bool => $variant->color !== null);
        $label = $product->name.implode('', array_map(fn (?string $value): string => $value !== null ? ", {$value}" : '', [$item['size'], $item['color']]));

        $issues = [];

        if ($usesSize && $item['size'] === null) {
            $issues[] = "{$product->name}: the size (first option) is missing.";
        }

        if ($usesColor && $item['color'] === null && $variants->pluck('color')->filter()->unique()->count() > 1) {
            $issues[] = "{$product->name}: the color (second option) is missing.";
        }

        $matching = $variants->filter(fn (ProductVariant $variant): bool => (! $usesSize || $item['size'] === null || self::same($variant->size, $item['size']))
            && (! $usesColor || $item['color'] === null || self::same($variant->color, $item['color'])));

        if ($matching->isEmpty()) {
            $issues[] = "{$label}: no such option exists for this product.";
        } elseif (($item['size'] !== null || ! $usesSize) && $matching->sum('stock_qty') < $item['quantity']) {
            $issues[] = $matching->sum('stock_qty') === 0
                ? "{$label} is sold out."
                : "{$label}: only {$matching->sum('stock_qty')} left, the buyer wants {$item['quantity']}.";
        }

        return $issues;
    }

    /**
     * @param  array{items: list<array{productId: int}>}  $order
     * @return Collection<int, Product>
     */
    private function products(array $order): Collection
    {
        return Product::query()->with('variants')->whereIn('id', array_column($order['items'], 'productId'))->get()->keyBy('id');
    }

    private static function same(?string $first, string $second): bool
    {
        return $first !== null && mb_strtolower(trim($first)) === mb_strtolower(trim($second));
    }

    /**
     * Every lari amount written in a text ("125 ₾", "1 250,50 ₾"), in tetri.
     *
     * @return list<int>
     */
    public static function amounts(string $text): array
    {
        // Spaces only as thousands separators ("1 250"), so a phone number next to a price is not read as one number.
        preg_match_all('/(?<![\d.,])((?:\d{1,3}(?:[\x{202F}\x{00A0} ]\d{3})+|\d+)(?:[.,]\d{1,2})?)\s*₾/u', $text, $matches);

        return array_map(function (string $amount): int {
            $amount = (string) preg_replace('/[\x{202F}\x{00A0} ]/u', '', $amount);
            [$lari, $tetri] = array_pad(preg_split('/[.,]/', $amount) ?: [], 2, '0');

            return (int) $lari * 100 + (int) str_pad(substr($tetri, 0, 2), 2, '0');
        }, $matches[1]);
    }

    private static function lari(int $tetri): string
    {
        return $tetri % 100 === 0 ? (string) intdiv($tetri, 100) : number_format($tetri / 100, 2, '.', '');
    }
}
