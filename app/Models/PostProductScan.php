<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\PostProductScanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A read of an Instagram account's or Facebook Page's latest posts for the products they sell, so the owner can add
 * them to the catalog in one go. The photos it keeps live on the private disk under post-scans/{shop}/{scan}.
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $user_id
 * @property int $channel_connection_id
 * @property list<string>|null $post_ids The posts the owner chose to read; null reads the latest POST_LIMIT posts
 * @property string $status reading | ready | failed
 * @property int $posts_read
 * @property list<array{key: string, postIds: list<string>, permalink: string|null, photoChoices: list<string>, photos: list<int>, name: string, nameEn: string|null, price: int|null, sizes: list<string>, colors: list<string>, category: string|null, description: string|null, existingProductId: int|null, addedProductId: int|null}>|null $items Every photo of the item's posts (photoChoices, stored paths) and the indexes of the ones chosen by default, main first (photos)
 * @property bool $by_ai Whether Claude read the posts (else simple patterns did)
 * @property string|null $error
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read ChannelConnection $channelConnection
 */
#[Fillable(['shop_id', 'user_id', 'channel_connection_id', 'post_ids', 'status', 'posts_read', 'items', 'by_ai', 'error'])]
class PostProductScan extends Model
{
    /** @use HasFactory<PostProductScanFactory> */
    use BelongsToShop, HasFactory;

    public const READING = 'reading';

    public const READY = 'ready';

    public const FAILED = 'failed';

    /** How many of the latest posts are read. */
    public const POST_LIMIT = 50;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'items' => 'array',
            'post_ids' => 'array',
            'by_ai' => 'boolean',
            'posts_read' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<ChannelConnection, $this>
     */
    public function channelConnection(): BelongsTo
    {
        return $this->belongsTo(ChannelConnection::class);
    }

    /**
     * Where the scan keeps its photos on the private disk.
     */
    public function folder(): string
    {
        return "post-scans/{$this->shop_id}/{$this->id}";
    }
}
