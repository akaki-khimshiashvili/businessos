<?php

namespace App\Services\Channels;

use App\Enums\ChannelProvider;
use App\Models\ChannelConnection;
use App\Support\Redactor;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * The few Graph API calls the app needs, for both providers:
 *
 * - Facebook: Facebook Login → long-lived user token → the Pages the person manages (each with its own Page token,
 *   which does not expire) → subscribe each Page to message webhooks. Calls go to graph.facebook.com.
 * - Instagram: "Instagram API with Unified Login" (Facebook Login for Business with a login configuration whose
 *   permissions live in the Meta dashboard) → a system-user token that does not expire → the Instagram accounts the
 *   owner shared → subscribe each to message webhooks. Calls go to graph.facebook.com, addressed by the account id.
 * - WhatsApp: Embedded Signup (a Facebook Login for Business configuration of the WhatsApp kind) → a business token →
 *   the WhatsApp Business Account(s) shared, read from the token → subscribe each to webhooks, and register its numbers
 *   for the Cloud API. Messages go out from the phone number id. Only free replies are sent: text answers within 24 hours
 *   of the buyer's last message (no paid template messages).
 *
 * Demo connections never reach this class.
 */
class MetaClient
{
    /* Messages, comments under the Page's posts (read them, answer privately and publicly), and publishing posts. */
    private const FACEBOOK_SCOPES = ['pages_show_list', 'pages_messaging', 'pages_manage_metadata', 'pages_read_engagement', 'pages_read_user_content', 'pages_manage_engagement', 'pages_manage_posts', 'read_insights'];

    /** The permission each account needs to publish posts from here. */
    public const PUBLISH_PERMISSIONS = [
        'instagram' => 'instagram_content_publish',
        'facebook' => 'pages_manage_posts',
    ];

    /** How often, and how many times, Instagram is asked whether an uploaded photo is ready to publish. */
    private const READY_CHECKS = 15;

    private const READY_CHECK_SECONDS = 2;

    /** Largest photo, video, voice note or file kept from a chat. */
    public const MAX_MEDIA_BYTES = 15 * 1024 * 1024;

    /**
     * Whether the Meta app keys for this provider are in the environment.
     */
    public function isConfigured(ChannelProvider $provider): bool
    {
        return match ($provider) {
            ChannelProvider::Facebook => filled(config('services.meta.app_id')) && filled(config('services.meta.app_secret')),
            ChannelProvider::Instagram => filled(config('services.meta.app_id')) && filled(config('services.meta.app_secret')) && filled(config('services.meta.instagram_config_id')),
            ChannelProvider::Whatsapp => filled(config('services.meta.app_id')) && filled(config('services.meta.app_secret')) && filled(config('services.meta.whatsapp_config_id')),
        };
    }

    /**
     * The secret Meta signs webhooks with: one Meta app serves both providers.
     */
    public function appSecret(): ?string
    {
        $secret = config('services.meta.app_secret');

        return filled($secret) ? (string) $secret : null;
    }

    /**
     * Where to send the owner to log in with Meta and grant the messaging permissions.
     */
    public function authorizeUrl(ChannelProvider $provider, string $redirectUri, string $state): string
    {
        return match ($provider) {
            // Apps on "Facebook Login for Business" may require a login configuration; without one, the permissions are asked directly.
            ChannelProvider::Facebook => 'https://www.facebook.com/'.$this->version().'/dialog/oauth?'.http_build_query([
                'client_id' => config('services.meta.app_id'),
                'redirect_uri' => $redirectUri,
                'state' => $state,
                ...(filled(config('services.meta.facebook_config_id'))
                    ? ['config_id' => config('services.meta.facebook_config_id'), 'override_default_response_type' => 'true']
                    : ['scope' => implode(',', self::FACEBOOK_SCOPES)]),
                'response_type' => 'code',
            ]),
            // The permissions come from the login configuration, so no scope is sent.
            ChannelProvider::Instagram => 'https://www.facebook.com/'.$this->version().'/dialog/oauth?'.http_build_query([
                'client_id' => config('services.meta.app_id'),
                'config_id' => config('services.meta.instagram_config_id'),
                'redirect_uri' => $redirectUri,
                'state' => $state,
                'response_type' => 'code',
                'override_default_response_type' => 'true',
            ]),
            // Embedded Signup: the owner picks (or creates) the business, WhatsApp Business Account and number in Meta's window.
            // The feature lets a number that is in the WhatsApp Business app be connected and stay on the phone; a new number works as before.
            ChannelProvider::Whatsapp => 'https://www.facebook.com/'.$this->version().'/dialog/oauth?'.http_build_query([
                'client_id' => config('services.meta.app_id'),
                'config_id' => config('services.meta.whatsapp_config_id'),
                'redirect_uri' => $redirectUri,
                'state' => $state,
                'response_type' => 'code',
                'override_default_response_type' => 'true',
                'extras' => json_encode(['setup' => (object) [], 'featureType' => 'whatsapp_business_app_onboarding', 'sessionInfoVersion' => '3']),
            ]),
        };
    }

    /**
     * Finishes the login: exchanges the code, finds the account(s) and subscribes them to message webhooks.
     *
     * @return list<array{external_id: string, name: string, username: string|null, access_token: string, token_expires_at: Carbon|null, meta_user_id: string|null, business_account_id?: string, registration_pin?: string}>
     *
     * @throws MetaApiException
     */
    public function connect(ChannelProvider $provider, string $code, string $redirectUri): array
    {
        return match ($provider) {
            ChannelProvider::Facebook => $this->connectFacebook($code, $redirectUri),
            ChannelProvider::Instagram => $this->connectInstagram($code, $redirectUri),
            ChannelProvider::Whatsapp => $this->connectWhatsapp($code, $redirectUri),
        };
    }

    /**
     * The account's conversations that changed since a moment, newest first, each with its latest messages (newest
     * first, as Meta lists them). Used to catch messages whose webhook Meta did not deliver.
     *
     * Many accounts are asked side by side. What Meta refused for one account is that account's answer, and the others
     * still get theirs.
     *
     * @param  array<int, array{connection: ChannelConnection, since: Carbon}>  $accounts
     * @return array<int, list<array{id: string, updated_time: string, messages?: array{data?: list<array<string, mixed>>}}>|MetaApiException> By the same keys
     */
    public function recentConversations(array $accounts): array
    {
        $firstPages = Http::pool(fn (Pool $pool): array => array_map(
            fn (int $key): mixed => $this->authorized($pool->as((string) $key), $accounts[$key]['connection'])
                ->get("{$accounts[$key]['connection']->external_id}/conversations", $this->conversationsQuery($accounts[$key]['connection'])),
            array_keys($accounts),
        ));
        $answers = [];

        foreach ($accounts as $key => ['connection' => $connection, 'since' => $since]) {
            try {
                $answers[$key] = $this->conversationsSince($connection, $since, $firstPages[$key] ?? null);
            } catch (MetaApiException $exception) {
                $answers[$key] = $exception;
            }
        }

        return $answers;
    }

    /**
     * @return array<string, string|int>
     */
    private function conversationsQuery(ChannelConnection $connection): array
    {
        return [
            'platform' => $connection->provider === ChannelProvider::Facebook ? 'messenger' : 'instagram',
            'fields' => 'updated_time,messages.limit(20){id,created_time,from,to,message,attachments,shares,story}',
            'limit' => 10,
        ];
    }

