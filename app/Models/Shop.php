<?php

namespace App\Models;

use App\Enums\ShopRole;
use Database\Factories\ShopFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string|null $phone
 * @property string|null $address
 * @property string|null $city
 * @property array<string, mixed>|null $settings
 * @property int $order_seq
 */
#[Fillable(['name', 'phone', 'address', 'city', 'settings'])]
class Shop extends Model
{
    /** @use HasFactory<ShopFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'order_seq' => 'integer',
        ];
    }

    /**
     * @return HasMany<ShopMember, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(ShopMember::class);
    }

    public function addMember(User $user, ShopRole $role): ShopMember
    {
        return $this->members()->firstOrCreate(['user_id' => $user->id], ['role' => $role]);
    }
}
