<?php

namespace App\Models;

use App\Enums\AuthCodePurpose;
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
 * @property AuthCodePurpose $purpose
 * @property string $code_hash
 * @property int $attempts
 * @property Carbon $expires_at
 * @property Carbon|null $consumed_at
 * @property Carbon $created_at
 */
#[Fillable(['user_id', 'purpose', 'code_hash', 'expires_at'])]
#[Hidden(['code_hash'])]
class AuthCode extends Model
{
    use Prunable;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'purpose' => AuthCodePurpose::class,
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Login codes, a day after they expire (config businessos.legal.retention.auth_code_hours).
     *
     * @return Builder<AuthCode>
     */
    public function prunable(): Builder
    {
        return static::query()->where('expires_at', '<', now()->subHours((int) config('businessos.legal.retention.auth_code_hours')));
    }
}
