<?php

namespace App\Services\Shopify;

use App\Models\ShopifyStore;
use App\Support\Redactor;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * The few Shopify calls the app needs: the OAuth authorization-code grant (an expiring offline token, renewed with its
 * refresh token) and the Admin GraphQL API of the connected store.
 */
class ShopifyClient
{
    private const THROTTLE_RETRIES = 3;

    public function isConfigured(): bool
    {
        return filled(config('services.shopify.client_id')) && filled(config('services.shopify.client_secret'));
    }

    /**
     * "nino", "nino.myshopify.com", "https://nino.myshopify.com/admin" or "admin.shopify.com/store/nino" as
     * "nino.myshopify.com"; null when the text is not a myshopify.com address (a custom domain cannot be resolved).
     */
    public static function normalizeDomain(string $input): ?string
    {
        $text = mb_strtolower(trim($input));
        $text = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $text);

        if (preg_match('#^admin\.shopify\.com/store/([a-z0-9][a-z0-9-]*)#', $text, $matches) === 1) {
            return $matches[1].'.myshopify.com';
        }

        $host = (string) preg_replace('#[/?\#].*$#', '', $text);

        if ($host !== '' && ! str_contains($host, '.')) {
            $host .= '.myshopify.com';
        }

        return preg_match('/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/', $host) === 1 ? $host : null;
    }

    public function authorizeUrl(string $domain, string $redirectUri, string $state): string
    {
        return "https://{$domain}/admin/oauth/authorize?".http_build_query([
            'client_id' => config('services.shopify.client_id'),
            'scope' => config('services.shopify.scopes'),
            'redirect_uri' => $redirectUri,
            'state' => $state,
        ]);
    }

    /**
     * Whether the callback's query string was signed by Shopify with the app secret.
     *
     * @param  array<string, mixed>  $query
     */
    public function verifyCallbackHmac(array $query): bool
    {
        $secret = (string) config('services.shopify.client_secret');
        $given = $query['hmac'] ?? null;

        if ($secret === '' || ! is_string($given) || $given === '') {
            return false;
        }

        unset($query['hmac'], $query['signature']);
        ksort($query);

        $pairs = [];

        foreach ($query as $key => $value) {
            $pairs[] = $key.'='.(is_array($value) ? implode(',', $value) : (string) $value);
        }

        return hash_equals(hash_hmac('sha256', implode('&', $pairs), $secret), strtolower($given));
    }

    /**
     * Swaps the one-time approval code for an expiring offline token (Shopify no longer accepts tokens that never expire).
     *
     * @return array{access_token: string, refresh_token: string|null, access_token_expires_at: Carbon|null, refresh_token_expires_at: Carbon|null, scope: string}
     *
     * @throws ShopifyApiException
     */
    public function exchangeCode(string $domain, string $code): array
    {
        $response = $this->tokenRequest($domain, ['code' => $code, 'expiring' => 1]);

        if ($response->failed() || ! is_string($response->json('access_token'))) {
            throw new ShopifyApiException('Shopify did not accept the approval.', $response->status());
        }

        return [...$this->tokenAttributes($response), 'scope' => (string) $response->json('scope')];
    }

    /**
     * Gets a new access token with the refresh token when the current one is about to run out. One refresh per store
     * at a time: Shopify replaces the refresh token on every refresh, so two at once would leave one holding a dead token.
     *
     * @throws ShopifyApiException
     */
    public function freshToken(ShopifyStore $store): void
    {
        if (! $this->needsRefresh($store)) {
            return;
        }

        try {
            Cache::lock("shopify-token-{$store->id}", 30)->block(25, function () use ($store): void {
                // Another worker may have refreshed while this one waited.
                $store->refresh();

                if (! $this->needsRefresh($store)) {
                    return;
                }

                $response = $this->tokenRequest($store->domain, ['grant_type' => 'refresh_token', 'refresh_token' => $store->refresh_token]);

                if ($response->status() === 400 || $response->status() === 401) {
                    Log::warning('Shopify refused the refresh token', ['store' => $store->domain, 'status' => $response->status(), 'body' => Redactor::scrub(mb_strimwidth($response->body(), 0, 300, '…'))]);

                    throw new ShopifyApiException('Shopify no longer accepts the login.', 401);
                }

                if ($response->failed() || ! is_string($response->json('access_token'))) {
                    throw new ShopifyApiException('Shopify could not renew the login (HTTP '.$response->status().').', $response->status());
                }

                $store->forceFill($this->tokenAttributes($response))->save();
            });
        } catch (LockTimeoutException $exception) {
            throw new ShopifyApiException('Shopify login renewal is busy. Try again in a moment.', 0, $exception);
        }
    }

    /**
     * Runs a GraphQL query against the store. Shopify's cost throttling is waited out a few times.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed> The "data" part of the answer.
     *
     * @throws ShopifyApiException
     */
    public function graphql(ShopifyStore $store, string $query, array $variables = []): array
    {
        $attempt = 0;

        $this->freshToken($store);

        while (true) {
            $attempt++;

            try {
                $response = $this->request($store)->post(
                    "https://{$store->domain}/admin/api/".config('services.shopify.api_version').'/graphql.json',
                    ['query' => $query, 'variables' => (object) $variables],
                );
            } catch (ConnectionException $exception) {
                throw new ShopifyApiException('Shopify could not be reached.', 0, $exception);
            }

            if ($response->status() === 401 || $response->status() === 403) {
                Log::warning('Shopify refused the access token', ['store' => $store->domain, 'status' => $response->status(), 'body' => Redactor::scrub(mb_strimwidth($response->body(), 0, 500, '…'))]);

                throw new ShopifyApiException('Shopify no longer accepts the login.', 401);
            }

            $errors = $response->json('errors');
            $throttled = $response->status() === 429 || (is_array($errors) && str_contains(json_encode($errors) ?: '', 'THROTTLED'));

            if ($throttled && $attempt <= self::THROTTLE_RETRIES) {
                Sleep::for($attempt)->seconds();

                continue;
            }

            if ($response->failed()) {
                throw new ShopifyApiException('Shopify refused the request (HTTP '.$response->status().').', $response->status());
            }

            if (! empty($errors)) {
                $message = is_array($errors) ? (string) ($errors[0]['message'] ?? json_encode($errors)) : (string) $errors;

                throw new ShopifyApiException('Shopify refused the request: '.mb_strimwidth($message, 0, 200, '…'), 422);
            }

            return (array) $response->json('data');
        }
    }

    /**
     * @return array{name: string, currencyCode: string|null, url: string|null}
     *
     * @throws ShopifyApiException
     */
    public function shopInfo(ShopifyStore $store): array
    {
        $shop = (array) ($this->graphql($store, '{ shop { name currencyCode primaryDomain { url } } }')['shop'] ?? []);
        $url = $shop['primaryDomain']['url'] ?? null;

        return [
            'name' => (string) ($shop['name'] ?? $store->domain),
            'currencyCode' => $shop['currencyCode'] ?? null,
            'url' => is_string($url) && str_starts_with($url, 'https://') ? rtrim($url, '/') : null,
        ];
    }

    /**
     * The topics BusinessOS listens to: the app being removed, and product, stock and order changes made in Shopify.
     */
    public const WEBHOOK_TOPICS = ['APP_UNINSTALLED', 'PRODUCTS_CREATE', 'PRODUCTS_UPDATE', 'PRODUCTS_DELETE', 'INVENTORY_LEVELS_UPDATE', 'ORDERS_CREATE', 'ORDERS_UPDATED', 'ORDERS_CANCELLED'];

    /**
     * Asks Shopify to tell us about product and stock changes and when the app is removed. A topic that fails only
     * matters for the warning in the log (the regular check catches up anyway).
     */
    public function registerWebhooks(ShopifyStore $store, string $callbackUrl): void
    {
        foreach (self::WEBHOOK_TOPICS as $topic) {
            try {
                $data = $this->graphql($store, <<<GRAPHQL
                    mutation (\$callbackUrl: URL!) {
                        webhookSubscriptionCreate(topic: {$topic}, webhookSubscription: { callbackUrl: \$callbackUrl, format: JSON }) {
                            userErrors { field message }
                        }
                    }
                    GRAPHQL, ['callbackUrl' => $callbackUrl]);

                $errors = $data['webhookSubscriptionCreate']['userErrors'] ?? [];

                if ($errors !== []) {
                    Log::warning('Shopify webhook not registered', ['store' => $store->domain, 'topic' => $topic, 'errors' => $errors]);
                }
            } catch (\Throwable $exception) {
                Log::warning('Shopify webhook not registered', ['store' => $store->domain, 'topic' => $topic, 'error' => Redactor::scrub($exception->getMessage())]);
            }
        }
    }

    /**
     * Finds the location BusinessOS adjusts stock at (the first active one that fulfills online orders, else the first
     * active one) and keeps it on the store. A failure other than a refused login leaves the old location.
     *
     * @throws ShopifyApiException When Shopify no longer accepts the login.
     */
    public function locateStockLocation(ShopifyStore $store): void
    {
        try {
            $nodes = (array) ($this->graphql($store, '{ locations(first: 20) { nodes { id isActive fulfillsOnlineOrders } } }')['locations']['nodes'] ?? []);
        } catch (ShopifyApiException $exception) {
            if ($exception->isUnauthorized()) {
                throw $exception;
            }

            Log::info('Shopify locations not read', ['store' => $store->domain, 'error' => Redactor::scrub($exception->getMessage())]);

            return;
        }

        $active = array_values(array_filter($nodes, fn ($node): bool => is_array($node) && ($node['isActive'] ?? true) && is_string($node['id'] ?? null)));
        $chosen = collect($active)->first(fn (array $node): bool => (bool) ($node['fulfillsOnlineOrders'] ?? false)) ?? ($active[0] ?? null);

        if ($chosen !== null && $chosen['id'] !== $store->location_id) {
            $store->forceFill(['location_id' => $chosen['id']])->save();
        }
    }

    /**
     * Takes the app's access back from the store (best effort).
     */
    public function revoke(ShopifyStore $store): void
    {
        try {
            $this->freshToken($store);
            $this->request($store)->delete("https://{$store->domain}/admin/api_permissions/current.json");
        } catch (\Throwable $exception) {
            Log::info('Shopify access was not revoked', ['store' => $store->domain, 'error' => Redactor::scrub($exception->getMessage())]);
        }
    }

    /**
     * Whether a webhook body was signed by Shopify (base64 HMAC-SHA256 of the raw body with the app secret).
     */
    public function verifyWebhookHmac(string $rawBody, ?string $header): bool
    {
        $secret = (string) config('services.shopify.client_secret');

        if ($secret === '' || $header === null || $header === '') {
            return false;
        }

        return hash_equals(base64_encode(hash_hmac('sha256', $rawBody, $secret, true)), $header);
    }

    /**
     * A persisted store whose access token runs out within five minutes (stores connected before expiring tokens have
     * no refresh token and are left alone).
     */
    private function needsRefresh(ShopifyStore $store): bool
    {
        return $store->exists
            && filled($store->refresh_token)
            && ($store->access_token_expires_at === null || $store->access_token_expires_at->isBefore(now()->addMinutes(5)));
    }

    /**
     * @param  array<string, mixed>  $fields
     *
     * @throws ShopifyApiException
     */
    private function tokenRequest(string $domain, array $fields): Response
    {
        try {
            return Http::asForm()->acceptJson()->timeout(20)->post("https://{$domain}/admin/oauth/access_token", [
                'client_id' => config('services.shopify.client_id'),
                'client_secret' => config('services.shopify.client_secret'),
                ...$fields,
            ]);
        } catch (ConnectionException $exception) {
            throw new ShopifyApiException('Shopify could not be reached.', 0, $exception);
        }
    }

    /**
     * @return array{access_token: string, refresh_token: string|null, access_token_expires_at: Carbon|null, refresh_token_expires_at: Carbon|null}
     */
    private function tokenAttributes(Response $response): array
    {
        $expiresIn = $response->json('expires_in');
        $refreshExpiresIn = $response->json('refresh_token_expires_in');

        return [
            'access_token' => (string) $response->json('access_token'),
            'refresh_token' => is_string($response->json('refresh_token')) ? $response->json('refresh_token') : null,
            'access_token_expires_at' => is_numeric($expiresIn) ? now()->addSeconds((int) $expiresIn) : null,
            'refresh_token_expires_at' => is_numeric($refreshExpiresIn) ? now()->addSeconds((int) $refreshExpiresIn) : null,
        ];
    }

    private function request(ShopifyStore $store): PendingRequest
    {
        return Http::acceptJson()->asJson()->timeout(30)->withHeaders(['X-Shopify-Access-Token' => $store->access_token]);
    }
}
