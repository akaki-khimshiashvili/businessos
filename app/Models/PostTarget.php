<?php

namespace App\Models;

use App\Enums\ChannelProvider;
use Database\Factories\PostTargetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One account a post goes to, with how it went there.
 *
 * Belongs to the shop through its post (no shop_id of its own): it is only ever reached through a post.
 *
 * @property int $id
 * @property int $post_id
 * @property int|null $channel_connection_id
 * @property ChannelProvider $provider
 * @property string $account_name
 * @property string $status pending | published | failed
 * @property string|null $external_id The Instagram media id or Facebook post id
 * @property string|null $permalink Where to see it
 * @property string|null $error Why Meta refused, in its own words
 * @property Carbon|null $published_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Post $post
 * @property-read ChannelConnection|null $channelConnection
 */
#[Fillable(['post_id', 'channel_connection_id', 'provider', 'account_name', 'status', 'external_id', 'permalink', 'error', 'published_at'])]
class PostTarget extends Model
{
    /** @use HasFactory<PostTargetFactory> */
    use HasFactory;

    public const PENDING = 'pending';

    public const PUBLISHED = 'published';

    public const FAILED = 'failed';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provider' => ChannelProvider::class,
            'published_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Post, $this>
     */
    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }

    /**
     * @return BelongsTo<ChannelConnection, $this>
     */
    public function channelConnection(): BelongsTo
    {
        return $this->belongsTo(ChannelConnection::class);
    }
}
