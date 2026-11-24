<?php

namespace App\Services\Channels;

use App\Enums\ChannelProvider;
use App\Models\ChannelConnection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * The few Graph API calls the app needs, for both providers:
 *
 * - Facebook: Facebook Login → long-lived user token → the Pages the person manages (each with its own Page token,
 *   which does not expire) → subscribe each Page to message webhooks. Calls go to graph.facebook.com.
 * - Instagram: "Instagram API with Instagram Login" → long-lived token (60 days, refreshed by `channels:refresh-tokens`)
 *   → the professional account → subscribe it to message webhooks. Calls go to graph.instagram.com.
 *
 * Demo connections never reach this class.
 */
class MetaClient
{
    private const FACEBOOK_SCOPES = ['pages_show_list', 'pages_messaging', 'pages_manage_metadata', 'pages_read_engagement'];

    private const INSTAGRAM_SCOPES = ['instagram_business_basic', 'instagram_business_manage_messages'];

    /**
     * Whether the Meta app keys for this provider are in the environment.
     */
    public function isConfigured(ChannelProvider $provider): bool
    {
        return match ($provider) {
            ChannelProvider::Facebook => filled(config('services.meta.app_id')) && filled(config('services.meta.app_secret')),
            ChannelProvider::Instagram => filled(config('services.meta.instagram_app_id')) && filled(config('services.meta.instagram_app_secret')),
        };
    }

    /**
     * The secret Meta signs this provider's webhooks with.
     */
    public function appSecret(ChannelProvider $provider): ?string
    {
        $secret = match ($provider) {
            ChannelProvider::Facebook => config('services.meta.app_secret'),
            ChannelProvider::Instagram => config('services.meta.instagram_app_secret'),
        };

        return filled($secret) ? (string) $secret : null;
    }

    /**
     * Where to send the owner to log in with Meta and grant the messaging permissions.
     */
    public function authorizeUrl(ChannelProvider $provider, string $redirectUri, string $state): string
    {
        return match ($provider) {
            ChannelProvider::Facebook => 'https://www.facebook.com/'.$this->version().'/dialog/oauth?'.http_build_query([
                'client_id' => config('services.meta.app_id'),
                'redirect_uri' => $redirectUri,
                'state' => $state,
                'scope' => implode(',', self::FACEBOOK_SCOPES),
                'response_type' => 'code',
            ]),
            ChannelProvider::Instagram => 'https://www.instagram.com/oauth/authorize?'.http_build_query([
                'client_id' => config('services.meta.instagram_app_id'),
                'redirect_uri' => $redirectUri,
                'state' => $state,
                'scope' => implode(',', self::INSTAGRAM_SCOPES),
                'response_type' => 'code',
            ]),
        };
    }

    /**
     * Finishes the login: exchanges the code, finds the account(s) and subscribes them to message webhooks.
     *
     * @return list<array{external_id: string, name: string, username: string|null, access_token: string, token_expires_at: Carbon|null}>
     */
    public function connect(ChannelProvider $provider, string $code, string $redirectUri): array
    {
        return match ($provider) {
            ChannelProvider::Facebook => $this->connectFacebook($code, $redirectUri),
            ChannelProvider::Instagram => [$this->connectInstagram($code, $redirectUri)],
        };
    }

    /**
     * The buyer's display name (and Instagram username), best effort: null when Meta does not share it.
     *
     * @return array{name: string|null, username: string|null}
     */
    public function profile(ChannelConnection $connection, string $buyerId): array
    {
        $response = $connection->provider === ChannelProvider::Facebook
            ? $this->graph($connection)->get($buyerId, ['fields' => 'first_name,last_name'])
            : $this->graph($connection)->get($buyerId, ['fields' => 'name,username']);

        if ($response->failed()) {
            return ['name' => null, 'username' => null];
        }

        $name = $connection->provider === ChannelProvider::Facebook
            ? trim(($response->json('first_name') ?? '').' '.($response->json('last_name') ?? ''))
            : trim((string) $response->json('name'));

        return ['name' => $name !== '' ? $name : null, 'username' => $response->json('username')];
    }

    /**
     * Sends a text reply into the buyer's thread. Returns Meta's message id.
     *
     * @throws MetaApiException
     */
    public function send(ChannelConnection $connection, string $buyerId, string $text): string
    {
        $path = $connection->provider === ChannelProvider::Facebook ? $connection->external_id.'/messages' : 'me/messages';
        $payload = ['recipient' => ['id' => $buyerId], 'message' => ['text' => $text]];

        if ($connection->provider === ChannelProvider::Facebook) {
            // A reply to a message the buyer sent within the last 24 hours.
            $payload['messaging_type'] = 'RESPONSE';
        }

        $response = $this->graph($connection)->post($path, $payload);

        if ($response->failed() || ! is_string($response->json('message_id'))) {
            throw MetaApiException::fromResponse($response, 'send the message');
        }

        return $response->json('message_id');
    }

