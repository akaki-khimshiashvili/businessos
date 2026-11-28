<?php

namespace App\Services\Channels;

use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Scopes\ShopScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Asks Meta for a connected account's newest messages and imports any the app does not have yet.
 *
 * Webhooks are the fast path, but Meta sometimes delivers late or not at all (an account dropped from the app's
 * webhook list, a reconnect, an outage on either side). This check runs every few seconds, so a buyer's message shows up
 * either way. Messages go through the same ChannelMessageIngestor as webhooks: one already in the chat (by webhook, or
 * sent from here) is recognised by its id and skipped, so the two paths never add a message twice.
 *
 * Only messages written after the account was connected are imported, and at most a day back: older threads are history,
 * and the AI assistant must not answer them.
 */
class MetaInboxPoller
{
    /** Each check looks a little further back than the previous one, for messages Meta lists late. */
    private const OVERLAP_MINUTES = 2;

    public function __construct(private MetaClient $meta, private ChannelMessageIngestor $ingestor) {}

    /**
     * @return int How many messages were added
     */
    public function poll(ChannelConnection $connection): int
    {
        if ($connection->is_demo || ! $connection->isActive()) {
            return 0;
        }

        $checkedAt = now();
        $since = $this->since($connection);

        try {
            $conversations = $this->meta->recentConversations($connection, $since);
        } catch (MetaApiException $exception) {
            if ($exception->isExpiredLogin()) {
                $connection->markLoginExpired($exception->getMessage());
            } else {
                Log::warning('Checking Meta for new messages failed', ['connection' => $connection->id, 'error' => $exception->getMessage()]);
            }

            return 0;
        }

        $added = 0;

        foreach ($conversations as $conversation) {
            $messages = collect($conversation['messages']['data'] ?? [])
                ->map(fn (array $message): ?IncomingMessage => $this->incoming($connection, $message))
                ->filter(fn (?IncomingMessage $message): bool => $message !== null && $message->sentAt->gte($since))
                ->sortBy(fn (IncomingMessage $message): int => $message->sentAt->getTimestampMs())
                ->values();

            if ($messages->isEmpty()) {
                continue;
            }

            $known = $this->knownMessageKeys($connection, $messages->first()->buyerId);

            foreach ($messages as $message) {
                if (in_array(MetaMessageId::key($message->mid), $known, true)) {
                    continue;
                }

                $this->ingestor->ingest($message);
                $added++;
            }
        }

        $connection->forceFill(['messages_checked_at' => $checkedAt])->saveQuietly();

        return $added;
    }

    private function since(ChannelConnection $connection): Carbon
    {
        $from = ($connection->messages_checked_at ?? $connection->created_at)->copy()->subMinutes(self::OVERLAP_MINUTES);

        return collect([$from, $connection->created_at, now()->subDay()])->max();
    }

    /**
     * One message from the conversations API, in the shape webhooks give.
     *
     * @param  array<string, mixed>  $message
     */
    private function incoming(ChannelConnection $connection, array $message): ?IncomingMessage
    {
        $fromId = (string) ($message['from']['id'] ?? '');
        $fromShop = $fromId === $connection->external_id;
        $buyerId = $fromShop ? (string) ($message['to']['data'][0]['id'] ?? '') : $fromId;
        $text = trim((string) ($message['message'] ?? ''));
        [$media, $context] = $this->attachments($message);

        if (! isset($message['id'], $message['created_time']) || $buyerId === '' || $buyerId === $connection->external_id
            || ($text === '' && $media === [] && $context === null)) {
            return null;
        }

        $from = (array) ($message['from'] ?? []);

        return new IncomingMessage(
            provider: $connection->provider,
            accountId: $connection->external_id,
            buyerId: $buyerId,
            mid: (string) $message['id'],
            text: $text,
            fromShop: $fromShop,
            sentAt: Carbon::parse((string) $message['created_time'])->setTimezone(config('app.timezone')),
            attachment: $media[0]['type'] ?? null,
            media: $media,
            context: $context,
            // The API names the buyer, which saves asking Meta for their profile.
            profile: $fromShop ? null : ['name' => $from['name'] ?? null, 'username' => $from['username'] ?? null],
        );
    }

    /**
     * Photos, videos, voice notes and files, plus the story or post the message answers or shares.
     *
     * @param  array<string, mixed>  $message
     * @return array{0: list<array{type: string, url: string}>, 1: array<string, mixed>|null}
     */
    private function attachments(array $message): array
    {
        $media = [];

        foreach ((array) ($message['attachments']['data'] ?? []) as $attachment) {
            $mime = (string) ($attachment['mime_type'] ?? '');

            [$type, $url] = match (true) {
                isset($attachment['image_data']['url']) => [str_contains($mime, 'gif') ? 'sticker' : 'image', $attachment['image_data']['url']],
                isset($attachment['video_data']['url']) => ['video', $attachment['video_data']['url']],
                isset($attachment['file_url']) => [str_starts_with($mime, 'audio/') ? 'audio' : 'file', $attachment['file_url']],
                default => [null, null],
            };

            if ($type !== null && is_string($url)) {
                $media[] = ['type' => $type, 'url' => $url];
            }
        }

        $story = (array) ($message['story'] ?? []);
        $share = $message['shares']['data'][0] ?? null;

        $context = match (true) {
            isset($story['reply_to']) => ['kind' => 'story_reply', 'url' => $story['reply_to']['link'] ?? null, 'mediaId' => isset($story['reply_to']['id']) ? (string) $story['reply_to']['id'] : null],
            isset($story['mention']) => ['kind' => 'story_mention', 'url' => $story['mention']['link'] ?? null],
            is_array($share) => ['kind' => 'post_share', 'url' => null, 'permalink' => $share['link'] ?? null, 'title' => $share['name'] ?? $share['description'] ?? null],
            default => null,
        };

        return [$media, $context];
    }

    /**
     * The ids of the messages already in this buyer's chat, in a form that matches however Meta wrote them.
     *
     * @return list<string>
     */
    private function knownMessageKeys(ChannelConnection $connection, string $buyerId): array
    {
        $chat = ChatConversation::withoutGlobalScope(ShopScope::class)
            ->where('channel_connection_id', $connection->id)
            ->where('external_thread_id', $buyerId)
            ->first(['id', 'messages']);

        return collect($chat->messages ?? [])
            ->pluck('mid')
            ->filter(fn (mixed $mid): bool => is_string($mid))
            ->map(fn (string $mid): string => MetaMessageId::key($mid))
            ->values()
            ->all();
    }
}
