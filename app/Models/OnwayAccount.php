<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\OnwayAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The Onway.ge courier account of a shop: the API login (kept encrypted, the key never goes to the browser) and where
 * Onway collects the parcels.
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $connected_by
 * @property string $username
 * @property string $api_key
 * @property string $pickup_name
 * @property string $pickup_phone
 * @property string $pickup_city
 * @property int|null $pickup_city_id Onway's id of that city (from_city_id)
 * @property string $pickup_address
 * @property string|null $pickup_company Only for legal entities
 * @property string $status active | error
 * @property string|null $last_error
 * @property bool|null $invoice_enabled Whether Onway bills the account by invoice (null: not checked yet)
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'connected_by', 'username', 'api_key', 'pickup_name', 'pickup_phone', 'pickup_city', 'pickup_city_id', 'pickup_address', 'pickup_company', 'status', 'invoice_enabled', 'last_error'])]
#[Hidden(['username', 'api_key'])]
class OnwayAccount extends Model
{
    /** @use HasFactory<OnwayAccountFactory> */
    use BelongsToShop, HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ERROR = 'error';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'username' => 'encrypted',
            'api_key' => 'encrypted',
            'invoice_enabled' => 'boolean',
            'pickup_city_id' => 'integer',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * Whether the account is set up completely: its login works and Onway's id of the pickup city is known.
     */
    public function isComplete(): bool
    {
        return $this->isActive() && $this->pickup_city_id !== null;
    }
}
