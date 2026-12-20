<?php

namespace App\Models;

use App\Enums\ShopRole;
use App\Enums\StaffPermission;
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
 * @property string|null $greeted_on The clinic date (Y-m-d) of the last daily greeting a doctor saw
 * @property array<string, bool>|null $permissions What the owner lets this person do; null: the defaults
 */
#[Fillable(['shop_id', 'user_id', 'role', 'permissions'])]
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
            'permissions' => 'array',
        ];
    }

    /**
     * Whether this person may do it: owners always; staff and doctors as the owner switched it (the default when never chosen).
     * A doctor has only their own switches: their visits, handing visits over and, as an extra, chats.
     */
    public function allows(StaffPermission $permission): bool
    {
        return $this->permissionMap()[$permission->value];
    }

    /**
     * Every permission with its state for this person.
     *
     * @return array<string, bool>
     */
    public function permissionMap(): array
    {
        if ($this->role === ShopRole::Owner) {
            return array_map(fn (): bool => true, StaffPermission::defaults());
        }

        return StaffPermission::resolve($this->permissions, $this->role);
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
