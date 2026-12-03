<?php

namespace App\Services\Ads;

use App\Models\Ad;
use App\Models\AdAccount;
use App\Models\AdInsight;
use App\Models\ChatConversation;
use App\Models\Product;
use Illuminate\Support\Carbon;

/**
 * Made-up but believable ads for a demo ad account: the shop's own best products, in a few campaigns, each with its own
 * character (one cheap and busy, one expensive and quiet, one that gets likes but no messages…), for the last 90 days.
 * Some of the shop's recent chats are marked as started from these ads, so "orders from ads" has something to show.
 */
class DemoAds
{
    /**
     * Each demo ad: [campaign, what the ad is, daily spend in tetri, click rate ‰, messages per 100 clicks, likes per
     * 1000 seen, website purchases per 1000 clicks, first day (days ago), last day (days ago; 0 = still running)].
     */
    private const ADS = [
        ['ზამთრის კოლექცია', 'სთორი', 700, 18, 12, 30, 4, 60, 0],
        ['ზამთრის კოლექცია', 'კარუსელი', 1000, 9, 4, 22, 2, 60, 0],
        ['ახალი მოსვლები', 'რილსი', 500, 24, 3, 75, 1, 45, 0],
        ['ახალი მოსვლები', 'ფოტო', 400, 14, 15, 18, 6, 40, 0],
        ['შავი პარასკევი', 'სთორი', 1600, 21, 9, 35, 8, 35, 25],
        ['შავი პარასკევი', 'ფოტო', 1200, 7, 2, 12, 1, 35, 25],
        ['გაცნობა', 'ვიდეო', 600, 11, 6, 40, 2, 90, 50],
    ];

    /** Lari per 1000 people shown the ad (in tetri). */
    private const CPM = 650;

    public function fill(AdAccount $account): void
    {
        $products = Product::query()->where('is_active', true)->whereNotNull('image_path')->orderBy('id')->limit(count(self::ADS))->get();

        if ($products->isEmpty()) {
            $products = Product::query()->where('is_active', true)->orderBy('id')->limit(count(self::ADS))->get();
        }

        mt_srand($account->id);

        foreach (self::ADS as $index => [$campaign, $format, $dailySpend, $clickRate, $messageRate, $likeRate, $purchaseRate, $from, $to]) {
            $product = $products->isEmpty() ? null : $products[$index % $products->count()];
            $ad = Ad::query()->firstOrCreate(
                ['ad_account_id' => $account->id, 'external_id' => 'demo-'.$account->id.'-'.($index + 1)],
                [
                    'shop_id' => $account->shop_id,
                    'name' => trim(($product->name ?? __('Product')).' — '.$format),
                    'campaign_external_id' => 'demo-campaign-'.md5($campaign),
                    'campaign_name' => $campaign,
                    'adset_name' => $index % 2 === 0 ? 'თბილისი · 18–34' : 'საქართველო · 25–45',
                    'status' => $to === 0 ? 'ACTIVE' : 'PAUSED',
                    'body' => $product !== null ? $product->name.' — '.__('write to us to order').' 💌' : null,
                    'product_id' => $product?->id,
                    'started_at' => now()->subDays($from)->startOfDay(),
                ],
            );

            $this->fillDays($ad, $from, $to, $dailySpend, $clickRate, $messageRate, $likeRate, $purchaseRate);
        }

        $this->markChatsFromAds($account);
    }

    /**
     * Daily results from the ad's first day to its last (or today), skipping days already there.
     */
    private function fillDays(Ad $ad, int $from, int $to, int $dailySpend, int $clickRate, int $messageRate, int $likeRate, int $purchaseRate): void
    {
        $have = AdInsight::query()->where('ad_id', $ad->id)->pluck('date')->map(fn (Carbon $date): string => $date->toDateString())->flip();

        for ($daysAgo = $from; $daysAgo >= $to; $daysAgo--) {
            $date = now()->subDays($daysAgo)->toDateString();

            if ($have->has($date)) {
                continue;
            }

            // Weekends sell better; every day wobbles a little.
            $weekend = in_array(now()->subDays($daysAgo)->dayOfWeekIso, [6, 7], true) ? 1.25 : 1.0;
            $spend = (int) round($dailySpend * $weekend * mt_rand(80, 120) / 100);
            $impressions = intdiv($spend * 1000, self::CPM);
            $clicks = (int) round($impressions * $clickRate / 1000 * mt_rand(80, 120) / 100);

            AdInsight::query()->create([
                'shop_id' => $ad->shop_id,
                'ad_id' => $ad->id,
                'date' => $date,
                'spend' => $spend,
                'impressions' => $impressions,
                'reach' => (int) round($impressions / 1.35),
                'clicks' => $clicks,
                'engagements' => (int) round($impressions * $likeRate / 1000 * mt_rand(70, 130) / 100),
                'messages' => (int) round($clicks * $messageRate / 100 * mt_rand(60, 140) / 100),
                'purchases' => $purchases = (int) round($clicks * $purchaseRate / 1000 * mt_rand(0, 200) / 100),
                'purchase_value' => $purchases * mt_rand(6000, 14000),
            ]);
        }
    }

    /**
     * Chats of the last 90 days started from one of the busy ads (the ones that bring messages): every chat with a known
     * buyer (so their orders show what ads bring) and a third of the rest.
     */
    private function markChatsFromAds(AdAccount $account): void
    {
        $ads = Ad::query()->where('ad_account_id', $account->id)->withSum('insights', 'messages')->get()
            ->filter(fn (Ad $ad): bool => (int) $ad->getAttribute('insights_sum_messages') > 0)
            ->values();

        if ($ads->isEmpty()) {
            return;
        }

        $weights = $ads->map(fn (Ad $ad): int => (int) $ad->getAttribute('insights_sum_messages'));
        $total = max(1, $weights->sum());

        ChatConversation::query()
            ->whereNull('ad_external_id')
            ->where('created_at', '>=', now()->subDays(90))
            ->orderBy('id')
            ->get(['id', 'customer_id', 'created_at'])
            ->filter(fn (ChatConversation $chat): bool => $chat->customer_id !== null || $chat->id % 3 === 0)
            ->each(function (ChatConversation $chat) use ($ads, $weights, $total): void {
                $pick = mt_rand(1, $total);

                foreach ($ads as $index => $ad) {
                    $pick -= $weights[$index];

                    if ($pick <= 0) {
                        ChatConversation::query()->whereKey($chat->id)->update(['ad_external_id' => $ad->external_id, 'ad_started_at' => $chat->created_at]);

                        return;
                    }
                }
            });
    }

    /**
     * Taking the demo away: its chats no longer point at made-up ads.
     */
    public function forget(AdAccount $account): void
    {
        ChatConversation::query()->where('ad_external_id', 'like', 'demo-'.$account->id.'-%')->update(['ad_external_id' => null, 'ad_started_at' => null]);
    }
}
