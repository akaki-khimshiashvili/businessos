<?php

namespace App\Models;

use App\Enums\PromotionType;
use App\Models\Concerns\BelongsToShop;
use Carbon\CarbonImmutable;
use Database\Factories\PromotionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * A sale the shop runs. What it does depends on its type (see PromotionType for the settings of each).
 *
 * @property int $id
 * @property int $shop_id
 * @property string $name
 * @property PromotionType $type
 * @property array{percent?: int, amount?: int, price?: int, buy?: int, get?: int, get_percent?: int|null, get_price?: int|null, discount_on?: 'cheapest'|'priciest', quantity?: int, min_total?: int|null, gift_product_id?: int} $settings
 * @property bool $all_products
 * @property CarbonImmutable|null $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property bool $is_active
 * @property string|null $note
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'name', 'type', 'settings', 'all_products', 'starts_on', 'ends_on', 'is_active', 'note'])]
class Promotion extends Model
{
    /** @use HasFactory<PromotionFactory> */
    use BelongsToShop, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => PromotionType::class,
            'settings' => 'array',
            'all_products' => 'boolean',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsToMany<Product, $this>
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class);
    }

    /**
     * Switched on, started, and not over yet (days in the shop's time zone).
     *
     * @param  Builder<Promotion>  $query
     */
    public function scopeRunning(Builder $query): void
    {
        $today = now()->toDateString();

        $query->where('is_active', true)
            ->where(fn (Builder $query) => $query->whereNull('starts_on')->orWhere('starts_on', '<=', $today))
            ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $today));
    }

    /**
     * running / scheduled (starts later) / ended / paused (switched off).
     */
    public function state(): string
    {
        $today = CarbonImmutable::today();

        return match (true) {
            ! $this->is_active => 'paused',
            $this->ends_on !== null && $this->ends_on->lt($today) => 'ended',
            $this->starts_on !== null && $this->starts_on->gt($today) => 'scheduled',
            default => 'running',
        };
    }

    /**
     * Whether the sale covers this product.
     */
    public function covers(int $productId): bool
    {
        return $this->all_products || $this->products->contains('id', $productId);
    }

    /**
     * A number from the settings; null when it is not set.
     */
    public function setting(string $key): ?int
    {
        $value = $this->settings[$key] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }
}
