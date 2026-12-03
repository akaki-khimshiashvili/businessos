<?php

namespace App\Services\Reports;

use App\Enums\OrderStatus;
use App\Models\Ad;
use App\Models\AdAccount;
use App\Models\Shop;
use App\Services\Catalog\ProductService;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How the shop's Meta ads did over a period: what they cost, how many people saw and tapped them, how many wrote to the
 * shop, and the orders that came from chats started by an ad (in the app's own records, so it works without a pixel).
 *
 * Spend is in the ad account's currency (minor units); order money is lari (tetri). The return on spend is only worked
 * out when both are lari. Runs in the shop's context; owners only (it is all money).
 */
class AdInsights
{
    public const RANGES = [7, 30, 90];

    /** An order counts for an ad when it came from the ad's chat, or the same buyer ordered within this many days of writing. */
    public const ATTRIBUTION_DAYS = 30;

    /** An ad needs at least this many messages before its cost per message ranks it. */
    private const MIN_MESSAGES_TO_RANK = 3;

    public function __construct(private CurrentShop $currentShop) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Shop $shop, AdAccount $account, int $days, CarbonImmutable $now): array
    {
        $from = $now->subDays($days - 1)->startOfDay();
        $ads = $this->ads($account, $from, $now);
        $orders = $this->ordersFromAds($from, $now);
        $chats = $this->chatsFromAds($from, $now);
        $sameMoney = strtoupper($account->currency) === 'GEL';

        $rows = $ads->map(function (Ad $ad) use ($orders, $chats, $sameMoney): array {
            $spend = (int) $ad->getAttribute('spend');
            $messages = (int) $ad->getAttribute('messages');
            $clicks = (int) $ad->getAttribute('clicks');
            $impressions = (int) $ad->getAttribute('impressions');
            $revenue = (int) ($orders[$ad->external_id]['revenue'] ?? 0);

            return [
                'id' => $ad->id,
                'name' => $ad->name,
                'campaign' => $ad->campaign_name,
                'status' => $ad->status,
                'imageUrl' => $ad->thumbnail_url ?? ($ad->product !== null ? ProductService::imageUrl($ad->product) : null),
                'product' => $ad->product !== null ? ['id' => $ad->product->id, 'name' => $ad->product->name] : null,
                'spend' => $spend,
                'impressions' => $impressions,
                'clicks' => $clicks,
                'clickRate' => $impressions > 0 ? round($clicks / $impressions * 100, 2) : null,
                'engagements' => (int) $ad->getAttribute('engagements'),
                'messages' => $messages,
                'costPerMessage' => $messages > 0 ? intdiv($spend, $messages) : null,
                'purchases' => (int) $ad->getAttribute('purchases'),
                'chats' => (int) ($chats[$ad->external_id] ?? 0),
                'orders' => (int) ($orders[$ad->external_id]['orders'] ?? 0),
                'revenue' => $revenue,
                'returnOnSpend' => $sameMoney && $spend > 0 ? round($revenue / $spend, 2) : null,
            ];
        })->filter(fn (array $row): bool => $row['spend'] > 0 || $row['impressions'] > 0)->values();

        return [
            'days' => $days,
            'account' => [
                'name' => $account->name,
                'currency' => strtoupper($account->currency),
                'isDemo' => $account->is_demo,
                'status' => $account->status,
                'lastError' => $account->last_error,
                'missingPermissions' => $account->missingPermissions(),
                'syncedAt' => $account->synced_at?->toIso8601String(),
            ],
            'summary' => $this->summary($rows, $sameMoney),
            'ads' => $rows->sortByDesc(fn (array $row): float => $this->score($row))->values()->all(),
            'highlights' => $this->highlights($rows),
            'campaigns' => $this->campaigns($rows),
            'daily' => $this->daily($account, $from, $now),
        ];
    }

    /**
     * The account's ads with their totals for the period.
     *
     * @return Collection<int, Ad>
     */
    private function ads(AdAccount $account, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $totals = DB::table('ad_insights')
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('ad_id')
            ->selectRaw('ad_id, sum(spend) as spend, sum(impressions) as impressions, sum(clicks) as clicks, sum(engagements) as engagements, sum(messages) as messages, sum(purchases) as purchases');

        return Ad::query()
            ->where('ad_account_id', $account->id)
            ->joinSub($totals, 't', 't.ad_id', '=', 'ads.id')
            ->select('ads.*', 't.spend', 't.impressions', 't.clicks', 't.engagements', 't.messages', 't.purchases')
            ->with('product:id,name,image_path')
            ->get();
    }

    /**
     * Chats a buyer started from each ad in the period.
     *
     * @return Collection<string, int> ad id => chats
     */
    private function chatsFromAds(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return DB::table('chat_conversations')
            ->where('shop_id', $this->shopId())
            ->whereNotNull('ad_external_id')
            ->whereBetween('ad_started_at', [$from, $to])
            ->groupBy('ad_external_id')
            ->selectRaw('ad_external_id, count(*) as chats')
            ->pluck('chats', 'ad_external_id')
            ->map(fn (mixed $count): int => (int) $count);
    }

    /**
     * Orders (sold, or still on their way) that came from an ad: placed from the ad's chat, or by the same buyer within
     * ATTRIBUTION_DAYS of writing from it. Each order counts once, for the ad they wrote from most recently before it.
     *
     * @return array<string, array{orders: int, revenue: int}>
     */
    private function ordersFromAds(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $notSold = array_map(fn (OrderStatus $status): string => $status->value, OrderStatus::notSold());
        $placeholders = implode(',', array_fill(0, count($notSold), '?'));

        $rows = DB::select(<<<SQL
            select distinct on (o.id) o.id, o.total, c.ad_external_id
            from orders o
            join chat_conversations c on c.shop_id = o.shop_id and c.ad_external_id is not null and (
                o.chat_conversation_id = c.id
                or (o.customer_id is not null and o.customer_id = c.customer_id
                    and o.created_at >= c.ad_started_at and o.created_at < c.ad_started_at + make_interval(days => ?))
            )
            where o.shop_id = ? and o.created_at between ? and ? and o.status not in ({$placeholders})
            order by o.id, (o.chat_conversation_id = c.id) desc, c.ad_started_at desc
            SQL, [self::ATTRIBUTION_DAYS, $this->shopId(), $from, $to, ...$notSold]);

        $byAd = [];

        foreach ($rows as $row) {
            $byAd[$row->ad_external_id]['orders'] = ($byAd[$row->ad_external_id]['orders'] ?? 0) + 1;
            $byAd[$row->ad_external_id]['revenue'] = ($byAd[$row->ad_external_id]['revenue'] ?? 0) + (int) $row->total;
        }

        return $byAd;
    }

    /**
     * @template TRow of array<string, mixed>
     *
     * @param  Collection<int, TRow>  $rows
     * @return array<string, int|float|null>
     */
    private function summary(Collection $rows, bool $sameMoney): array
    {
        $spend = (int) $rows->sum('spend');
        $impressions = (int) $rows->sum('impressions');
        $clicks = (int) $rows->sum('clicks');
        $messages = (int) $rows->sum('messages');
        $revenue = (int) $rows->sum('revenue');

        return [
            'spend' => $spend,
            'impressions' => $impressions,
            'clicks' => $clicks,
            'clickRate' => $impressions > 0 ? round($clicks / $impressions * 100, 2) : null,
            'engagements' => (int) $rows->sum('engagements'),
            'messages' => $messages,
            'costPerMessage' => $messages > 0 ? intdiv($spend, $messages) : null,
            'purchases' => (int) $rows->sum('purchases'),
            'chats' => (int) $rows->sum('chats'),
            'orders' => (int) $rows->sum('orders'),
            'revenue' => $revenue,
            'returnOnSpend' => $sameMoney && $spend > 0 ? round($revenue / $spend, 2) : null,
        ];
    }

    /**
     * The order of the list: what an ad brought (orders first, then messages), for what it cost.
     *
     * @param  array<string, mixed>  $row
     */
    private function score(array $row): float
    {
        return $row['orders'] * 1000 + $row['messages'] * 10 + $row['engagements'] / 100 + $row['clicks'] / 1000;
    }

    /**
     * The ads worth pointing out: cheapest messages, most interactions, most orders, and the one spending without results.
     *
     * @template TRow of array<string, mixed>
     *
     * @param  Collection<int, TRow>  $rows
     * @return array<string, int|null> what => ad id
     */
    private function highlights(Collection $rows): array
    {
        $ranked = $rows->filter(fn (array $row): bool => $row['messages'] >= self::MIN_MESSAGES_TO_RANK);
        $medianCost = $ranked->pluck('costPerMessage')->median();

        $wasteful = $rows
            ->filter(fn (array $row): bool => $row['spend'] > 0 && $row['orders'] === 0
                && ($row['costPerMessage'] === null || ($medianCost !== null && $row['costPerMessage'] > $medianCost * 2)))
            ->sortByDesc('spend')
            ->first();

        return [
            'cheapestMessages' => $ranked->sortBy('costPerMessage')->first()['id'] ?? null,
            'mostInteractions' => $rows->sortByDesc(fn (array $row): int => $row['engagements'] + $row['messages'] + $row['clicks'])->first()['id'] ?? null,
            'mostOrders' => $rows->where('orders', '>', 0)->sortByDesc('revenue')->first()['id'] ?? null,
            'wasteful' => $wasteful['id'] ?? null,
        ];
    }

    /**
     * @template TRow of array<string, mixed>
     *
     * @param  Collection<int, TRow>  $rows
     * @return list<array<string, mixed>>
     */
    private function campaigns(Collection $rows): array
    {
        return $rows->groupBy(fn (array $row): string => $row['campaign'] ?? '—')
            ->map(function (Collection $ads, string $campaign): array {
                $spend = (int) $ads->sum('spend');
                $messages = (int) $ads->sum('messages');

                return [
                    'name' => $campaign,
                    'ads' => $ads->count(),
                    'running' => $ads->contains(fn (array $ad): bool => $ad['status'] === 'ACTIVE'),
                    'spend' => $spend,
                    'messages' => $messages,
                    'costPerMessage' => $messages > 0 ? intdiv($spend, $messages) : null,
                    'orders' => (int) $ads->sum('orders'),
                    'revenue' => (int) $ads->sum('revenue'),
                ];
            })
            ->sortByDesc('spend')
            ->values()
            ->all();
    }

    /**
     * Spend and messages per day, every day of the period (empty days included).
     *
     * @return list<array{date: string, spend: int, messages: int}>
     */
    private function daily(AdAccount $account, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $byDay = DB::table('ad_insights')
            ->join('ads', 'ads.id', '=', 'ad_insights.ad_id')
            ->where('ads.ad_account_id', $account->id)
            ->whereBetween('ad_insights.date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('ad_insights.date')
            ->selectRaw('ad_insights.date::text as day, sum(ad_insights.spend) as spend, sum(ad_insights.messages) as messages')
            ->get()
            ->keyBy('day');

        $days = [];

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $row = $byDay[$day->toDateString()] ?? null;
            $days[] = ['date' => $day->toDateString(), 'spend' => (int) ($row->spend ?? 0), 'messages' => (int) ($row->messages ?? 0)];
        }

        return $days;
    }

    private function shopId(): int
    {
        return (int) $this->currentShop->id();
    }
}
