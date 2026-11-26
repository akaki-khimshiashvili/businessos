<?php

namespace App\Models;

use App\Enums\Billing\ChargeKind;
use App\Enums\Billing\ChargeStatus;
use App\Enums\Plan;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One payment to BusinessOS through Flitt (a plan, its renewal, or extra AI chats). Not tenant-scoped, like Subscription.
 *
 * @property int $id
 * @property int|null $shop_id
 * @property int|null $user_id
 * @property string $order_id
 * @property ChargeKind $kind
 * @property Plan|null $plan
 * @property string|null $period
 * @property int|null $ai_chats
 * @property int $amount
 * @property string $currency
 * @property ChargeStatus $status
 * @property string|null $flitt_payment_id
 * @property string|null $card_mask
 * @property string|null $response_code
 * @property string|null $failure_reason
 * @property Carbon|null $paid_at
 * @property Carbon $created_at
 */
#[Fillable(['shop_id', 'user_id', 'order_id', 'kind', 'plan', 'period', 'ai_chats', 'amount', 'currency', 'status', 'flitt_payment_id', 'card_mask', 'response_code', 'failure_reason', 'paid_at'])]
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ChargeKind::class,
            'status' => ChargeStatus::class,
            'plan' => Plan::class,
            'amount' => 'integer',
            'ai_chats' => 'integer',
            'paid_at' => 'datetime',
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
