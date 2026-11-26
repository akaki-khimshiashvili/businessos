<?php

namespace App\Models;

use App\Enums\AuthEventType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Append-only audit log of authentication activity.
 *
 * @property int $id
 * @property int|null $user_id
 * @property int|null $shop_id
 * @property AuthEventType $type
 * @property string|null $identifier
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property array<string, mixed>|null $meta
 * @property Carbon $created_at
 */
#[Fillable(['user_id', 'shop_id', 'type', 'identifier', 'ip_address', 'user_agent', 'meta'])]
class AuthEvent extends Model
{
    use Prunable;

    public const UPDATED_AT = null;

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => AuthEventType::class,
            'meta' => 'array',
        ];
    }

    /**
     * The sign-in and security log (config businessos.legal.retention.security_log_months).
     *
     * @return Builder<AuthEvent>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subMonths((int) config('businessos.legal.retention.security_log_months')));
    }
}
