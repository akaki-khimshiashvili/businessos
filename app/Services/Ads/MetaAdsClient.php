<?php

namespace App\Services\Ads;

use App\Models\AdAccount;
use App\Services\Channels\MetaApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Reads the shop's ads and their results from Meta's Marketing API, with a read-only login ("ads_read").
 *
 * Meta grants ads_read to an app's own testers straight away; for any other business the app needs Meta's App Review.
 */
class MetaAdsClient
{
    /** Read-only access to the ad accounts the person can see. */
    private const SCOPES = ['ads_read'];

    /** Meta's names for what the shop cares about in an ad's results. */
    private const MESSAGES = ['onsite_conversion.messaging_conversation_started_7d'];

    private const ENGAGEMENTS = ['post_engagement'];

    /** The first one Meta reports counts (omni_purchase already includes the others). */
    private const PURCHASES = ['omni_purchase', 'purchase', 'offsite_conversion.fb_pixel_purchase'];

    /** At most this many pages of results per call: a small shop has far fewer. */
    private const MAX_PAGES = 40;

    public function isConfigured(): bool
    {
        return filled(config('services.meta.app_id')) && filled(config('services.meta.app_secret'));
    }

    /**
     * Where the owner logs in with Facebook and allows reading their ads.
     */
    public function authorizeUrl(string $redirectUri, string $state): string
    {
        return 'https://www.facebook.com/'.$this->version().'/dialog/oauth?'.http_build_query([
            'client_id' => config('services.meta.app_id'),
            'redirect_uri' => $redirectUri,
            'state' => $state,
            ...(filled(config('services.meta.ads_config_id'))
                ? ['config_id' => config('services.meta.ads_config_id'), 'override_default_response_type' => 'true']
                : ['scope' => implode(',', self::SCOPES)]),
            'response_type' => 'code',
        ]);
    }

