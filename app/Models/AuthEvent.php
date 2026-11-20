<?php

namespace App\Models;

use App\Enums\AuthEventType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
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
    public const UPDATED_AT = null;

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
}
