<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\OrderEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One entry in an order's timeline: who did what and when.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $order_id
 * @property string $type
 * @property array<string, mixed>|null $payload
 * @property int|null $actor_id
 * @property Carbon $created_at
 * @property-read User|null $actor
 */
#[Fillable(['shop_id', 'order_id', 'type', 'payload', 'actor_id', 'created_at'])]
class OrderEvent extends Model
{
    /** @use HasFactory<OrderEventFactory> */
    use BelongsToShop, HasFactory;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
