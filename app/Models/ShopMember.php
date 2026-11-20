<?php

namespace App\Models;

use App\Enums\ShopRole;
use Database\Factories\ShopMemberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Membership is queried across shops on purpose (to resolve which shops a user may enter),
 * so it does not use the BelongsToShop scope; policies check shop_id instead.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $user_id
 * @property ShopRole $role
 */
#[Fillable(['shop_id', 'user_id', 'role'])]
class ShopMember extends Model
{
    /** @use HasFactory<ShopMemberFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => ShopRole::class,
        ];
    }

    /**
     * @return BelongsTo<Shop, $this>
     */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
