<?php

namespace App\Models;

use App\Enums\CustomerEventType;
use App\Enums\CustomerSegment;
use App\Enums\CustomerStage;
use App\Enums\LeadLevel;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Models\Concerns\BelongsToShop;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $shop_id
 * @property string $name
 * @property CustomerStage $stage Lead until they buy
 * @property OrderChannel|null $source_channel Where a lead first wrote from
 * @property string|null $phone E.164, unique per shop
 * @property string|null $instagram_handle
 * @property string|null $facebook_id
 * @property string|null $city
 * @property string|null $address
 * @property string|null $notes
 * @property int $refused_count Deliveries this customer refused or returned
 * @property Carbon|null $blacklisted_at On the shop's blacklist: the AI assistant never answers them
 * @property string|null $blacklist_reason Why, in the owner's words
 * @property int|null $blacklisted_by
 * @property int $total_spent Tetri
 * @property Carbon|null $last_contacted_at Last pasted chat from this person
 * @property LeadLevel|null $lead_level How interested they are (see LeadScoring); null until anything says so
 * @property string|null $lead_reason What they want, in a few words
 * @property bool $lead_by_person Someone from the team set the level: automatic signals leave it alone
 * @property Carbon|null $lead_updated_at When the level or its reason last changed
 * @property Carbon|null $converted_at When a lead became a customer
 * @property Carbon|null $history_erased_at The clinic's owner deleted all their data: visits from before it leave no ServiceRecord
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'name', 'stage', 'source_channel', 'phone', 'instagram_handle', 'facebook_id', 'city', 'address', 'notes', 'last_contacted_at'])]
class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use BelongsToShop, HasFactory;

    /**
     * Refusing this many deliveries marks a customer as risky.
     */
    public const RISKY_REFUSALS = 2;

    /**
     * People added by hand are customers; chats create leads explicitly.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'stage' => 'customer',
    ];

    /**
     * Remembers when a lead became a customer, however it happened (an order, or someone from the team).
     */
    protected static function booted(): void
    {
        static::updating(function (Customer $customer): void {
            if (! $customer->isDirty('stage')) {
                return;
            }

            $customer->converted_at = $customer->stage === CustomerStage::Customer ? now() : null;
        });

        static::created(function (Customer $customer): void {
            $customer->remember(CustomerEventType::Joined);
        });

        static::updated(function (Customer $customer): void {
            $level = $customer->lead_level;

            // Everyone who only said hello to a shop starts cold: not worth a line.
            $startsCold = $level === LeadLevel::Cold && $customer->getOriginal('lead_level') === null;

            if ($level !== null && ! $startsCold && ($customer->wasChanged(['lead_level', 'lead_by_person']) || ($level !== LeadLevel::None && $customer->wasChanged('lead_reason')))) {
                $customer->remember(CustomerEventType::fromLevel($level), in_array($level, [LeadLevel::None, LeadLevel::Cold], true) ? null : $customer->lead_reason);
            }

            if ($customer->wasChanged('stage')) {
                $customer->remember($customer->isLead() ? CustomerEventType::BackToLead : CustomerEventType::Client);
            }

            if ($customer->wasChanged('blacklisted_at')) {
                $customer->isBlacklisted()
                    ? $customer->remember(CustomerEventType::Blacklisted, $customer->blacklist_reason)
                    : $customer->remember(CustomerEventType::Unblacklisted);
            }
        });
    }

    /**
     * Adds a line to the person's history.
     */
    private function remember(CustomerEventType $type, ?string $detail = null): void
    {
        CustomerEvent::query()->create([
            'shop_id' => $this->shop_id,
            'customer_id' => $this->id,
            'type' => $type,
            'detail' => $detail,
            'user_id' => auth('web')->id(),
            'occurred_at' => now(),
        ]);
    }

    /**
     * @return HasMany<CustomerEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(CustomerEvent::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'stage' => CustomerStage::class,
            'source_channel' => OrderChannel::class,
            'refused_count' => 'integer',
            'blacklisted_at' => 'datetime',
            'total_spent' => 'integer',
            'last_contacted_at' => 'datetime',
            'lead_level' => LeadLevel::class,
            'lead_by_person' => 'boolean',
            'lead_updated_at' => 'datetime',
            'converted_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * @return HasMany<ChatConversation, $this>
     */
    public function conversations(): HasMany
    {
        return $this->hasMany(ChatConversation::class);
    }

    public function isLead(): bool
    {
        return $this->stage === CustomerStage::Lead;
    }

    /**
     * Where the person stands, as screens and filters show it: a customer, else a hot, warm or (online shops) cold lead, else nothing.
     *
     * @return 'customer'|'hot'|'warm'|'cold'|null
     */
    public function leadStatus(): ?string
    {
        if (! $this->isLead()) {
            return 'customer';
        }

        return match ($this->lead_level) {
            LeadLevel::Hot => 'hot',
            LeadLevel::Warm => 'warm',
            LeadLevel::Cold => 'cold',
            default => null,
        };
    }

    public function isRisky(): bool
    {
        return $this->refused_count >= self::RISKY_REFUSALS;
    }

    public function isBlacklisted(): bool
    {
        return $this->blacklisted_at !== null;
    }

    /**
     * Puts the person on the shop's blacklist: the AI assistant stops answering every chat of theirs (now and later
     * ones, see ChatConversation::followCustomerBlacklist) and the team answers whenever it likes.
     */
    public function blacklist(User $by, ?string $reason = null): void
    {
        $this->forceFill([
            'blacklisted_at' => $this->blacklisted_at ?? now(),
            'blacklisted_by' => $this->blacklisted_by ?? $by->id,
            'blacklist_reason' => $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 300) : $this->blacklist_reason,
        ])->save();

        $this->conversations()->whereNull('ai_blocked_at')->whereNotNull('channel_connection_id')->get()
            ->each(function (ChatConversation $conversation) use ($by): void {
                $conversation->blockFromAi($by);
                $conversation->save();
            });
    }

    /**
     * Off the blacklist: the AI assistant may answer this person again (their chats leave "Blocked from AI").
     */
    public function removeFromBlacklist(): void
    {
        $this->forceFill(['blacklisted_at' => null, 'blacklisted_by' => null, 'blacklist_reason' => null])->save();

        $this->conversations()->whereNotNull('ai_blocked_at')->get()
            ->each(function (ChatConversation $conversation): void {
                $conversation->unblockFromAi();
                $conversation->save();
            });
    }

    /**
     * Leads at this level (the same rule as leadStatus(): someone who became a customer is no longer hot or warm).
     *
     * @param  Builder<Customer>  $query
     */
    public function scopeLeadAt(Builder $query, LeadLevel $level): void
    {
        $query->where('customers.stage', CustomerStage::Lead)->where('customers.lead_level', $level);
    }

    /**
     * "Write to them": a hot lead, not blacklisted, with no contact in the last 24 hours.
     *
     * @param  Builder<Customer>  $query
     */
    public function scopeToWriteTo(Builder $query): void
    {
        $query->leadAt(LeadLevel::Hot)
            ->whereNull('customers.blacklisted_at')
            ->where('customers.last_contacted_at', '<', now()->subDay());
    }

    /**
     * @param  Builder<Customer>  $query
     */
    public function scopeBlacklisted(Builder $query): void
    {
        $query->whereNotNull('blacklisted_at');
    }

    /**
     * Buyers in a segment (see CustomerSegment::of), judged by their orders that ended in a sale or are still open.
     *
     * @param  Builder<Customer>  $query
     */
    public function scopeInSegment(Builder $query, CustomerSegment $segment, ?CarbonInterface $now = null): void
    {
        $now = CarbonImmutable::instance($now ?? now());
        $activeSince = $now->subDays(CustomerSegment::activeDays());
        $lostBefore = $now->subDays(CustomerSegment::lostAfterDays());

        $buyers = Order::query()
            ->whereNotNull('customer_id')
            ->whereNotIn('status', OrderStatus::notSold())
            ->select('customer_id')
            ->groupBy('customer_id');

        match ($segment) {
            CustomerSegment::New => $buyers->havingRaw('count(*) = 1')->havingRaw('max(created_at) >= ?', [$activeSince]),
            CustomerSegment::Returning => $buyers->havingRaw('count(*) between 2 and ?', [CustomerSegment::loyalOrders() - 1])->havingRaw('max(created_at) >= ?', [$activeSince]),
            CustomerSegment::Loyal => $buyers->havingRaw('count(*) >= ?', [CustomerSegment::loyalOrders()])->havingRaw('max(created_at) >= ?', [$activeSince]),
            CustomerSegment::Slipping => $buyers->havingRaw('max(created_at) < ?', [$activeSince])->havingRaw('max(created_at) >= ?', [$lostBefore]),
            CustomerSegment::Lost => $buyers->havingRaw('max(created_at) < ?', [$lostBefore]),
        };

        $query->whereIn('customers.id', $buyers);
    }

    /**
     * Matches name, Instagram handle or phone. Phone search ignores spaces and the +995 prefix.
     *
     * @param  Builder<Customer>  $query
     */
    public function scopeSearch(Builder $query, ?string $term): void
    {
        $term = trim((string) $term);

        if ($term === '') {
            return;
        }

        $like = '%'.addcslashes(mb_strtolower(ltrim($term, '@')), '%_\\').'%';
        $digits = preg_replace('/\D+/', '', $term) ?? '';

        if (str_starts_with($digits, '995') && strlen($digits) > 3) {
            $digits = substr($digits, 3);
        }

        $query->where(function (Builder $query) use ($like, $digits): void {
            $query->whereRaw('lower(name) like ?', [$like])
                ->orWhereRaw('lower(instagram_handle) like ?', [$like]);

            if (strlen($digits) >= 3) {
                $query->orWhere('phone', 'like', '%'.$digits.'%');
            }
        });
    }
}
