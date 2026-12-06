<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Observers\ProductVariantObserver;
use Database\Factories\ProductVariantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A sellable size/color combination of a product. A product without sizes or colors has one variant with both empty.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $product_id
 * @property string|null $size
 * @property string|null $color
 * @property int $stock_qty
 * @property string|null $shopify_id Shopify's global id, set by the Shopify import
 * @property string|null \$shopify_inventory_item_id Shopify's stock record of this variant
 * @property int \$shopify_pending_delta Stock changes made here that Shopify has not been told yet
 */
#[Fillable(['shop_id', 'product_id', 'size', 'color', 'stock_qty', 'shopify_id', 'shopify_inventory_item_id', 'shopify_pending_delta'])]
#[ObservedBy(ProductVariantObserver::class)]
class ProductVariant extends Model
{
    /** @use HasFactory<ProductVariantFactory> */
    use BelongsToShop, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'stock_qty' => 'integer',
            'shopify_pending_delta' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function matches(?string $size, ?string $color): bool
    {
        return mb_strtolower((string) $this->size) === mb_strtolower((string) $size)
            && mb_strtolower((string) $this->color) === mb_strtolower((string) $color);
    }
}
