<?php

namespace App\Models;

use App\Enums\CustomerEventType;
use App\Models\Concerns\BelongsToShop;
use Database\Factories\CustomerEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One line of a person's history: when they first wrote, how good a lead they were and why, when they became a client.
 * Written by the Customer model itself, whatever changed them (a chat, the AI, an order, someone from the team).
 *
 * @property int $id
 * @property int $shop_id
 * @property int $customer_id
 * @property CustomerEventType $type
 * @property string|null $detail What they wanted, or why they were blacklisted
 * @property int|null $user_id Who on the team did it; null when it happened by itself
 * @property Carbon $occurred_at
 * @property-read User|null $user
 */
#[Fillable(['shop_id', 'customer_id', 'type', 'detail', 'user_id', 'occurred_at'])]
class CustomerEvent extends Model
{
    /** @use HasFactory<CustomerEventFactory> */
    use BelongsToShop, HasFactory;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['type' => CustomerEventType::class, 'occurred_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
