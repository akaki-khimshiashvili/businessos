<?php

namespace App\Models;

use App\Enums\CustomerSegment;
use App\Enums\CustomerStage;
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
