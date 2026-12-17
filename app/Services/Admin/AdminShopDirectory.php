<?php

namespace App\Services\Admin;

use App\Enums\ShopRole;
use App\Models\Shop;
use App\Models\ShopMember;
use App\Models\Subscription;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the admin panel shows about shops. Reads across all shops, so it queries tables directly instead of the
 * tenant-scoped models (whose global scope only ever sees the current shop).
 */
class AdminShopDirectory
{
    /**
     * One row per shop for lists: owner, plan, subscription state and activity.
     *
     * @param  Collection<int, Shop>  $shops  with subscription and members.user loaded
     * @return list<array<string, mixed>>
     */
    public function rows(Collection $shops): array
    {
        $ids = $shops->pluck('id')->all();
        $orders = $this->countBy('orders', $ids);
        $recentOrders = $this->countBy('orders', $ids, now()->subDays(30));
        $aiReplies = DB::table('assistant_replies')->whereIn('shop_id', $ids)->where('created_at', '>=', now()->startOfMonth())
            ->where('from_credit', false)->groupBy('shop_id')->selectRaw('shop_id, count(*) as total')->pluck('total', 'shop_id');
        $lastOrderAt = DB::table('orders')->whereIn('shop_id', $ids)->groupBy('shop_id')->selectRaw('shop_id, max(created_at) as last')->pluck('last', 'shop_id');

        return $shops->map(function (Shop $shop) use ($orders, $recentOrders, $aiReplies, $lastOrderAt): array {
            $owner = $shop->members->first(fn (ShopMember $member): bool => $member->role === ShopRole::Owner)?->user;

            return [
                'id' => $shop->id,
                'name' => $shop->name,
                'city' => $shop->city,
                'owner' => $owner === null ? null : ['name' => $owner->name, 'email' => $owner->email],
                'members' => $shop->members->count(),
                ...$this->billing($shop),
                'orders' => (int) ($orders[$shop->id] ?? 0),
                'orders30d' => (int) ($recentOrders[$shop->id] ?? 0),
                'aiRepliesUsed' => (int) ($aiReplies[$shop->id] ?? 0),
                'aiRepliesAllowance' => $shop->aiRepliesPerMonth(),
                'lastOrderAt' => isset($lastOrderAt[$shop->id]) ? Carbon::parse($lastOrderAt[$shop->id])->diffForHumans() : null,
                'createdAt' => $shop->created_at?->format('j M Y'),
            ];
        })->all();
    }

    /**
     * The shop's plan as billing sees it.
     *
     * @return array{plan: string, period: string, status: string, paidUntil: string|null, paidUntilIso: string|null, cancelAtPeriodEnd: bool, pendingPlan: string|null, card: string|null, failedAttempts: int, mrr: int, currency: string}
     */
    public function billing(Shop $shop): array
    {
        $subscription = $shop->subscription;

        return [
            'plan' => $subscription?->plan->label() ?? $shop->plan()->label(),
            'period' => $subscription !== null ? $subscription->period : ($shop->paysYearly() ? 'yearly' : 'monthly'),
            // "none": never paid (uses the default plan for free).
            'status' => $subscription?->status->value ?? 'none',
            'paidUntil' => $subscription?->current_period_ends_at->format('j M Y'),
            'paidUntilIso' => $subscription?->current_period_ends_at->toIso8601String(),
            'cancelAtPeriodEnd' => $subscription !== null && $subscription->cancel_at_period_end,
            'pendingPlan' => $subscription?->pending_plan?->label(),
            'card' => $shop->loadMissing('savedCard')->savedCard?->label(),
            'failedAttempts' => $subscription !== null ? $subscription->failed_attempts : 0,
            'mrr' => $subscription !== null && $subscription->status->isUsable() ? $subscription->monthlyValue() : 0,
            'currency' => $subscription?->billingCurrency()->value ?? $shop->currency()->value,
        ];
    }

    /**
     * How many rows the shop has in each of its main tables, keyed by table name.
     *
     * @return array<string, int>
     */
    public function counts(Shop $shop): array
    {
        return collect(['products', 'customers', 'orders', 'chat_conversations', 'expenses'])
            ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->where('shop_id', $shop->id)->count()])
            ->all();
    }

    /**
     * Monthly recurring revenue across all paying shops in minor units, per currency (currencies are never added together).
     *
     * @return array<string, int>
     */
    public function mrr(): array
    {
        return Subscription::query()->whereIn('status', ['active', 'past_due'])->get()
            ->groupBy(fn (Subscription $subscription): string => $subscription->billingCurrency()->value)
            ->map(fn (Collection $group): int => (int) $group->sum(fn (Subscription $subscription): int => $subscription->monthlyValue()))
            ->all();
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int|string, mixed>
     */
    private function countBy(string $table, array $ids, ?Carbon $since = null): Collection
    {
        return DB::table($table)->whereIn('shop_id', $ids)
            ->when($since !== null, fn ($query) => $query->where('created_at', '>=', $since))
            ->groupBy('shop_id')->selectRaw('shop_id, count(*) as total')->pluck('total', 'shop_id');
    }
}
