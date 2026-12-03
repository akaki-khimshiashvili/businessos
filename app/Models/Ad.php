<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\AdFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One ad of the shop's ad account, with the product it shows when the app recognised it.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $ad_account_id
 * @property string $external_id Meta's ad id (also what chats started from it carry)
 * @property string $name
 * @property string|null $campaign_external_id
 * @property string|null $campaign_name
 * @property string|null $adset_name
 * @property string|null $status ACTIVE, PAUSED… (Meta's effective status)
 * @property string|null $thumbnail_url
 * @property string|null $body The ad's text
 * @property int|null $product_id
 * @property Carbon|null $started_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'ad_account_id', 'external_id', 'name', 'campaign_external_id', 'campaign_name', 'adset_name', 'status', 'thumbnail_url', 'body', 'product_id', 'started_at'])]
class Ad extends Model
{
    /** @use HasFactory<AdFactory> */
    use BelongsToShop, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['started_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<AdAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(AdAccount::class, 'ad_account_id');
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return HasMany<AdInsight, $this>
     */
    public function insights(): HasMany
    {
        return $this->hasMany(AdInsight::class);
    }
}
