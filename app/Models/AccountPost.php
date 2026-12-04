<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\AccountPostFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A post on one of the shop's Instagram accounts or Facebook Pages (made here or in Meta's apps), with the product it
 * shows. Buyers answer posts, share them or paste their links to ask about the product: this is how it is recognised.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $channel_connection_id
 * @property string $external_id Instagram media id or Facebook post id
 * @property string|null $shortcode The code in an Instagram link (instagram.com/p/<code>/)
 * @property string|null $permalink
 * @property string|null $caption
 * @property string|null $image_hash Fingerprint of the post's picture (ImageFingerprint)
 * @property int|null $product_id
 * @property string|null $product_source app | caption | photo | owner
 * @property Carbon|null $published_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Product|null $product
 * @property-read ChannelConnection $channelConnection
 */
#[Fillable(['shop_id', 'channel_connection_id', 'external_id', 'shortcode', 'permalink', 'caption', 'image_hash', 'product_id', 'product_source', 'published_at'])]
class AccountPost extends Model
{
    /** @use HasFactory<AccountPostFactory> */
    use BelongsToShop, HasFactory;

    /** Posted from here: the product the post was made from. */
    public const SOURCE_APP = 'app';

    /** The product's name is in the caption. */
    public const SOURCE_CAPTION = 'caption';

    /** The post's picture is the product's photo. */
    public const SOURCE_PHOTO = 'photo';

    /** Chosen by the owner: kept whatever the automatic checks find. */
    public const SOURCE_OWNER = 'owner';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['published_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<ChannelConnection, $this>
     */
    public function channelConnection(): BelongsTo
    {
        return $this->belongsTo(ChannelConnection::class);
    }

    /**
     * The code in an Instagram post or reel link ("instagram.com/p/C9xYz/" → "C9xYz"); null for other links.
     */
    public static function shortcodeOf(?string $url): ?string
    {
        if ($url === null || preg_match('~instagram\.com/(?:[\w.]+/)?(?:p|reel|reels|tv)/([A-Za-z0-9_-]{5,64})~i', $url, $match) !== 1) {
            return null;
        }

        return $match[1];
    }
}
