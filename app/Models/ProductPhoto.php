<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\ProductPhotoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One more photo of a product, after its main one (the product's image_path). Kept on the private disk like the main one.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $product_id
 * @property string $path
 * @property int $position Order on the product page, from 0
 */
#[Fillable(['shop_id', 'product_id', 'path', 'position'])]
class ProductPhoto extends Model
{
    /** @use HasFactory<ProductPhotoFactory> */
    use BelongsToShop, HasFactory;

    /** The most extra photos a product can have (the main photo comes on top). */
    public const MAX = 8;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