    /**
     * Instagram tokens last 60 days; refreshing gives another 60. Facebook Page tokens do not expire.
     *
     * @return array{access_token: string, token_expires_at: Carbon|null}
     *
     * @throws MetaApiException
     */
    public function refreshToken(ChannelConnection $connection): array
    {
        $response = Http::get('https://graph.instagram.com/refresh_access_token', [
            'grant_type' => 'ig_refresh_token',
            'access_token' => $connection->access_token,
        ]);

        if ($response->failed() || ! is_string($response->json('access_token'))) {
            throw MetaApiException::fromResponse($response, 'refresh the Instagram token');
        }

        return ['access_token' => $response->json('access_token'), 'token_expires_at' => $this->expiry($response)];
    }

    /**
     * @return list<array{external_id: string, name: string, username: string|null, access_token: string, token_expires_at: Carbon|null}>
     */
    private function connectFacebook(string $code, string $redirectUri): array
    {
        $base = 'https://graph.facebook.com/'.$this->version();

        $short = Http::get("{$base}/oauth/access_token", [
            'client_id' => config('services.meta.app_id'),
            'client_secret' => config('services.meta.app_secret'),
            'redirect_uri' => $redirectUri,
            'code' => $code,
        ]);
        $this->ensure($short, 'accept the Facebook login', 'access_token');

        // A long-lived user token makes the Page tokens below permanent.
        $long = Http::get("{$base}/oauth/access_token", [
            'grant_type' => 'fb_exchange_token',
            'client_id' => config('services.meta.app_id'),
            'client_secret' => config('services.meta.app_secret'),
            'fb_exchange_token' => $short->json('access_token'),
        ]);
        $this->ensure($long, 'extend the Facebook login', 'access_token');

        $pages = Http::get("{$base}/me/accounts", ['fields' => 'id,name,access_token', 'access_token' => $long->json('access_token')]);
        $this->ensure($pages, 'list your Facebook Pages', 'data');

        $accounts = [];

        foreach ($pages->json('data') as $page) {
            $subscribe = Http::post("{$base}/{$page['id']}/subscribed_apps", [
                'subscribed_fields' => 'messages,message_echoes',
                'access_token' => $page['access_token'],
            ]);
            $this->ensure($subscribe, "subscribe “{$page['name']}” to messages", 'success');

            $accounts[] = [
                'external_id' => (string) $page['id'],
                'name' => (string) $page['name'],
                'username' => null,
                'access_token' => (string) $page['access_token'],
                'token_expires_at' => null,
            ];
        }

        return $accounts;
    }

    /**
     * @return array{external_id: string, name: string, username: string|null, access_token: string, token_expires_at: Carbon|null}
     */
    private function connectInstagram(string $code, string $redirectUri): array
    {
        $short = Http::asForm()->post('https://api.instagram.com/oauth/access_token', [
            'client_id' => config('services.meta.instagram_app_id'),
            'client_secret' => config('services.meta.instagram_app_secret'),
            'grant_type' => 'authorization_code',
            'redirect_uri' => $redirectUri,
            'code' => $code,
        ]);
        $this->ensure($short, 'accept the Instagram login', 'access_token');

        $long = Http::get('https://graph.instagram.com/access_token', [
            'grant_type' => 'ig_exchange_token',
            'client_secret' => config('services.meta.instagram_app_secret'),
            'access_token' => $short->json('access_token'),
        ]);
        $this->ensure($long, 'extend the Instagram login', 'access_token');
        $token = (string) $long->json('access_token');

        $base = 'https://graph.instagram.com/'.$this->version();

        // "user_id" is the professional account id that webhooks are addressed to (not the app-scoped "id").
        $me = Http::get("{$base}/me", ['fields' => 'user_id,username,name', 'access_token' => $token]);
        $this->ensure($me, 'read your Instagram account', 'user_id');

        $subscribe = Http::post("{$base}/me/subscribed_apps?".http_build_query(['subscribed_fields' => 'messages', 'access_token' => $token]));
        $this->ensure($subscribe, 'subscribe your Instagram account to messages', 'success');

        return [
            'external_id' => (string) $me->json('user_id'),
            'name' => (string) ($me->json('name') ?: $me->json('username')),
            'username' => $me->json('username'),
            'access_token' => $token,
            'token_expires_at' => $this->expiry($long),
        ];
    }

    private function graph(ChannelConnection $connection): PendingRequest
    {
        $host = $connection->provider === ChannelProvider::Facebook ? 'https://graph.facebook.com/' : 'https://graph.instagram.com/';

        return Http::baseUrl($host.$this->version())->withToken((string) $connection->access_token)->acceptJson()->timeout(15);
    }

    /**
     * @throws MetaApiException
     */
    private function ensure(Response $response, string $action, string $expectedKey): void
    {
        if ($response->failed() || $response->json($expectedKey) === null) {
            throw MetaApiException::fromResponse($response, $action);
        }
    }

    private function expiry(Response $response): ?Carbon
    {
        $seconds = $response->json('expires_in');

        return is_numeric($seconds) ? now()->addSeconds((int) $seconds) : null;
    }

    private function version(): string
    {
        return (string) config('services.meta.graph_version', 'v23.0');
    }
}
