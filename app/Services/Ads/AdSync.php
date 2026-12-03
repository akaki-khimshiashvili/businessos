<?php

namespace App\Services\Ads;

use App\Models\Ad;
use App\Models\AdAccount;
use App\Models\AdInsight;
use App\Models\Product;
use App\Services\Channels\MetaApiException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Brings the shop's ads and their daily results in from Meta (or fills a demo account with made-up ones).
 *
 * The first time it reads the last 90 days; after that the last 28, because Meta keeps adding late results (a message
 * or purchase counted days after the ad was seen). Runs in the shop's context.
 */
class AdSync
{
    public const FIRST_DAYS = 90;

    public const REFRESH_DAYS = 28;

    public function __construct(private MetaAdsClient $meta, private DemoAds $demo) {}

    /**
     * @throws MetaApiException When Meta refuses (expired login, missing permission); the account is marked broken
     */
    public function sync(AdAccount $account): void
    {
        if ($account->is_demo) {
            $this->demo->fill($account);
            $account->update(['synced_at' => now()]);

            return;
        }

        $until = now();
        $since = $until->copy()->subDays(($account->synced_at === null ? self::FIRST_DAYS : self::REFRESH_DAYS) - 1);

        try {
            $ads = $this->meta->ads($account);
            $rows = $this->meta->insights($account, $since, $until);
        } catch (MetaApiException $exception) {
            $account->update(['status' => AdAccount::STATUS_ERROR, 'last_error' => mb_strimwidth($exception->getMessage(), 0, 250, '…')]);

            throw $exception;
        }

        DB::transaction(function () use ($account, $ads, $rows): void {
            $this->save($account, $ads, $rows);
        });

        // The owner can switch a permission off in their Facebook settings at any time: keep the list current.
        $account->update([
            'synced_at' => now(),
            'status' => AdAccount::STATUS_ACTIVE,
            'last_error' => null,
            'permissions' => $this->meta->grantedPermissions((string) $account->access_token) ?? $account->permissions,
        ]);
    }

    /**
     * Stores ads and their days (replacing what Meta reported before for the same day).
     *
     * @param  list<array{external_id: string, name: string, status: string|null, campaign_external_id: string|null, campaign_name: string|null, adset_name: string|null, thumbnail_url: string|null, body: string|null, started_at: Carbon|null}>  $ads
     * @param  list<array{ad_external_id: string, date: string, spend: int, impressions: int, reach: int, clicks: int, engagements: int, messages: int, purchases: int, purchase_value: int}>  $rows
     */
    public function save(AdAccount $account, array $ads, array $rows): void
    {
        $products = $this->productNames();
        $ids = [];

        foreach ($ads as $ad) {
            $model = Ad::query()->updateOrCreate(
                ['ad_account_id' => $account->id, 'external_id' => $ad['external_id']],
                [...$ad, 'shop_id' => $account->shop_id, 'product_id' => $this->productFor($products, $ad)],
            );
            $ids[$ad['external_id']] = $model->id;
        }

        foreach ($rows as $row) {
            // Results for an ad deleted since (not in the list any more): keep what we know of it under its id.
            $adId = $ids[$row['ad_external_id']] ??= Ad::query()->firstOrCreate(
                ['ad_account_id' => $account->id, 'external_id' => $row['ad_external_id']],
                ['shop_id' => $account->shop_id, 'name' => $row['ad_external_id']],
            )->id;

            AdInsight::query()->updateOrCreate(
                ['ad_id' => $adId, 'date' => $row['date']],
                [...collect($row)->except(['ad_external_id', 'date'])->all(), 'shop_id' => $account->shop_id],
            );
        }
    }

    /**
     * The shop's product names, longest first (so "black evening dress" wins over "dress").
     *
     * @return array<int, string> product id => lower-case name
     */
    private function productNames(): array
    {
        $names = [];

        foreach (Product::query()->get(['id', 'name']) as $product) {
            $name = mb_strtolower(trim($product->name));

            if (mb_strlen($name) >= 4) {
                $names[$product->id] = $name;
            }
        }

        uasort($names, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return $names;
    }

    /**
     * The product an ad shows: the one whose name appears in the ad's name, text or campaign.
     *
     * @param  array<int, string>  $products
     * @param  array{name: string, body: string|null, campaign_name: string|null}  $ad
     */
    private function productFor(array $products, array $ad): ?int
    {
        $text = mb_strtolower(implode(' ', array_filter([$ad['name'], $ad['body'], $ad['campaign_name']])));

        foreach ($products as $id => $name) {
            if (str_contains($text, $name)) {
                return $id;
            }
        }

        return null;
    }
}
