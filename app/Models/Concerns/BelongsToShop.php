<?php

namespace App\Models\Concerns;

use App\Exceptions\MissingShopContext;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tenant isolation for shop-owned models.
 *
 * - Every query is limited to the current shop (fails closed when there is none).
 * - New rows get the current shop's id; writing a row into another shop is refused.
 *
 * System code that genuinely needs all shops must opt out explicitly:
 * Model::withoutGlobalScope(ShopScope::class).
 *
 * @mixin Model
 */
trait BelongsToShop
{
    public static function bootBelongsToShop(): void
    {
        static::addGlobalScope(new ShopScope);

        static::creating(function (Model $model): void {
            $currentShopId = app(CurrentShop::class)->id();

            if ($model->getAttribute('shop_id') === null) {
                if ($currentShopId === null) {
                    throw MissingShopContext::forModel($model::class);
                }

                $model->setAttribute('shop_id', $currentShopId);

                return;
            }

            if ($currentShopId !== null && (int) $model->getAttribute('shop_id') !== $currentShopId) {
                throw new MissingShopContext('Refusing to create ['.$model::class.'] for a shop other than the current one.');
            }
        });
    }

    /**
     * @return BelongsTo<Shop, $this>
     */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
