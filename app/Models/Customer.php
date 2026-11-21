<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $shop_id
 * @property string $name
 * @property string|null $phone E.164, unique per shop
 * @property string|null $instagram_handle
 * @property string|null $facebook_id
 * @property string|null $city
 * @property string|null $address
 * @property string|null $notes
 * @property int $refused_count Deliveries this customer refused or returned
 * @property int $total_spent Tetri
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'name', 'phone', 'instagram_handle', 'facebook_id', 'city', 'address', 'notes'])]
class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use BelongsToShop, HasFactory;

    /**
     * Refusing this many deliveries marks a customer as risky.
     */
    public const RISKY_REFUSALS = 2;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'refused_count' => 'integer',
            'total_spent' => 'integer',
        ];
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function isRisky(): bool
    {
        return $this->refused_count >= self::RISKY_REFUSALS;
    }

    /**
     * Matches name, Instagram handle or phone. Phone search ignores spaces and the +995 prefix.
     *
     * @param  Builder<Customer>  $query
     */
    public function scopeSearch(Builder $query, ?string $term): void
    {
        $term = trim((string) $term);

        if ($term === '') {
            return;
        }

        $like = '%'.addcslashes(mb_strtolower(ltrim($term, '@')), '%_\\').'%';
        $digits = preg_replace('/\D+/', '', $term) ?? '';

        if (str_starts_with($digits, '995') && strlen($digits) > 3) {
            $digits = substr($digits, 3);
        }

        $query->where(function (Builder $query) use ($like, $digits): void {
            $query->whereRaw('lower(name) like ?', [$like])
                ->orWhereRaw('lower(instagram_handle) like ?', [$like]);

            if (strlen($digits) >= 3) {
                $query->orWhere('phone', 'like', '%'.$digits.'%');
            }
        });
    }
}