    /**
     * Finishes the login: a long-lived token and the ad accounts the person can read.
     *
     * @return array{access_token: string, token_expires_at: Carbon|null, accounts: list<array{external_id: string, name: string, currency: string}>}
     *
     * @throws MetaApiException
     */
    public function connect(string $code, string $redirectUri): array
    {
        $base = 'https://graph.facebook.com/'.$this->version();

        $short = $this->call(fn () => Http::get("{$base}/oauth/access_token", [
            'client_id' => config('services.meta.app_id'),
            'client_secret' => config('services.meta.app_secret'),
            'redirect_uri' => $redirectUri,
            'code' => $code,
        ]), 'accept the Facebook login', 'access_token');

        $long = $this->call(fn () => Http::get("{$base}/oauth/access_token", [
            'grant_type' => 'fb_exchange_token',
            'client_id' => config('services.meta.app_id'),
            'client_secret' => config('services.meta.app_secret'),
            'fb_exchange_token' => $short->json('access_token'),
        ]), 'extend the Facebook login', 'access_token');

        $token = (string) $long->json('access_token');
        $accounts = $this->call(fn () => Http::get("{$base}/me/adaccounts", [
            'fields' => 'id,name,currency,account_status',
            'limit' => 50,
            'access_token' => $token,
        ]), 'list your ad accounts', 'data');

        $seconds = $long->json('expires_in');

        return [
            'access_token' => $token,
            'token_expires_at' => is_numeric($seconds) && (int) $seconds > 0 ? now()->addSeconds((int) $seconds) : null,
            'accounts' => collect((array) $accounts->json('data'))
                ->map(fn (array $account): array => [
                    'external_id' => (string) $account['id'],
                    'name' => (string) ($account['name'] ?? $account['id']),
                    'currency' => strtoupper((string) ($account['currency'] ?? 'USD')),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Every ad of the account with its campaign, status, picture and text.
     *
     * @return list<array{external_id: string, name: string, status: string|null, campaign_external_id: string|null, campaign_name: string|null, adset_name: string|null, thumbnail_url: string|null, body: string|null, started_at: Carbon|null}>
     *
     * @throws MetaApiException
     */
    public function ads(AdAccount $account): array
    {
        $rows = $this->paged($account, "{$account->external_id}/ads", [
            'fields' => 'id,name,effective_status,created_time,campaign{id,name},adset{name},creative{thumbnail_url,image_url,body,title}',
            'limit' => 100,
        ], 'list the ads');

        return array_map(fn (array $ad): array => [
            'external_id' => (string) $ad['id'],
            'name' => mb_substr((string) ($ad['name'] ?? $ad['id']), 0, 255),
            'status' => isset($ad['effective_status']) ? (string) $ad['effective_status'] : null,
            'campaign_external_id' => isset($ad['campaign']['id']) ? (string) $ad['campaign']['id'] : null,
            'campaign_name' => isset($ad['campaign']['name']) ? mb_substr((string) $ad['campaign']['name'], 0, 255) : null,
            'adset_name' => isset($ad['adset']['name']) ? mb_substr((string) $ad['adset']['name'], 0, 255) : null,
            'thumbnail_url' => $ad['creative']['image_url'] ?? $ad['creative']['thumbnail_url'] ?? null,
            'body' => isset($ad['creative']['body']) ? (string) $ad['creative']['body'] : (isset($ad['creative']['title']) ? (string) $ad['creative']['title'] : null),
            'started_at' => isset($ad['created_time']) ? Carbon::parse((string) $ad['created_time']) : null,
        ], $rows);
    }

    /**
     * Each ad's results per day between two dates (the account's time zone), money in the currency's minor units.
     *
     * @return list<array{ad_external_id: string, date: string, spend: int, impressions: int, reach: int, clicks: int, engagements: int, messages: int, purchases: int, purchase_value: int}>
     *
     * @throws MetaApiException
     */
    public function insights(AdAccount $account, Carbon $since, Carbon $until): array
    {
        $rows = $this->paged($account, "{$account->external_id}/insights", [
            'level' => 'ad',
            'time_increment' => 1,
            'time_range' => json_encode(['since' => $since->toDateString(), 'until' => $until->toDateString()]),
            'fields' => 'ad_id,date_start,spend,impressions,reach,clicks,actions,action_values',
            'limit' => 500,
        ], 'read the ad results');

        return array_map(fn (array $row): array => [
            'ad_external_id' => (string) $row['ad_id'],
            'date' => (string) $row['date_start'],
            'spend' => (int) round((float) ($row['spend'] ?? 0) * 100),
            'impressions' => (int) ($row['impressions'] ?? 0),
            'reach' => (int) ($row['reach'] ?? 0),
            'clicks' => (int) ($row['clicks'] ?? 0),
            'engagements' => self::action($row['actions'] ?? [], self::ENGAGEMENTS),
            'messages' => self::action($row['actions'] ?? [], self::MESSAGES),
            'purchases' => self::action($row['actions'] ?? [], self::PURCHASES),
            'purchase_value' => (int) round(self::action($row['action_values'] ?? [], self::PURCHASES, asFloat: true) * 100),
        ], $rows);
    }

    /**
     * The first of these action types Meta reports in a row ("actions" or "action_values").
     *
     * @param  mixed  $actions  list of {action_type, value}
     * @param  list<string>  $types
     */
    private static function action(mixed $actions, array $types, bool $asFloat = false): int|float
    {
        $byType = collect(is_array($actions) ? $actions : [])->mapWithKeys(fn (mixed $action): array => is_array($action) ? [(string) ($action['action_type'] ?? '') => $action['value'] ?? 0] : []);

        foreach ($types as $type) {
            if ($byType->has($type)) {
                return $asFloat ? (float) $byType[$type] : (int) $byType[$type];
            }
        }

        return 0;
    }

    /**
     * Follows Meta's "next" links.
     *
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     *
     * @throws MetaApiException
     */
    private function paged(AdAccount $account, string $path, array $query, string $action): array
    {
        $rows = [];
        $response = $this->call(fn () => $this->graph($account)->get($path, $query), $action, 'data');

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            array_push($rows, ...array_values(array_filter((array) $response->json('data'), 'is_array')));
            $next = $response->json('paging.next');

            if (! is_string($next) || $next === '') {
                break;
            }

            $response = $this->call(fn () => $this->graph($account)->get($next), $action, 'data');
        }

        return $rows;
    }

    /**
     * @param  callable(): Response  $request
     *
     * @throws MetaApiException
     */
    private function call(callable $request, string $action, string $expectedKey): Response
    {
        try {
            $response = $request();
        } catch (ConnectionException $exception) {
            throw new MetaApiException('Meta could not be reached: '.$exception->getMessage());
        }

        if ($response->failed() || $response->json($expectedKey) === null) {
            throw MetaApiException::fromResponse($response, $action);
        }

        return $response;
    }

    private function graph(AdAccount $account): PendingRequest
    {
        return Http::baseUrl('https://graph.facebook.com/'.$this->version())->withToken((string) $account->access_token)->acceptJson()->timeout(30);
    }

    private function version(): string
    {
        return (string) config('services.meta.graph_version', 'v23.0');
    }
}
