<?php

namespace App\Services\Catalog;

use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\StockRequest;
use App\Notifications\BackInStockNotification;
use Illuminate\Support\Facades\Notification;

/**
 * Who asked for a size or color while it was sold out, and telling the team when it is back.
 */
class StockRequests
{
    /**
     * Notes every sold-out size or color the buyer wants in this chat (from the order worked out so far).
     */
    public function record(ChatConversation $conversation): void
    {
        foreach ($conversation->extracted['items'] ?? [] as $item) {
            $variant = $this->variantFor($conversation->shop_id, $item);

            if ($variant === null || $variant->stock_qty > 0) {
                continue;
            }

            $request = StockRequest::withoutGlobalScope(ShopScope::class)->firstOrNew([
                'chat_conversation_id' => $conversation->id,
                'product_variant_id' => $variant->id,
            ]);

            // Asked again after it came back and sold out again: they are waiting again.
            $request->fill([
                'shop_id' => $conversation->shop_id,
                'product_id' => $variant->product_id,
                'customer_id' => $conversation->customer_id,
                'restocked_at' => null,
            ])->save();
        }
    }

    /**
     * A sold-out size or color is back: the team hears how many buyers asked for it (once per restock).
     */
    public function restocked(ProductVariant $variant): void
    {
        $waiting = StockRequest::withoutGlobalScope(ShopScope::class)
            ->where('product_variant_id', $variant->id)
            ->whereNull('restocked_at');

        $count = (clone $waiting)->count();

        if ($count === 0) {
            return;
        }

        $product = Product::withoutGlobalScope(ShopScope::class)->find($variant->product_id);
        $shop = Shop::query()->find($variant->shop_id);
        $waiting->update(['restocked_at' => now()]);

        if ($product !== null && $shop !== null && $product->is_active) {
            Notification::send($shop->recipients(), new BackInStockNotification($variant, $product->name, $count));
        }
    }

    /**
     * The catalog size/color an order line points to: the product's only variant, or the one with that size and color.
     *
     * @param  array<string, mixed>  $item
     */
    private function variantFor(int $shopId, array $item): ?ProductVariant
    {
        if (! is_numeric($item['productId'] ?? null)) {
            return null;
        }

        $variants = ProductVariant::withoutGlobalScope(ShopScope::class)
            ->where('shop_id', $shopId)
            ->where('product_id', (int) $item['productId'])
            ->get();

        if ($variants->count() === 1) {
            return $variants->first();
        }

        $same = fn (?string $catalog, mixed $asked): bool => $asked === null || $asked === '' || mb_strtolower(trim((string) $catalog)) === mb_strtolower(trim((string) $asked));
        $matching = $variants->filter(fn (ProductVariant $variant): bool => $same($variant->size, $item['size'] ?? null) && $same($variant->color, $item['color'] ?? null));

        // "M" of a product that comes in two colors is not one variant: nothing to note until the buyer says which.
        return $matching->count() === 1 ? $matching->first() : null;
    }
}
