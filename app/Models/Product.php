<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Observers\ProductObserver;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $shop_id
 * @property string $name
 * @property string|null $name_en The name in English (the website's English version, buyers writing in English)
 * @property Carbon|null $name_translated_at When the catalog translator renamed it into Georgian (cleared once the owner renames it)
 * @property string|null $description What buyers should know (material, fit, care); shown on the website, used by the assistant
 * @property string|null $ai_notes What only the assistant knows about it (original or not, warranty…), never shown to buyers as is
 * @property string|null $category The shelf it sits on, e.g. "Dresses" (see ProductCategories)
 * @property string|null $sku
 * @property string|null $shopify_id Shopify's global id, set by the Shopify import
 * @property string|null $shopify_handle The end of the product's Shopify page address (/products/{handle})
 * @property int $cost_price Tetri
 * @property string|null $weight_kg What one piece weighs, in kilograms (3 decimals)
 * @property int $sell_price Tetri
 * @property string|null $image_path
 * @property string|null $image_hash Fingerprint of the photo (see ImageFingerprint)
 * @property bool $is_active
 * @property bool $hidden_by_limit Hidden only because the plan's product limit was full (see ProductLimit)
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read int|null $variants_sum_stock_qty
 */
#[ObservedBy(ProductObserver::class)]
#[Fillable(['shop_id', 'name', 'name_en', 'description', 'ai_notes', 'category', 'sku', 'weight_kg', 'cost_price', 'sell_price', 'image_path', 'is_active', 'shopify_id', 'shopify_handle', 'shopify_image_path'])]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use BelongsToShop, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cost_price' => 'integer',
            'weight_kg' => 'decimal:3',
            'sell_price' => 'integer',
            'is_active' => 'boolean',
            'hidden_by_limit' => 'boolean',
            'name_translated_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<ProductVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy('id');
    }

    /**
     * More photos after the main one, in their order.
     *
     * @return HasMany<ProductPhoto, $this>
     */
    public function photos(): HasMany
    {
        return $this->hasMany(ProductPhoto::class)->orderBy('position')->orderBy('id');
    }

    /**
     * Products on no shelf: neither the owner nor the automatic sorting gave them a category.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeUncategorized(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->whereNull('category')->orWhere('category', ''));
    }

    /**
     * Name or SKU contains the search text (case-insensitive).
     *
     * @param  Builder<Product>  $query
     */
    public function scopeSearch(Builder $query, ?string $term): void
    {
        $term = trim((string) $term);

        if ($term === '') {
            return;
        }

        $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';

        $query->where(function (Builder $query) use ($like): void {
            $query->whereRaw('lower(name) like ?', [$like])->orWhereRaw('lower(name_en) like ?', [$like])->orWhereRaw('lower(sku) like ?', [$like]);
        });
    }
}
