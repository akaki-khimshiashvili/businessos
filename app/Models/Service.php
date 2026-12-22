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
 * One of a clinic's services: what it is, what it costs and how long the visit takes.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $name
 * @property string|null $category
 * @property string|null $description
 * @property int|null $price Minor units; null: price on request
 * @property bool $price_from The price is where it starts ("from 50 ₾")
 * @property int $duration_minutes
 * @property bool $is_active
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'name', 'category', 'description', 'price', 'price_from', 'duration_minutes', 'is_active'])]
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
            'price_from' => 'boolean',
            'duration_minutes' => 'integer',
            'is_active' => 'boolean',
        ];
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
