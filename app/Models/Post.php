<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\PostFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * A post for the shop's Instagram account and/or Facebook Page: photos and a caption, published now or at a set time.
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $product_id The first product labelled on its photos
 * @property int|null $created_by
 * @property string $caption
 * @property list<array{path: string, width: int, height: int, productIds?: list<int>}> $media JPEG photos in order (more than one = a carousel), each with the products it shows
 * @property string $status scheduled | publishing | published | partly | failed
 * @property Carbon|null $scheduled_at When it goes out; null = right away
 * @property Carbon|null $published_at When the last account finished
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Product|null $product
 * @property-read Collection<int, PostTarget> $targets
 */
#[Fillable(['shop_id', 'product_id', 'created_by', 'caption', 'media', 'status', 'scheduled_at', 'published_at'])]
class Post extends Model
{
    /** @use HasFactory<PostFactory> */
    use BelongsToShop, HasFactory;

    public const SCHEDULED = 'scheduled';

    public const PUBLISHING = 'publishing';

    public const PUBLISHED = 'published';

    /** Went out on some accounts, not on others. */
    public const PARTLY = 'partly';

    public const FAILED = 'failed';

    /** Instagram's limit for one carousel. */
    public const MAX_PHOTOS = 10;

    /** Instagram's caption limit. */
    public const MAX_CAPTION = 2200;

    /** Instagram's hashtag limit for one post. */
    public const MAX_HASHTAGS = 5;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'media' => 'array',
            'scheduled_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<PostTarget, $this>
     */
    public function targets(): HasMany
    {
        return $this->hasMany(PostTarget::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * What each photo shows, as AccountPost::productTags() has it. Products deleted since are left out.
     *
     * @return list<array{productId: int, photo: int}>
     */
    public function productTags(): array
    {
        $tags = [];

        foreach ($this->media as $photo => $item) {
            foreach ($item['productIds'] ?? [] as $productId) {
                $tags[] = ['productId' => (int) $productId, 'photo' => $photo];
            }
        }

        if ($tags === [] && $this->product_id !== null) {
            $tags[] = ['productId' => $this->product_id, 'photo' => 0];
        }

        $existing = $tags === [] ? [] : Product::query()->whereKey(array_column($tags, 'productId'))->pluck('id')->all();

        return array_values(array_filter($tags, fn (array $tag): bool => in_array($tag['productId'], $existing, true)));
    }

    /**
     * Sums up the accounts' results once none is waiting any more.
     */
    public function settle(): void
    {
        $statuses = $this->targets()->pluck('status');

        if ($statuses->contains(PostTarget::PENDING)) {
            return;
        }

        $published = $statuses->filter(fn (string $status): bool => $status === PostTarget::PUBLISHED)->count();

        $this->update([
            'status' => match (true) {
                $published === $statuses->count() => self::PUBLISHED,
                $published === 0 => self::FAILED,
                default => self::PARTLY,
            },
            'published_at' => $published > 0 ? now() : null,
        ]);
    }

    /**
     * Deletes the photos with the post.
     */
    protected static function booted(): void
    {
        static::deleted(function (Post $post): void {
            Storage::disk(config('filesystems.default'))->delete(array_column($post->media, 'path'));
        });
    }
}
