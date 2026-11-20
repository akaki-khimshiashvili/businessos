<?php

namespace App\Models\Scopes;

use App\Exceptions\MissingShopContext;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * @template TModel of Model
 *
 * @implements Scope<TModel>
 */
class ShopScope implements Scope
{
    /**
     * @param  Builder<covariant TModel>  $builder
     * @param  TModel  $model
     */
    public function apply(Builder $builder, Model $model): void
    {
        $shopId = app(CurrentShop::class)->id();

        if ($shopId === null) {
            throw MissingShopContext::forModel($model::class);
        }

        $builder->where($model->qualifyColumn('shop_id'), $shopId);
    }
}
