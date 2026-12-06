<?php

namespace App\Models;

use App\Enums\Billing\SubscriptionStatus;
use App\Enums\Currency;
use App\Enums\Plan;
use Database\Factories\SubscriptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A shop's paid plan (one per shop). Not tenant-scoped: Flitt's callbacks and the renewal job have no shop context.
 *
 * @property int $id
 * @property int $shop_id
 * @property Plan $plan
 * @property string $period
 * @property string $currency GEL, USD or EUR: what every charge of this subscription is made in.
 * @property SubscriptionStatus $status
 * @property Carbon $current_period_ends_at
 * @property Plan|null $pending_plan
 * @property string|null $pending_period
 * @property bool $cancel_at_period_end
 * @property string|null $card_token
 * @property string|null $card_mask
 * @property string|null $card_type
 * @property int $failed_attempts
 * @property Carbon|null $next_attempt_at
 * @property Carbon|null $lapse_announced_for The paid period end whose lapse the owner was already told about.
 * @property Carbon $created_at
 */
#[Fillable(['shop_id', 'plan', 'period', 'currency', 'status', 'current_period_ends_at', 'pending_plan', 'pending_period', 'cancel_at_period_end', 'card_token', 'card_mask', 'card_type', 'failed_attempts', 'next_attempt_at'])]
#[Hidden(['card_token'])]
class Subscription extends Model
{
    /** @use HasFactory<SubscriptionFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'cancel_at_period_end' => false,
        'failed_attempts' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'plan' => Plan::class,
            'pending_plan' => Plan::class,
            'status' => SubscriptionStatus::class,
            'current_period_ends_at' => 'datetime',
            'next_attempt_at' => 'datetime',
            'lapse_announced_for' => 'datetime',
            'cancel_at_period_end' => 'boolean',
            'card_token' => 'encrypted',
            'failed_attempts' => 'integer',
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
     * Whether the AI assistant works: only while the paid period lasts. A renewal that has not gone through by the end
     * of the period turns the AI off (orders, chats and everything else keep working) until a payment succeeds.
     */
    public function givesAi(): bool
    {
        return $this->status !== SubscriptionStatus::Expired && $this->current_period_ends_at->isFuture();
    }

    /**
     * When the saved card is charged for the next period: a day before the paid period ends.
     */
    public function renewsAt(): Carbon
    {
        return $this->current_period_ends_at->copy()->subHours((int) config('businessos.billing.renew_hours_before'));
    }

    public function paysYearly(): bool
    {
        return $this->period === 'yearly';
    }

    /**
     * What one period of the given plan costs, in minor units of the currency.
     */
    public static function priceOf(Plan $plan, string $period, ?Currency $currency = null): int
    {
        return $period === 'yearly' ? $plan->yearlyPrice($currency) : $plan->monthlyPrice($currency);
    }

    public function billingCurrency(): Currency
    {
        return Currency::tryFrom((string) $this->currency) ?? Currency::Gel;
    }

    /**
     * The plan the next renewal charges for: a cheaper plan chosen mid-period starts then.
     */
    public function renewalPlan(): Plan
    {
        return $this->pending_plan ?? $this->plan;
    }

    public function renewalPeriod(): string
    {
        return $this->pending_period ?? $this->period;
    }

    /**
     * Monthly recurring revenue from this subscription, in minor units of its currency (a yearly plan counts a twelfth).
     */
    public function monthlyValue(): int
    {
        return $this->paysYearly() ? intdiv($this->plan->yearlyPrice($this->billingCurrency()), 12) : $this->plan->monthlyPrice($this->billingCurrency());
    }
}
