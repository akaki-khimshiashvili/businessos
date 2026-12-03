<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Services\Ads\MetaAdsClient;
use Database\Factories\AdAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The shop's Meta ad account: its ads and their daily results are read from Meta's Marketing API (see AdSync).
 *
 * A demo account (made from the Ads page) holds made-up ads for the shop's own products and never calls Meta.
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $connected_by
 * @property string $external_id "act_…"
 * @property string $name
 * @property string $currency What Meta bills the account in; spend is kept in its minor units
 * @property string|null $access_token
 * @property Carbon|null $token_expires_at
 * @property list<string>|null $permissions What the owner's Facebook login granted; null when not known yet
 * @property string $status active | error
 * @property string|null $last_error
 * @property Carbon|null $synced_at
 * @property bool $is_demo
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'connected_by', 'external_id', 'name', 'currency', 'access_token', 'token_expires_at', 'permissions', 'status', 'last_error', 'synced_at', 'is_demo'])]
#[Hidden(['access_token'])]
class AdAccount extends Model
{
    /** @use HasFactory<AdAccountFactory> */
    use BelongsToShop, HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ERROR = 'error';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'permissions' => 'array',
            'synced_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    /**
     * @return HasMany<Ad, $this>
     */
    public function ads(): HasMany
    {
        return $this->hasMany(Ad::class);
    }

    /**
     * The permissions the app asks for that the owner's login did not grant (none for a demo, or when not known).
     *
     * @return list<string>
     */
    public function missingPermissions(): array
    {
        if ($this->is_demo || $this->permissions === null) {
            return [];
        }

        return array_values(array_diff(MetaAdsClient::SCOPES, $this->permissions));
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }
}