    /**
     * @param  mixed  $response  Meta's answer for the first page, or why it could not be reached
     * @return list<array{id: string, updated_time: string, messages?: array{data?: list<array<string, mixed>>}}>
     *
     * @throws MetaApiException
     */
    private function conversationsSince(ChannelConnection $connection, Carbon $since, mixed $response): array
    {
        $query = $this->conversationsQuery($connection);
        $conversations = [];

        // A handful of pages at most: anything older is a backlog the account had before (or a long outage), not news.
        for ($page = 0; $page < 5; $page++) {
            if ($page > 0) {
                try {
                    $response = $this->graph($connection)->get("{$connection->external_id}/conversations", $query);
                } catch (ConnectionException $exception) {
                    $response = $exception;
                }
            }

            if (! $response instanceof Response) {
                throw new MetaApiException('Meta could not be reached: '.($response instanceof Throwable ? $response->getMessage() : 'no answer'));
            }

            $this->ensure($response, 'list the conversations', 'data');

            foreach ((array) $response->json('data') as $conversation) {
                if (Carbon::parse((string) ($conversation['updated_time'] ?? '1970-01-01'))->lt($since)) {
                    return $conversations;
                }

                $conversations[] = $conversation;
            }

            $after = $response->json('paging.cursors.after');

            if ($response->json('paging.next') === null || ! is_string($after)) {
                break;
            }

            $query['after'] = $after;
        }

        return $conversations;
    }

    /**
     * The account's latest conversations, newest first, each with who it is with and its last message: the list a person
     * picks a chat from to import it.
     *
     * @return list<array{id: string, updated_time?: string, participants?: array{data?: list<array<string, mixed>>}, messages?: array{data?: list<array<string, mixed>>}}>
     *
     * @throws MetaApiException
     */
    public function conversations(ChannelConnection $connection, int $limit = 25): array
    {
        try {
            $response = $this->graph($connection)->get("{$connection->external_id}/conversations", [
                'platform' => $connection->provider === ChannelProvider::Facebook ? 'messenger' : 'instagram',
                'fields' => 'updated_time,participants,messages.limit(1){id,created_time,from,message,attachments}',
                'limit' => $limit,
            ]);
        } catch (ConnectionException $exception) {
            throw new MetaApiException('Meta could not be reached: '.$exception->getMessage());
        }

        $this->ensure($response, 'list the conversations', 'data');

        return array_values(array_filter((array) $response->json('data'), fn (mixed $conversation): bool => is_array($conversation) && isset($conversation['id'])));
    }

    /**
     * One conversation's latest messages, newest first (as Meta lists them).
     *
     * @return list<array<string, mixed>>
     *
     * @throws MetaApiException
     */
    public function conversationMessages(ChannelConnection $connection, string $conversationId, int $limit = 50): array
    {
        try {
            $response = $this->graph($connection)->get($conversationId, [
                'fields' => "messages.limit({$limit}){id,created_time,from,to,message,attachments,shares,story}",
            ]);
        } catch (ConnectionException $exception) {
            throw new MetaApiException('Meta could not be reached: '.$exception->getMessage());
        }

        $this->ensure($response, 'read the conversation', 'messages');

        return array_values(array_filter((array) $response->json('messages.data'), 'is_array'));
    }

