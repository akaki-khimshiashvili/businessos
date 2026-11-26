<?php

namespace App\Models;

use App\Enums\Theme;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $phone
 * @property string $password
 * @property Carbon|null $email_verified_at
 * @property string $locale
 * @property Theme $theme
 * @property int $failed_login_attempts
 * @property Carbon|null $locked_until
 * @property Carbon|null $terms_accepted_at
 * @property string|null $terms_version
 * @property bool $is_admin Operator of BusinessOS itself (admin panel); never mass-assignable.
 */
#[Fillable(['name', 'email', 'phone', 'password', 'locale', 'theme', 'terms_accepted_at', 'terms_version'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Mirrors the column defaults so a freshly created model has them without a reload.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'locale' => 'ka',
        'theme' => 'system',
        'failed_login_attempts' => 0,
        'is_admin' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'locked_until' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'password' => 'hashed',
            'theme' => Theme::class,
            'is_admin' => 'boolean',
        ];
    }

    /**
     * @return HasMany<ShopMember, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(ShopMember::class);
    }

    /**
     * @return BelongsToMany<Shop, $this>
     */
    public function shops(): BelongsToMany
    {
        return $this->belongsToMany(Shop::class, 'shop_members')->withPivot('role')->withTimestamps();
    }

    /**
     * @return HasMany<TrustedDevice, $this>
     */
    public function trustedDevices(): HasMany
    {
        return $this->hasMany(TrustedDevice::class);
    }

    public function hasVerifiedEmail(): bool
    {
        return $this->email_verified_at !== null;
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }
}
