<?php

namespace App\Models;

use App\Enums\LeadLevel;
use App\Enums\LeadSignal;
use App\Enums\LeadStage;
use App\Enums\ShopType;
use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\ShopScope;
use Database\Factories\LeadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One time a person came to an online shop to buy: what they showed on the way (see LeadSignal), how likely they are to
 * order (see LeadRanker) and whether they did. The latest one is "current". Kept up to date by ShopLeads.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $customer_id
 * @property int|null $chat_conversation_id
 * @property bool $is_current
 * @property array<string, array{at: string, comment?: bool}> $signals LeadSignal value => when they last showed it (moved later by the time the shop kept them waiting)
 * @property LeadLevel $level
 * @property LeadStage $stage
 * @property int $score 0–100, only for ordering the list: owners see the level
 * @property int $message_score The score right after their last message, to tell when it is cooling
 * @property int $peak_score
 * @property 'up'|'down'|null $trend
 * @property bool $dropped Said no, or was never a buyer (a job seeker, spam)
 * @property int $buyer_messages
 * @property int $longest_wait Minutes: the longest the shop let them wait for an answer
 * @property Carbon $started_at
 * @property Carbon $last_buyer_at
 * @property Carbon|null $waiting_since The first message the shop has not answered yet
 * @property Carbon|null $hot_told_at When the team was told they are hot (once per lead)
 * @property Carbon|null $ordered_at
 * @property int|null $order_id
 * @property-read Customer $customer
 */
#[Fillable([
    'shop_id', 'customer_id', 'chat_conversation_id', 'is_current', 'signals', 'level', 'stage', 'score', 'message_score', 'peak_score', 'trend',
    'dropped', 'buyer_messages', 'longest_wait', 'started_at', 'last_buyer_at', 'waiting_since', 'hot_told_at', 'ordered_at', 'order_id',
])]
class Lead extends Model
{
    /** @use HasFactory<LeadFactory> */
    use BelongsToShop, HasFactory, Prunable;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_current' => true, 'signals' => '[]', 'level' => 'cold', 'stage' => 'asking', 'score' => 0, 'message_score' => 0, 'peak_score' => 0,
        'dropped' => false, 'buyer_messages' => 0, 'longest_wait' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_current' => 'boolean',
            'signals' => 'array',
            'level' => LeadLevel::class,
            'stage' => LeadStage::class,
            'dropped' => 'boolean',
            'started_at' => 'datetime',
            'last_buyer_at' => 'datetime',
            'waiting_since' => 'datetime',
            'hot_told_at' => 'datetime',
            'ordered_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function has(LeadSignal $signal): bool
    {
        return isset($this->signals[$signal->value]);
    }

    /**
     * Still deciding: the latest request, without an order.
     *
     * @param  Builder<Lead>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->where('leads.is_current', true)->whereNull('leads.ordered_at');
    }

    /**
     * Was interested, was answered, and has not written since for as long as such a shop's buyers usually take (config
     * businessos.leads.quiet_after_hours).
     *
     * @param  Builder<Lead>  $query
     */
    public function scopeQuiet(Builder $query, ShopType $type): void
    {
        $query->open()
            ->where('leads.peak_score', '>=', (int) config('businessos.leads.warm'))
            ->where('leads.dropped', false)
            ->whereNull('leads.waiting_since')
            ->where('leads.last_buyer_at', '<', now()->subHours($type->leadSetting('quiet_after_hours')));
    }

    /**
     * Kept as long as the empty record of a chat (config businessos.legal.retention.chat_months).
     *
     * @return Builder<Lead>
     */
    public function prunable(): Builder
    {
        return static::withoutGlobalScope(ShopScope::class)->where('last_buyer_at', '<', now()->subMonths((int) config('businessos.legal.retention.chat_months')));
    }
}
