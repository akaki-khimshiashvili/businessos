<?php

namespace App\Services\Chat;

use App\Models\Product;
use App\Models\ProductVariant;

/**
 * The order message the shop's website writes for the buyer (see storefront/order.ts): one line per item with its
 * options and quantity, followed by the item's link. It is read line by line, so no item is lost and no item gets
 * another's size or color, which guessing from the whole text cannot promise.
 */
class WebsiteOrderMessage
{
    private const LINK = '#https?://\S+?/p/(\d+)#i';

    private const MAX_ITEMS = 50;

    /**
     * @return list<array{productId: int|null, name: string, size: string|null, color: string|null, quantity: int}> Empty when the text is not an order from the website
     */
    public function items(string $text): array
    {
        if (! str_contains($text, '/p/')) {
            return [];
        }

        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []), fn (string $line): bool => $line !== ''));
        $found = [];

        foreach ($lines as $index => $line) {
            if ($index > 0 && preg_match(self::LINK, $line, $link) === 1 && preg_match(self::LINK, $lines[$index - 1]) !== 1) {
                $found[] = ['id' => (int) $link[1], 'line' => $lines[$index - 1]];
            }
        }

        if ($found === []) {
            return [];
        }

        $products = Product::query()->where('is_active', true)->with('variants')->whereKey(array_column($found, 'id'))->get()->keyBy('id');
        $items = [];

        foreach (array_slice($found, 0, self::MAX_ITEMS) as ['id' => $id, 'line' => $line]) {
            $quantity = preg_match('/×\s*(\d{1,3})/u', $line, $match) === 1 ? max(1, (int) $match[1]) : 1;
            // "2. Name (Size: M, Color: Black) × 1 — 449 ₾" down to "Name (Size: M, Color: Black)".
            $label = trim((string) preg_replace(['/^\d{1,2}\.\s*/u', '/\s*×.*$/u'], '', $line));
            $product = $products->get($id);

            if ($product !== null && $this->names($label, $product)) {
                $items[] = ['productId' => $product->id, 'name' => $product->name, ...$this->options($label, $product), 'quantity' => $quantity];
            } elseif (str_contains($line, '×')) {
                // An item no longer in the catalog still shows on the order card, for the team to sort out.
                $items[] = ['productId' => null, 'name' => mb_substr($label, 0, 200), 'size' => null, 'color' => null, 'quantity' => $quantity];
            }
        }

        return $items;
    }

    private function names(string $label, Product $product): bool
    {
        return mb_stripos($label, $product->name) !== false || (filled($product->name_en) && mb_stripos($label, $product->name_en) !== false);
    }

    /**
     * The "(Size: 43, Color: Blue)" at the end of an item line. The labels are the shop's own words, so a value is told
     * apart by which of the product's options it is.
     *
     * @return array{size: string|null, color: string|null}
     */
    private function options(string $label, Product $product): array
    {
        $chosen = ['size' => null, 'color' => null];

        if (preg_match('/\(([^()]*:[^()]*)\)$/u', $label, $match) !== 1) {
            return $chosen;
        }

        foreach (explode(', ', $match[1]) as $pair) {
            $value = trim((string) (explode(':', $pair, 2)[1] ?? ''));

            if ($value === '') {
                continue;
            }

            foreach (['size', 'color'] as $option) {
                $known = $product->variants
                    ->map(fn (ProductVariant $variant): ?string => $variant->{$option})
                    ->first(fn (?string $candidate): bool => $candidate !== null && mb_strtolower($candidate) === mb_strtolower($value));

                if ($known !== null && $chosen[$option] === null) {
                    $chosen[$option] = $known;

                    continue 2;
                }
            }

            // Not an option the catalog has now (renamed, or translated on the website): kept as written, first one first.
            $chosen[$chosen['size'] === null ? 'size' : 'color'] ??= $value;
        }

        return $chosen;
    }
}