    /**
     * The buyer's display name (and Instagram username), best effort: null when Meta does not share it.
     *
     * @return array{name: string|null, username: string|null}
     */
    public function profile(ChannelConnection $connection, string $buyerId): array
    {
        // WhatsApp sends the buyer's name with each message; there is nothing to ask.
        if ($connection->provider === ChannelProvider::Whatsapp) {
            return ['name' => null, 'username' => null];
        }

        try {
            $response = $connection->provider === ChannelProvider::Facebook
                ? $this->graph($connection)->get($buyerId, ['fields' => 'first_name,last_name'])
                : $this->graph($connection)->get($buyerId, ['fields' => 'name,username']);
        } catch (ConnectionException) {
            return ['name' => null, 'username' => null];
        }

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
     * @param  bool  $humanAgent  A person answering after the 24-hour window (allowed for 7 days with the human agent tag)
     *
     * @throws MetaApiException
     */
    public function send(ChannelConnection $connection, string $buyerId, string $text, bool $humanAgent = false, array $buttons = []): string
    {
        if ($connection->provider === ChannelProvider::Whatsapp) {
            return $this->sendWhatsapp($connection, $buyerId, $text, $buttons);
        }

        $path = $connection->external_id.'/messages';
        $payload = ['recipient' => ['id' => $buyerId], 'message' => ['text' => $text]];

        // Tapping one sends its title as the buyer's own message.
        if ($buttons !== []) {
            $payload['message']['quick_replies'] = array_map(fn (string $title): array => ['content_type' => 'text', 'title' => $title, 'payload' => $title], $buttons);
        }

        if ($humanAgent) {
            $payload['messaging_type'] = 'MESSAGE_TAG';
            $payload['tag'] = 'HUMAN_AGENT';
        } elseif ($connection->provider === ChannelProvider::Facebook) {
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
     * A free-form text message on WhatsApp. Meta only delivers it within 24 hours of the buyer's last message, and
     * such replies are free; outside that window it would take a paid template message, which this app never sends.
     *
     * @param  list<string>  $buttons
     *
     * @throws MetaApiException
     */
    private function sendWhatsapp(ChannelConnection $connection, string $buyerId, string $text, array $buttons = []): string
    {
        $response = $this->graph($connection)->post($connection->external_id.'/messages', [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $buyerId,
            ...($buttons === [] ? [
                'type' => 'text',
                'text' => ['body' => $text, 'preview_url' => false],
            ] : [
                'type' => 'interactive',
                'interactive' => [
                    'type' => 'button',
                    'body' => ['text' => $text],
                    'action' => ['buttons' => array_map(fn (string $title, int $index): array => ['type' => 'reply', 'reply' => ['id' => 'answer-'.$index, 'title' => $title]], $buttons, array_keys($buttons))],
                ],
            ]),
        ]);

        $id = $response->json('messages.0.id');

        if ($response->failed() || ! is_string($id)) {
            throw MetaApiException::fromResponse($response, 'send the WhatsApp message');
        }

        return $id;
    }

    /**
     * Sends a picture into the buyer's thread; Meta downloads it from the public link. Returns Meta's message id.
     *
     * @throws MetaApiException
     */
    public function sendImage(ChannelConnection $connection, string $buyerId, string $imageUrl): string
    {
        if ($connection->provider === ChannelProvider::Whatsapp) {
            $response = $this->graph($connection)->post($connection->external_id.'/messages', [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $buyerId,
                'type' => 'image',
                'image' => ['link' => $imageUrl],
            ]);

            $id = $response->json('messages.0.id');

            if ($response->failed() || ! is_string($id)) {
                throw MetaApiException::fromResponse($response, 'send the WhatsApp photo');
            }

            return $id;
        }

        $payload = [
            'recipient' => ['id' => $buyerId],
            'message' => ['attachment' => ['type' => 'image', 'payload' => ['url' => $imageUrl, 'is_reusable' => false]]],
        ];

        if ($connection->provider === ChannelProvider::Facebook) {
            $payload['messaging_type'] = 'RESPONSE';
        }

        $response = $this->graph($connection)->post($connection->external_id.'/messages', $payload);

        if ($response->failed() || ! is_string($response->json('message_id'))) {
            throw MetaApiException::fromResponse($response, 'send the photo');
        }

        return $response->json('message_id');
    }

    /**
     * A photo, video, voice note or file a buyer sent on WhatsApp: Meta gives its id, then a short-lived link that only
     * opens with the account's token. Null when too big or gone.
     *
     * @return array{bytes: string, mime: string}|null
     */
    public function downloadWhatsappMedia(ChannelConnection $connection, string $mediaId): ?array
    {
        try {
            $info = $this->graph($connection)->get($mediaId);
            $url = $info->json('url');

            if ($info->failed() || ! is_string($url) || ! str_starts_with($url, 'https://') || (int) $info->json('file_size') > self::MAX_MEDIA_BYTES) {
                return null;
            }

            $file = Http::withToken((string) $connection->access_token)->timeout(20)->get($url);
        } catch (ConnectionException) {
            return null;
        }

        $bytes = $file->successful() ? $file->body() : '';

        if ($bytes === '' || strlen($bytes) > self::MAX_MEDIA_BYTES) {
            return null;
        }

        return ['bytes' => $bytes, 'mime' => (string) ($info->json('mime_type') ?: strtok((string) $file->header('Content-Type'), ';') ?: 'application/octet-stream')];
    }

    /**
     * Answers a comment with a private message to its writer (Meta allows one, within 7 days of the comment).
     * Returns the buyer's messaging id (on Facebook it differs from the commenter's id) and the message id.
     *
     * @return array{recipientId: string, mid: string}
     *
     * @throws MetaApiException
     */
    public function privateReply(ChannelConnection $connection, string $commentId, string $text): array
    {
        $response = $this->graph($connection)->post($connection->external_id.'/messages', ['recipient' => ['comment_id' => $commentId], 'message' => ['text' => $text]]);

        if ($response->failed() || ! is_string($response->json('message_id'))) {
            throw MetaApiException::fromResponse($response, 'answer the comment');
        }

        return ['recipientId' => (string) $response->json('recipient_id'), 'mid' => (string) $response->json('message_id')];
    }

    /**
     * A short public answer under the comment ("we sent you a message").
     *
     * @throws MetaApiException
     */
    public function replyToComment(ChannelConnection $connection, string $commentId, string $text): void
    {
        $path = $connection->provider === ChannelProvider::Facebook ? $commentId.'/comments' : $commentId.'/replies';
        $response = $this->graph($connection)->post($path, ['message' => $text]);

        if ($response->failed()) {
            throw MetaApiException::fromResponse($response, 'reply under the comment');
        }
    }

    /**
     * What a post, reel or story is: its caption, link and picture. Best effort (stories expire, some posts are not shared).
     *
     * @return array{caption: string|null, permalink: string|null, imageUrl: string|null}|null
     */
    public function postInfo(ChannelConnection $connection, ?string $mediaId, ?string $postId): ?array
    {
        try {
            $response = $this->postResponse($connection, $mediaId, $postId);
        } catch (ConnectionException) {
            return null;
        }

        if ($response === null || $response->failed()) {
            return null;
        }

        return [
            'caption' => $response->json('caption') ?? $response->json('message'),
            'permalink' => $response->json('permalink') ?? $response->json('permalink_url'),
            // A video's picture is its thumbnail.
            'imageUrl' => $response->json('media_type') === 'VIDEO' ? $response->json('thumbnail_url') : ($response->json('media_url') ?? $response->json('full_picture')),
        ];
    }

    private function postResponse(ChannelConnection $connection, ?string $mediaId, ?string $postId): ?Response
    {
        return match (true) {
            $connection->provider === ChannelProvider::Instagram && $mediaId !== null => $this->graph($connection)->get($mediaId, ['fields' => 'caption,permalink,media_url,thumbnail_url,media_type']),
            $connection->provider === ChannelProvider::Facebook && $postId !== null => $this->graph($connection)->get($postId, ['fields' => 'message,permalink_url,full_picture']),
            default => null,
        };
    }

    /**
     * Downloads a picture or file Meta links to (its links expire, so chats keep their own copy). Null when too big or gone.
     *
     * @return array{bytes: string, mime: string}|null
     */
    public function download(string $url): ?array
    {
        if (! str_starts_with($url, 'https://')) {
            return null;
        }

        try {
            $response = Http::timeout(20)->get($url);
        } catch (ConnectionException) {
            // Unreachable or timed out: the chat keeps the message without its copy of the file.
            return null;
        }

        $bytes = $response->successful() ? $response->body() : '';

        if ($bytes === '' || strlen($bytes) > self::MAX_MEDIA_BYTES) {
            return null;
        }

        return ['bytes' => $bytes, 'mime' => strtok((string) $response->header('Content-Type'), ';') ?: 'application/octet-stream'];
    }

    /**
     * @return list<array{external_id: string, name: string, username: string|null, access_token: string, token_expires_at: Carbon|null, meta_user_id: string|null}>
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

        $userToken = (string) $long->json('access_token');
        $pages = Http::get("{$base}/me/accounts", ['fields' => 'id,name,access_token', 'access_token' => $userToken]);
        $this->ensure($pages, 'list your Facebook Pages', 'data');
        $metaUserId = $this->metaUserId($base, $userToken);

        /** @var list<array{id: string, name: string, access_token: string}> $shared */
        $shared = $pages->json('data');

        // Facebook Login for Business records the ticked Pages on the token, and /me/accounts may leave them out.
        if ($shared === []) {
            $shared = $this->grantedPages($base, $userToken);
        }

        $accounts = [];

        foreach ($shared as $page) {
            $subscribe = Http::post("{$base}/{$page['id']}/subscribed_apps", [
                'subscribed_fields' => 'messages,message_echoes,feed',
                'access_token' => $page['access_token'],
            ]);

            // Comments ("feed") need the Page engagement permissions, which a login configuration may not include yet:
            // messages still connect, and comments start once those permissions are added and the Page is connected again.
            if (! $subscribe->successful() || $subscribe->json('success') !== true) {
                Log::info('Facebook Page subscribed without comments (permissions for them missing)', ['page' => $page['id'], 'error' => Redactor::scrub((string) $subscribe->json('error.message'))]);
                $subscribe = Http::post("{$base}/{$page['id']}/subscribed_apps", [
                    'subscribed_fields' => 'messages,message_echoes',
                    'access_token' => $page['access_token'],
                ]);
            }

            $this->ensure($subscribe, "subscribe “{$page['name']}” to messages", 'success');

            $accounts[] = [
                'external_id' => (string) $page['id'],
                'name' => (string) $page['name'],
                'username' => null,
                'access_token' => (string) $page['access_token'],
                'token_expires_at' => null,
                'meta_user_id' => $metaUserId,
            ];
        }

        return $accounts;
    }

    /**
     * @return list<array{external_id: string, name: string, username: string|null, access_token: string, token_expires_at: Carbon|null, meta_user_id: string|null}>
     */
    private function connectInstagram(string $code, string $redirectUri): array
    {
        $base = 'https://graph.facebook.com/'.$this->version();

        // A system-user token for the shared Instagram accounts; its lifetime is set on the login configuration.
        $login = Http::get("{$base}/oauth/access_token", [
            'client_id' => config('services.meta.app_id'),
            'client_secret' => config('services.meta.app_secret'),
            'redirect_uri' => $redirectUri,
            'code' => $code,
        ]);
        $this->ensure($login, 'accept the Instagram login', 'access_token');
        $token = (string) $login->json('access_token');

        $shared = Http::get("{$base}/me/assigned_instagram_accounts", ['fields' => 'id,username', 'access_token' => $token]);
        $this->ensure($shared, 'list your Instagram accounts', 'data');
        $metaUserId = $this->metaUserId($base, $token);

        $accounts = [];

        foreach ($shared->json('data') as $account) {
            $subscribe = Http::asForm()->post("{$base}/{$account['id']}/subscribed_apps", [
                'subscribed_fields' => 'messages,comments',
                'access_token' => $token,
            ]);
            $this->ensure($subscribe, "subscribe @{$account['username']} to messages", 'success');

            $accounts[] = [
                'external_id' => (string) $account['id'],
                'name' => (string) $account['username'],
                'username' => $account['username'] ?? null,
                'access_token' => $token,
                'token_expires_at' => $this->expiry($login),
                'meta_user_id' => $metaUserId,
            ];
        }

        return $accounts;
    }

    /**
     * Embedded Signup finished: the WhatsApp Business Accounts the owner shared (read from the token, as Meta advises for
     * the redirect flow), each subscribed to webhooks, and each of their numbers ready for the Cloud API.
     *
     * @return list<array{external_id: string, name: string, username: string|null, access_token: string, token_expires_at: Carbon|null, meta_user_id: string|null, business_account_id: string, registration_pin?: string}>
     *
     * @throws MetaApiException
     */
    private function connectWhatsapp(string $code, string $redirectUri): array
    {
        $base = 'https://graph.facebook.com/'.$this->version();

        $login = Http::get("{$base}/oauth/access_token", [
            'client_id' => config('services.meta.app_id'),
            'client_secret' => config('services.meta.app_secret'),
            'redirect_uri' => $redirectUri,
            'code' => $code,
        ]);
        $this->ensure($login, 'accept the WhatsApp login', 'access_token');
        $token = (string) $login->json('access_token');

        $debug = Http::get("{$base}/debug_token", [
            'input_token' => $token,
            'access_token' => config('services.meta.app_id').'|'.config('services.meta.app_secret'),
        ]);

        $businessAccountIds = collect($debug->json('data.granular_scopes') ?? [])
            ->filter(fn (mixed $scope): bool => is_array($scope) && in_array($scope['scope'] ?? null, ['whatsapp_business_management', 'whatsapp_business_messaging'], true))
            ->flatMap(fn (array $scope): array => (array) ($scope['target_ids'] ?? []))
            ->map(fn (mixed $id): string => (string) $id)
            ->unique()
            ->values();

        if ($businessAccountIds->isEmpty()) {
            Log::warning('WhatsApp login shared no WhatsApp Business Account', ['granted' => $debug->json('data.scopes'), 'error' => Redactor::scrub((string) $debug->json('error.message'))]);

            return [];
        }

        $metaUserId = $this->metaUserId($base, $token);
        $accounts = [];

        foreach ($businessAccountIds as $businessAccountId) {
            $subscribe = Http::withToken($token)->post("{$base}/{$businessAccountId}/subscribed_apps");
            $this->ensure($subscribe, 'subscribe the WhatsApp Business Account to messages', 'success');

            $numbers = Http::withToken($token)->get("{$base}/{$businessAccountId}/phone_numbers", [
                'fields' => 'id,display_phone_number,verified_name,platform_type,status,is_on_biz_app',
            ]);
            $this->ensure($numbers, 'list the WhatsApp numbers', 'data');

            foreach ((array) $numbers->json('data') as $number) {
                if (! is_array($number) || ! isset($number['id'])) {
                    continue;
                }

                $account = [
                    'external_id' => (string) $number['id'],
                    'business_account_id' => $businessAccountId,
                    'name' => (string) ($number['verified_name'] ?? $number['display_phone_number'] ?? $number['id']),
                    'username' => isset($number['display_phone_number']) ? (string) $number['display_phone_number'] : null,
                    'access_token' => $token,
                    'token_expires_at' => $this->expiry($login),
                    'meta_user_id' => $metaUserId,
                ];

                // A number shared with the WhatsApp Business app is registered already; registering it again would take it off the phone.
                if (($number['is_on_biz_app'] ?? false) === true) {
                    $this->finishSharingWithPhone($base, $token, $account['external_id']);
                } elseif (($number['platform_type'] ?? null) !== 'CLOUD_API') {
                    // A new number has to be registered for the Cloud API once, which sets its two-step verification PIN.
                    $pin = (string) random_int(100000, 999999);
                    $register = Http::withToken($token)->post("{$base}/{$number['id']}/register", ['messaging_product' => 'whatsapp', 'pin' => $pin]);
                    $this->ensure($register, 'register '.($account['username'] ?? 'the number').' for WhatsApp messages', 'success');
                    $account['registration_pin'] = $pin;
                }

                $accounts[] = $account;
            }
        }

        return $accounts;
    }

    /**
     * Meta wants the phone's contacts and history asked for within a day, or the number has to be connected again. We do
     * not use them: their webhooks are not subscribed to, so nothing of the owner's old chats reaches us. Each can be
     * asked for once, so a later login is refused here, and that is fine.
     */
    private function finishSharingWithPhone(string $base, string $token, string $phoneNumberId): void
    {
        foreach (['smb_app_state_sync', 'history'] as $type) {
            try {
                $sync = Http::withToken($token)->post("{$base}/{$phoneNumberId}/smb_app_data", ['messaging_product' => 'whatsapp', 'sync_type' => $type]);
            } catch (ConnectionException $exception) {
                Log::warning('WhatsApp phone sync could not be asked for', ['number' => $phoneNumberId, 'type' => $type, 'error' => Redactor::scrub($exception->getMessage())]);

                continue;
            }

            if ($sync->failed()) {
                Log::warning('WhatsApp phone sync was refused', ['number' => $phoneNumberId, 'type' => $type, 'error' => Redactor::scrub((string) $sync->json('error.message'))]);
            }
        }
    }

    /**
     * The Pages the person ticked in Meta's login window, read from the token's granted permissions, each with its own
     * Page token. Empty when Meta lists none.
     *
     * @return list<array{id: string, name: string, access_token: string}>
     */
    private function grantedPages(string $base, string $userToken): array
    {
        $debug = Http::get("{$base}/debug_token", [
            'input_token' => $userToken,
            'access_token' => config('services.meta.app_id').'|'.config('services.meta.app_secret'),
        ]);

        $pageIds = collect($debug->json('data.granular_scopes') ?? [])
            ->filter(fn (array $scope): bool => in_array($scope['scope'] ?? null, ['pages_messaging', 'pages_show_list', 'pages_manage_metadata'], true))
            ->flatMap(fn (array $scope): array => $scope['target_ids'] ?? [])
            ->unique()
            ->values();

        Log::info('Facebook /me/accounts was empty; Pages read from the login instead', [
            'token_type' => $debug->json('data.type'),
            'granted' => $debug->json('data.scopes'),
            'pages' => $pageIds->all(),
            'error' => $debug->json('error.message'),
        ]);

        return $pageIds
            ->map(fn (string $pageId): Response => Http::get("{$base}/{$pageId}", ['fields' => 'id,name,access_token', 'access_token' => $userToken]))
            ->filter(function (Response $page): bool {
                $usable = $page->successful() && is_string($page->json('access_token'));

                // Usually the person reaches the Page only through a business portfolio, without a role on the Page itself.
                if (! $usable) {
                    Log::warning('Facebook did not give a token for a granted Page', ['status' => $page->status(), 'page' => $page->json('id'), 'fields' => array_keys($page->json() ?? []), 'error' => Redactor::scrub(json_encode($page->json('error')) ?: '')]);
                }

                return $usable;
            })
            ->map(fn (Response $page): array => ['id' => (string) $page->json('id'), 'name' => (string) $page->json('name'), 'access_token' => (string) $page->json('access_token')])
            ->values()
            ->all();
    }

    /**
     * The id Meta gives this person in our app. Meta's deauthorize and data deletion callbacks name them by it.
     */
    private function metaUserId(string $base, string $token): ?string
    {
        $me = Http::get("{$base}/me", ['fields' => 'id', 'access_token' => $token]);

        return $me->successful() && $me->json('id') !== null ? (string) $me->json('id') : null;
    }

    /**
     * The permissions the account's login granted, asked once every few minutes. Null when Meta could not say.
     *
     * @return list<string>|null
     */
    public function grantedPermissions(ChannelConnection $connection): ?array
    {
        $key = 'meta.permissions.'.$connection->id.'.'.substr(hash('sha256', (string) $connection->access_token), 0, 12);

        /** @var list<string>|null */
        return Cache::remember($key, now()->addMinutes(10), function () use ($connection): ?array {
            try {
                $debug = Http::timeout(10)->get('https://graph.facebook.com/'.$this->version().'/debug_token', [
                    'input_token' => $connection->access_token,
                    'access_token' => config('services.meta.app_id').'|'.config('services.meta.app_secret'),
                ]);
            } catch (ConnectionException) {
                return null;
            }

            $scopes = $debug->json('data.scopes');

            return $debug->successful() && is_array($scopes) ? array_values(array_map('strval', $scopes)) : null;
        });
    }

    /**
     * Whether posts can be published on this account: its login granted the publishing permission. Null when unknown.
     */
    public function canPublish(ChannelConnection $connection): ?bool
    {
        if ($connection->provider->isMessagingOnly()) {
            return false;
        }

        if ($connection->is_demo) {
            return true;
        }

        $granted = $this->grantedPermissions($connection);

        return $granted === null ? null : in_array(self::PUBLISH_PERMISSIONS[$connection->provider->value], $granted, true);
    }

    /**
     * Publishes photos with a caption: one photo as a single post, several as a carousel (Instagram) or a multi-photo
     * post (Facebook). Meta downloads the photos from the given public links.
     *
     * @param  list<string>  $imageUrls  Public JPEG links, in order
     * @return array{id: string, permalink: string|null}
     *
     * @throws MetaApiException
     */
    public function publishPhotos(ChannelConnection $connection, array $imageUrls, string $caption): array
    {
        return $connection->provider === ChannelProvider::Instagram
            ? $this->publishOnInstagram($connection, $imageUrls, $caption)
            : $this->publishOnFacebook($connection, $imageUrls, $caption);
    }

    /**
     * Instagram's two steps: upload the photos as a container (with one child per photo for a carousel), wait until
     * Instagram has processed it, then publish it.
     *
     * @param  list<string>  $imageUrls
     * @return array{id: string, permalink: string|null}
     *
     * @throws MetaApiException
     */
    private function publishOnInstagram(ChannelConnection $connection, array $imageUrls, string $caption): array
    {
        $account = $connection->external_id;

        if (count($imageUrls) === 1) {
            $container = $this->created($this->publisher($connection)->post("{$account}/media", ['image_url' => $imageUrls[0], 'caption' => $caption]), 'upload the photo');
        } else {
            $children = array_map(
                fn (string $url): string => $this->created($this->publisher($connection)->post("{$account}/media", ['image_url' => $url, 'is_carousel_item' => true]), 'upload a photo of the carousel'),
                $imageUrls,
            );
            array_map(fn (string $child) => $this->waitUntilReady($connection, $child), $children);
            $container = $this->created($this->publisher($connection)->post("{$account}/media", ['media_type' => 'CAROUSEL', 'children' => implode(',', $children), 'caption' => $caption]), 'make the carousel');
        }

        $this->waitUntilReady($connection, $container);
        $mediaId = $this->created($this->publisher($connection)->post("{$account}/media_publish", ['creation_id' => $container]), 'publish the post');
        $permalink = $this->graph($connection)->get($mediaId, ['fields' => 'permalink'])->json('permalink');

        return ['id' => $mediaId, 'permalink' => is_string($permalink) ? $permalink : null];
    }

    /**
     * Instagram processes an uploaded photo before it can be published: asks until it is ready (or failed).
     *
     * @throws MetaApiException
     */
    private function waitUntilReady(ChannelConnection $connection, string $containerId): void
    {
        for ($check = 0; $check < self::READY_CHECKS; $check++) {
            $response = $this->graph($connection)->get($containerId, ['fields' => 'status_code,status']);
            $status = $response->json('status_code');

            if ($status === 'FINISHED' || $status === 'PUBLISHED') {
                return;
            }

            if ($status === 'ERROR' || $status === 'EXPIRED' || $response->failed()) {
                throw $response->failed()
                    ? MetaApiException::fromResponse($response, 'process the photo')
                    : new MetaApiException('Instagram could not process the photo: '.($response->json('status') ?? $status));
            }

            Sleep::for(self::READY_CHECK_SECONDS)->seconds();
        }

        throw new MetaApiException('Instagram is still processing the photo. Try again in a few minutes.');
    }

    /**
     * A Page post: one photo straight away, or several photos uploaded unpublished and attached to one post.
     *
     * @param  list<string>  $imageUrls
     * @return array{id: string, permalink: string|null}
     *
     * @throws MetaApiException
     */
    private function publishOnFacebook(ChannelConnection $connection, array $imageUrls, string $caption): array
    {
        $page = $connection->external_id;

        if (count($imageUrls) === 1) {
            $response = $this->publisher($connection)->post("{$page}/photos", ['url' => $imageUrls[0], 'message' => $caption, 'published' => true]);

            if ($response->failed() || ! is_string($response->json('post_id') ?? $response->json('id'))) {
                throw MetaApiException::fromResponse($response, 'publish the post');
            }

            $postId = (string) ($response->json('post_id') ?? $response->json('id'));
        } else {
            $photos = array_map(
                fn (string $url): array => ['media_fbid' => $this->created($this->publisher($connection)->post("{$page}/photos", ['url' => $url, 'published' => false]), 'upload a photo')],
                $imageUrls,
            );
            $postId = $this->created($this->publisher($connection)->post("{$page}/feed", ['message' => $caption, 'attached_media' => $photos]), 'publish the post');
        }

        $permalink = $this->graph($connection)->get($postId, ['fields' => 'permalink_url'])->json('permalink_url');

        return ['id' => $postId, 'permalink' => is_string($permalink) ? $permalink : null];
    }

    /**
     * One page of what is on the account, newest first: every post, whether it was made here or in Meta's own apps.
     * `next` is the cursor for the page after this one, null at the end.
     *
     * @return array{items: list<array{id: string, caption: string|null, permalink: string|null, imageUrl: string|null, imageUrls: list<string>, photos: int, video: bool, publishedAt: string|null, likes: int|null, comments: int|null, shares: int|null}>, next: string|null}
     *
     * @throws MetaApiException
     */
    public function accountPosts(ChannelConnection $connection, ?string $after = null, int $limit = 10): array
    {
        $query = array_filter(['limit' => $limit, 'after' => $after]);
        $facebookFields = 'id,message,permalink_url,full_picture,created_time,attachments{type,media{image{src}},subattachments.limit(20){type,media{image{src}}}},shares';
        // Reaction and comment counts need pages_read_user_content; a Page connected before it was asked for has the
        // posts without them, so the feed still loads (and stops asking for them for a while).
        $countsKey = "meta.no-post-counts.{$connection->id}";
        $withCounts = ! Cache::has($countsKey);

        try {
            if ($connection->provider === ChannelProvider::Instagram) {
                $response = $this->graph($connection)->get("{$connection->external_id}/media", $query + [
                    'fields' => 'id,caption,permalink,media_type,media_url,thumbnail_url,timestamp,like_count,comments_count,children{media_type,media_url,thumbnail_url}',
                ]);
            } else {
                $response = $this->graph($connection)->get("{$connection->external_id}/published_posts", $query + [
                    'fields' => $facebookFields.($withCounts ? ',reactions.summary(total_count).limit(0),comments.summary(total_count).limit(0)' : ''),
                ]);

                if ($withCounts && $response->failed() && (int) $response->json('error.code') === 10) {
                    Cache::put($countsKey, true, now()->addHour());
                    $response = $this->graph($connection)->get("{$connection->external_id}/published_posts", $query + ['fields' => $facebookFields]);
                }
            }
        } catch (ConnectionException $exception) {
            throw new MetaApiException('Meta did not answer: '.$exception->getMessage(), 504);
        }

        if ($response->failed() || ! is_array($response->json('data'))) {
            throw MetaApiException::fromResponse($response, 'list the posts');
        }

        $items = [];

        foreach ($response->json('data') as $row) {
            if (is_array($row) && isset($row['id'])) {
                $items[] = $connection->provider === ChannelProvider::Instagram ? $this->instagramPost($row) : $this->facebookPost($row);
            }
        }

        $next = $response->json('paging.next') !== null ? $response->json('paging.cursors.after') : null;

        return ['items' => $items, 'next' => is_string($next) && $next !== '' ? $next : null];
    }

    /**
     * What opening one post needs beyond the feed: every photo and video to show, whether the account liked it (Facebook)
     * and whether it takes comments (Instagram).
     *
     * @return array{media: list<array{type: string, url: string, poster: string|null}>, liked: bool|null, commentsEnabled: bool|null}
     *
     * @throws MetaApiException
     */
    public function postDetails(ChannelConnection $connection, string $postId): array
    {
        $instagram = $connection->provider === ChannelProvider::Instagram;
        $response = $this->engage($connection, 'get', $postId, ['fields' => $instagram
            ? 'media_type,media_url,thumbnail_url,is_comment_enabled,children{media_type,media_url,thumbnail_url}'
            : 'attachments{type,media{image{src},source},subattachments.limit(20){type,media{image{src},source}}},likes.summary(true).limit(0)',
        ], 'open the post');

        $parts = $instagram
            ? (data_get($response->json(), 'children.data') ?? [$response->json()])
            : (data_get($response->json(), 'attachments.data.0.subattachments.data') ?? data_get($response->json(), 'attachments.data') ?? []);
        $media = [];

        foreach ($parts as $part) {
            $video = $instagram ? in_array($part['media_type'] ?? null, ['VIDEO', 'REELS'], true) : str_contains((string) ($part['type'] ?? ''), 'video');
            $poster = $instagram ? ($part['thumbnail_url'] ?? null) : data_get($part, 'media.image.src');
            $source = $instagram ? ($part['media_url'] ?? null) : ($video ? data_get($part, 'media.source') : $poster);

            if (is_string($source) && $source !== '') {
                $media[] = ['type' => $video ? 'video' : 'image', 'url' => $source, 'poster' => is_string($poster) ? $poster : null];
            }
        }

        return [
            'media' => $media,
            'liked' => $instagram ? null : (bool) $response->json('likes.summary.has_liked'),
            'commentsEnabled' => $instagram ? (bool) ($response->json('is_comment_enabled') ?? true) : null,
        ];
    }

    /**
     * The comments under a post, newest first, each with its replies.
     *
     * @return array{comments: list<array{id: string, author: string|null, avatar: string|null, text: string, time: string|null, likes: int, liked: bool|null, hidden: bool, own: bool, replies: list<array<string, mixed>>}>, next: string|null}
     *
     * @throws MetaApiException
     */
    public function postComments(ChannelConnection $connection, string $postId, ?string $after = null): array
    {
        if ($connection->provider === ChannelProvider::Instagram) {
            $fields = 'id,text,username,timestamp,like_count,hidden';
            $query = ['fields' => "{$fields},replies.limit(50){{$fields}}"];
        } else {
            $fields = 'id,message,from{id,name,picture},created_time,like_count,user_likes,is_hidden';
            $query = ['fields' => "{$fields},comments.limit(50){{$fields}}", 'order' => 'reverse_chronological'];
        }

        $response = $this->engage($connection, 'get', "{$postId}/comments", array_filter($query + ['limit' => 25, 'after' => $after]), 'read the comments');
        $next = $response->json('paging.next') !== null ? $response->json('paging.cursors.after') : null;

        return [
            'comments' => array_values(array_map(fn (array $row): array => $this->comment($connection, $row), (array) $response->json('data'))),
            'next' => is_string($next) && $next !== '' ? $next : null,
        ];
    }

    /**
     * The account's own comment under a post.
     *
     * @throws MetaApiException
     */
    public function commentOnPost(ChannelConnection $connection, string $postId, string $text): void
    {
        $this->engage($connection, 'post', "{$postId}/comments", ['message' => $text], 'comment on the post');
    }

    /**
     * Who wrote a comment, for a private reply; null when it is the account's own or Meta does not name the writer.
     *
     * @return array{writerId: string, name: string|null, username: string|null, text: string, at: Carbon}|null
     *
     * @throws MetaApiException
     */
    public function commentWriter(ChannelConnection $connection, string $commentId): ?array
    {
        $instagram = $connection->provider === ChannelProvider::Instagram;
        $row = $this->engage($connection, 'get', $commentId, ['fields' => $instagram ? 'text,timestamp,from{id,username}' : 'message,created_time,from{id,name}'], 'find the comment')->json();
        $writerId = (string) data_get($row, 'from.id');
        $time = $row[$instagram ? 'timestamp' : 'created_time'] ?? null;

        if ($writerId === '' || $writerId === $connection->external_id || ! is_string($time)) {
            return null;
        }

        return [
            'writerId' => $writerId,
            'name' => data_get($row, 'from.name'),
            'username' => data_get($row, 'from.username'),
            'text' => trim((string) ($row[$instagram ? 'text' : 'message'] ?? '')),
            'at' => Carbon::parse($time)->setTimezone(config('app.timezone')),
        ];
    }

    /**
     * Fails when the id is not a comment (a post has no such field), so comment actions can never touch a post.
     *
     * @throws MetaApiException
     */
    public function ensureComment(ChannelConnection $connection, string $commentId): void
    {
        $this->engage($connection, 'get', $commentId, ['fields' => $connection->provider === ChannelProvider::Instagram ? 'hidden,text' : 'can_hide,can_remove'], 'find the comment');
    }

    /**
     * @throws MetaApiException
     */
    public function hideComment(ChannelConnection $connection, string $commentId, bool $hidden): void
    {
        $field = $connection->provider === ChannelProvider::Instagram ? 'hide' : 'is_hidden';

        $this->engage($connection, 'post', $commentId, [$field => $hidden], 'hide the comment');
    }

    /**
     * Deletes a comment or a post.
     *
     * @throws MetaApiException
     */
    public function deleteObject(ChannelConnection $connection, string $objectId): void
    {
        $this->engage($connection, 'delete', $objectId, [], 'delete it');
    }

    /**
     * Likes or unlikes a post or comment as the Page. Instagram has no such call.
     *
     * @throws MetaApiException
     */
    public function like(ChannelConnection $connection, string $objectId, bool $liked): void
    {
        $this->engage($connection, $liked ? 'post' : 'delete', "{$objectId}/likes", [], 'like it');
    }

    /**
     * @throws MetaApiException
     */
    public function setCommentsEnabled(ChannelConnection $connection, string $mediaId, bool $enabled): void
    {
        // Instagram reads this one from the address, as a word.
        $this->engage($connection, 'post', $mediaId.'?comment_enabled='.($enabled ? 'true' : 'false'), [], 'change who can comment');
    }

    /**
     * Changes a Page post's text (Meta allows it for posts published by this app).
     *
     * @throws MetaApiException
     */
    public function editPostText(ChannelConnection $connection, string $postId, string $text): void
    {
        $this->engage($connection, 'post', $postId, ['message' => $text], 'change the post');
    }

    /**
     * @param  'get'|'post'|'delete'  $method
     * @param  array<string, mixed>  $data
     *
     * @throws MetaApiException
     */
    private function engage(ChannelConnection $connection, string $method, string $path, array $data, string $action): Response
    {
        try {
            $response = $this->graph($connection)->{$method}($path, $data);
        } catch (ConnectionException $exception) {
            throw new MetaApiException('Meta did not answer: '.$exception->getMessage(), 504);
        }

        if ($response->failed()) {
            throw MetaApiException::fromResponse($response, $action);
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{id: string, author: string|null, avatar: string|null, text: string, time: string|null, likes: int, liked: bool|null, hidden: bool, own: bool, replies: list<array<string, mixed>>}
     */
    private function comment(ChannelConnection $connection, array $row): array
    {
        $instagram = $connection->provider === ChannelProvider::Instagram;
        $author = $instagram ? ($row['username'] ?? null) : data_get($row, 'from.name');
        $time = $row[$instagram ? 'timestamp' : 'created_time'] ?? null;
        $replies = (array) data_get($row, ($instagram ? 'replies' : 'comments').'.data', []);

        // Instagram lists replies newest first; a thread reads from the oldest.
        if ($instagram) {
            $replies = array_reverse($replies);
        }

        return [
            'id' => (string) $row['id'],
            'author' => is_string($author) ? $author : null,
            'avatar' => data_get($row, 'from.picture.data.url'),
            'text' => (string) ($row[$instagram ? 'text' : 'message'] ?? ''),
            'time' => is_string($time) ? Carbon::parse($time)->toIso8601String() : null,
            'likes' => (int) ($row['like_count'] ?? 0),
            'liked' => $instagram ? null : (bool) ($row['user_likes'] ?? false),
            'hidden' => (bool) ($row[$instagram ? 'hidden' : 'is_hidden'] ?? false),
            'own' => $instagram ? $author === $connection->username : (string) data_get($row, 'from.id') === $connection->external_id,
            'replies' => array_values(array_map(fn (array $reply): array => $this->comment($connection, $reply), $replies)),
        ];
    }

    /**
     * A post's results as Meta counts them: reach, views, saves, clicks and the like, by Meta's metric name. A metric
     * Meta does not have for this kind of post (a reel's watch time on a photo) is left out. A number is a total; a
     * breakdown (clicks or reactions by type) is a list of counts by type.
     *
     * @return array<string, int|array<string, int>>
     *
     * @throws MetaApiException When Meta refuses (no insights permission, expired login) or does not answer
     */
    public function postInsights(ChannelConnection $connection, string $postId): array
    {
        $metrics = $connection->provider === ChannelProvider::Instagram
            ? ['reach', 'views', 'likes', 'comments', 'shares', 'saved', 'total_interactions', 'profile_visits', 'follows', 'ig_reels_avg_watch_time']
            : ['post_total_media_view_unique', 'post_media_view', 'post_clicks', 'post_clicks_by_type', 'post_reactions_by_type_total', 'post_video_avg_time_watched'];

        $response = $this->insightsResponse($connection, $postId, $metrics);

        if ($response->successful()) {
            $values = $this->insightValues($response);

            // A Page login without read_insights is not refused: Meta answers with no numbers at all.
            if ($values === [] && $connection->provider === ChannelProvider::Facebook && ! in_array('read_insights', $this->grantedPermissions($connection) ?? ['read_insights'], true)) {
                throw new MetaApiException('Meta refused to read the post insights: (#10) the login did not grant read_insights', 403);
            }

            return $values;
        }

        // One metric this post does not have fails the whole call (code 100): ask for each on its own instead.
        if ((int) $response->json('error.code') !== 100) {
            throw MetaApiException::fromResponse($response, 'read the post insights');
        }

        $values = [];

        foreach ($metrics as $metric) {
            $single = $this->insightsResponse($connection, $postId, [$metric]);

            if ($single->successful()) {
                $values += $this->insightValues($single);
            } elseif ((int) $single->json('error.code') !== 100) {
                throw MetaApiException::fromResponse($single, 'read the post insights');
            }
        }

        return $values;
    }

    /**
     * @param  list<string>  $metrics
     *
     * @throws MetaApiException
     */
    private function insightsResponse(ChannelConnection $connection, string $postId, array $metrics): Response
    {
        try {
            // Lifetime totals; without a period Meta answers with the last two days only.
            return $this->graph($connection)->get("{$postId}/insights", ['metric' => implode(',', $metrics), 'period' => 'lifetime']);
        } catch (ConnectionException $exception) {
            throw new MetaApiException('Meta did not answer: '.$exception->getMessage(), 504);
        }
    }

    /**
     * @return array<string, int|array<string, int>>
     */
    private function insightValues(Response $response): array
    {
        $values = [];

        foreach ((array) $response->json('data') as $row) {
            if (! is_array($row) || ! is_string($row['name'] ?? null)) {
                continue;
            }

            $value = data_get($row, 'values.0.value', data_get($row, 'total_value.value'));

            if (is_numeric($value)) {
                $values[$row['name']] = (int) round((float) $value);
            } elseif (is_array($value)) {
                $values[$row['name']] = array_map(fn (mixed $count): int => (int) $count, array_filter($value, 'is_numeric'));
            }
        }

        return $values;
    }

    /**
     * The account's profile picture, for showing its posts as they look on Instagram or Facebook. Best effort, kept a few hours.
     */
    public function accountPicture(ChannelConnection $connection): ?string
    {
        return Cache::remember("meta.picture.{$connection->id}", now()->addHours(6), function () use ($connection): ?string {
            try {
                $response = $connection->provider === ChannelProvider::Instagram
                    ? $this->graph($connection)->get($connection->external_id, ['fields' => 'profile_picture_url'])
                    : $this->graph($connection)->get($connection->external_id, ['fields' => 'picture.type(large){url}']);
            } catch (ConnectionException) {
                return null;
            }

            $url = $response->json('profile_picture_url') ?? $response->json('picture.data.url');

            return $response->successful() && is_string($url) ? $url : null;
        });
    }

    /**
     * What the account says about itself, the same keys for Instagram and Facebook (null: not given, or Meta did not
     * allow reading it). A refused field set is retried with a minimal one; it throws only when nothing could be read.
     *
     * @return array{name: string|null, username: string|null, bio: string|null, category: string|null, website: string|null, phone: string|null, email: string|null, address: string|null, hours: string|null}
     *
     * @throws MetaApiException
     */
    public function businessProfile(ChannelConnection $connection): array
    {
        $instagram = $connection->provider === ChannelProvider::Instagram;
        $attempts = $instagram
            ? ['name,username,biography,website', 'name,username,biography']
            : ['name,about,description,category,phone,emails,website,single_line_address,location,hours', 'name,about'];
        $failure = null;
        $row = null;

        foreach ($attempts as $fields) {
            try {
                $response = $this->graph($connection)->get($connection->external_id, ['fields' => $fields]);
            } catch (ConnectionException $exception) {
                throw new MetaApiException('Meta did not answer: '.$exception->getMessage(), 504);
            }

            if ($response->successful() && is_array($response->json())) {
                $row = $response->json();

                break;
            }

            $failure = MetaApiException::fromResponse($response, 'read the profile');
        }

        if ($row === null) {
            throw $failure ?? new MetaApiException('Could not read the profile.', 500);
        }

        $text = static function (mixed $value): ?string {
            $value = is_string($value) ? trim($value) : '';

            return $value === '' ? null : $value;
        };
        $location = is_array($row['location'] ?? null) ? $row['location'] : [];
        $address = $text($row['single_line_address'] ?? null) ?? $text(implode(', ', array_filter([
            $text($location['street'] ?? null), $text($location['city'] ?? null), $text($location['country'] ?? null),
        ])));
        $hours = [];

        foreach (is_array($row['hours'] ?? null) ? $row['hours'] : [] as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $hours[] = $key.': '.$value;
            }
        }

        $emails = is_array($row['emails'] ?? null) ? $row['emails'] : [];

        return [
            'name' => $text($row['name'] ?? null),
            'username' => $text($row['username'] ?? null),
            'bio' => $text($row['biography'] ?? null) ?? $text($row['about'] ?? null) ?? $text($row['description'] ?? null),
            'category' => $text($row['category'] ?? null),
            'website' => $text($row['website'] ?? null),
            'phone' => $text($row['phone'] ?? null),
            'email' => $text($emails[0] ?? null),
            'address' => $address,
            'hours' => $hours === [] ? null : implode('; ', $hours),
        ];
    }

    /**
     * Captions of the account's newest posts, text only, for reading what the business does. A failure gives what was read.
     *
     * @return list<string>
     */
    public function recentCaptions(ChannelConnection $connection, int $max = 30): array
    {
        $captions = [];
        $after = null;

        try {
            for ($page = 0; $page < 4 && count($captions) < $max; $page++) {
                $posts = $this->accountPosts($connection, $after, 25);

                foreach ($posts['items'] as $post) {
                    $caption = trim((string) preg_replace('/\s+/u', ' ', (string) $post['caption']));

                    if ($caption !== '') {
                        $captions[] = mb_substr($caption, 0, 600);
                    }
                }

                $after = $posts['next'];

                if ($after === null) {
                    break;
                }
            }
        } catch (MetaApiException) {
            // Posts are a bonus: the profile alone can still be read.
        }

        return array_slice($captions, 0, $max);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{id: string, caption: string|null, permalink: string|null, imageUrl: string|null, imageUrls: list<string>, photos: int, video: bool, publishedAt: string|null, likes: int|null, comments: int|null, shares: int|null}
     */
    private function instagramPost(array $row): array
    {
        $video = in_array($row['media_type'] ?? null, ['VIDEO', 'REELS'], true);
        $children = data_get($row, 'children.data');
        $imageUrl = ($video ? ($row['thumbnail_url'] ?? null) : null) ?? $row['media_url'] ?? null;
        $imageUrls = [];

        foreach (is_array($children) ? $children : [] as $child) {
            $isVideo = is_array($child) && in_array($child['media_type'] ?? null, ['VIDEO', 'REELS'], true);
            $url = is_array($child) ? ($isVideo ? ($child['thumbnail_url'] ?? null) : ($child['media_url'] ?? null)) : null;

            if (is_string($url) && $url !== '') {
                $imageUrls[] = $url;
            }
        }

        if ($imageUrls === [] && is_string($imageUrl) && $imageUrl !== '') {
            $imageUrls = [$imageUrl];
        }

        return [
            'id' => (string) $row['id'],
            'caption' => is_string($row['caption'] ?? null) ? $row['caption'] : null,
            'permalink' => is_string($row['permalink'] ?? null) ? $row['permalink'] : null,
            'imageUrl' => $imageUrl,
            'imageUrls' => $imageUrls,
            'photos' => is_array($children) ? max(1, count($children)) : 1,
            'video' => $video,
            'publishedAt' => is_string($row['timestamp'] ?? null) ? Carbon::parse($row['timestamp'])->toIso8601String() : null,
            'likes' => isset($row['like_count']) ? (int) $row['like_count'] : null,
            'comments' => isset($row['comments_count']) ? (int) $row['comments_count'] : null,
            'shares' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{id: string, caption: string|null, permalink: string|null, imageUrl: string|null, imageUrls: list<string>, photos: int, video: bool, publishedAt: string|null, likes: int|null, comments: int|null, shares: int|null}
     */
    private function facebookPost(array $row): array
    {
        $type = (string) data_get($row, 'attachments.data.0.type', '');
        $parts = data_get($row, 'attachments.data.0.subattachments.data');
        $imageUrls = [];

        foreach (is_array($parts) ? $parts : [] as $part) {
            $url = is_array($part) ? data_get($part, 'media.image.src') : null;

            if (is_string($url) && $url !== '') {
                $imageUrls[] = $url;
            }
        }

        if ($imageUrls === [] && is_string($row['full_picture'] ?? null)) {
            $imageUrls = [$row['full_picture']];
        }

        return [
            'id' => (string) $row['id'],
            'caption' => is_string($row['message'] ?? null) ? $row['message'] : null,
            'permalink' => is_string($row['permalink_url'] ?? null) ? $row['permalink_url'] : null,
            'imageUrl' => is_string($row['full_picture'] ?? null) ? $row['full_picture'] : null,
            'imageUrls' => $imageUrls,
            'photos' => is_array($parts) ? max(1, count($parts)) : (isset($row['full_picture']) ? 1 : 0),
            'video' => str_contains($type, 'video'),
            'publishedAt' => is_string($row['created_time'] ?? null) ? Carbon::parse($row['created_time'])->toIso8601String() : null,
            'likes' => is_numeric($likes = data_get($row, 'reactions.summary.total_count')) ? (int) $likes : null,
            'comments' => is_numeric($comments = data_get($row, 'comments.summary.total_count')) ? (int) $comments : null,
            'shares' => (int) data_get($row, 'shares.count', 0),
        ];
    }

    /**
     * The id Meta answered with, or why it refused.
     *
     * @throws MetaApiException
     */
    private function created(Response $response, string $action): string
    {
        $id = $response->json('id');

        if ($response->failed() || ! is_string($id) || $id === '') {
            throw MetaApiException::fromResponse($response, $action);
        }

        return $id;
    }

    /**
     * Publishing waits for Meta to download the photos, so it gets more time than other calls.
     */
    private function publisher(ChannelConnection $connection): PendingRequest
    {
        return $this->graph($connection)->timeout(90);
    }

    private function graph(ChannelConnection $connection): PendingRequest
    {
        return $this->authorized(Http::createPendingRequest(), $connection);
    }

    private function authorized(PendingRequest $request, ChannelConnection $connection): PendingRequest
    {
        return $request->baseUrl('https://graph.facebook.com/'.$this->version())->withToken((string) $connection->access_token)->acceptJson()->timeout(15);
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

        // A token that never expires comes without expires_in (or with 0).
        return is_numeric($seconds) && (int) $seconds > 0 ? now()->addSeconds((int) $seconds) : null;
    }

    private function version(): string
    {
        return (string) config('services.meta.graph_version', 'v23.0');
    }
}
