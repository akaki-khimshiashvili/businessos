<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property string|null $ip_address
 * @property Carbon $created_at
 */
#[Fillable(['user_id', 'token_hash', 'expires_at', 'ip_address'])]
#[Hidden(['token_hash'])]
class PasswordResetToken extends Model
{
    use Prunable;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isUsable(): bool
    {
        return $this->used_at === null && $this->expires_at->isFuture();
    }

    /**
     * Password reset links, a day after they expire (config businessos.legal.retention.auth_code_hours).
     *
     * @return Builder<PasswordResetToken>
     */
    public function prunable(): Builder
    {
        return static::query()->where('expires_at', '<', now()->subHours((int) config('businessos.legal.retention.auth_code_hours')));
    }
}
