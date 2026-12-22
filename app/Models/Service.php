<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\ServiceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * One of a clinic's services: what it is, what it costs and how long the visit takes. A group of services is one too
 * (see items()): it has its own price, length and people, and is booked as a single visit.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $name
 * @property string|null $category
 * @property string|null $description
 * @property int|null $price Minor units; null: price on request
 * @property int|null $sale_price Minor units, below the price; null: not on sale. The owner's alone, and it holds for every doctor.
 * @property int|null $sale_price Minor units, below the price; null: not on sale. The owner's alone, and it holds for every doctor.
 * @property bool $price_from The price is where it starts ("from 50 ₾")
 * @property int $duration_minutes
 * @property bool $is_active
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'name', 'category', 'description', 'price', 'sale_price', 'price_from', 'duration_minutes', 'is_active'])]
class Service extends Model
{
    /** @use HasFactory<ServiceFactory> */
    use BelongsToShop, HasFactory;

    /**
     * Same as the column defaults.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'price_from' => false,
        'duration_minutes' => 30,
        'is_active' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'sale_price' => 'integer',
            'price_from' => 'boolean',
            'duration_minutes' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * The services inside a group, in the owner's order. Empty for an ordinary service.
     *
     * @return BelongsToMany<Service, $this>
     */
    public function items(): BelongsToMany
    {
        return $this->belongsToMany(Service::class, 'service_group_items', 'group_id', 'service_id')->withPivot('position')->orderByPivot('position');
    }

    /**
     * The names of a group's services ("what is included"); empty for an ordinary service.
     *
     * @return list<string>
     */
    public function includedNames(): array
    {
        return array_values($this->loadMissing('items')->items->map(fn (Service $item): string => $item->name)->all());
    }

    public function isOnSale(): bool
    {
        return $this->sale_price !== null && $this->price !== null && $this->sale_price < $this->price;
    }

    /**
     * What it costs today: the sale price while there is one.
     */
    public function currentPrice(): ?int
    {
        return $this->isOnSale() ? $this->sale_price : $this->price;
    }

    /**
     * @return BelongsToMany<Doctor, $this>
     */
    public function doctors(): BelongsToMany
    {
        return $this->belongsToMany(Doctor::class, 'doctor_service')->withPivot('duration_minutes', 'price', 'note');
    }

    /**
     * Services in the order the owner created them (oldest first), grouped by category: the category made first comes
     * first, services without a category last.
     *
     * @param  Collection<int, Service>  $services  Already ordered by id.
     * @return Collection<int, Service>
     */
    public static function inOwnerOrder(Collection $services): Collection
    {
        $rank = $services->pluck('category')->filter(fn (?string $category): bool => $category !== null && $category !== '')->unique()->values()->flip();

        return $services
            ->sortBy(fn (Service $service): int => ($service->category === null ? $rank->count() : ($rank->get($service->category) ?? $rank->count())) * 1_000_000 + $service->id)
            ->values();
    }
}
