<?php

namespace App\Services\Channels;

use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Scopes\ShopScope;
use App\Support\Redactor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks Meta for a connected account's newest messages and imports any the app does not have yet.
 *
 * Webhooks are the fast path, but Meta sometimes delivers late or not at all (an account dropped from the app's
 * webhook list, a reconnect, an outage on either side). This check runs every few seconds for an account whose webhooks
 * are not arriving and once a minute for one whose are (see WebhookHealth), so a buyer's message shows up either way. Messages go through the same ChannelMessageIngestor as webhooks: one already in the chat (by webhook, or
 * sent from here) is recognised by its id and skipped, so the two paths never add a message twice.
 *
 * Only messages written after the account was connected are imported, and at most a day back: older threads are history,
 * and the AI assistant must not answer them.
 */
class MetaInboxPoller
{
    /** Each check looks a little further back than the previous one, for messages Meta lists late. */
    private const OVERLAP_MINUTES = 2;

    public function __construct(private MetaClient $meta, private ChannelMessageIngestor $ingestor, private MetaApiMessages $apiMessages, private WebhookHealth $health) {}

    /**
     * @return int How many messages were added
     */
    public function poll(ChannelConnection $connection): int
    {
        // WhatsApp has no list of conversations to check: its messages only come by webhook.
        if ($connection->is_demo || ! $connection->isActive() || $connection->provider->isMessagingOnly()) {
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
                if ($exception->isTooManyCalls()) {
                    $this->health->pausePolling($connection);
                }

                Log::warning('Checking Meta for new messages failed', ['connection' => $connection->id, 'error' => Redactor::scrub($exception->getMessage())]);
            }

            return 0;
        }

        $added = 0;
        $allRead = true;

        foreach ($conversations as $conversation) {
            $messages = collect($conversation['messages']['data'] ?? [])
                ->map(fn (array $message): ?IncomingMessage => $this->apiMessages->toIncoming($connection, $message))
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

                try {
                    // Nothing is added for a message of a chat that was deleted meanwhile.
                    if ($this->ingestor->ingest($message) !== null) {
                        $added++;
                        $this->health->foundByPolling($connection, $message);
                    }
                } catch (Throwable $exception) {
                    // One chat that cannot be saved must not hold back everyone else's; it is tried again next time.
                    report($exception);
                    $allRead = false;

                    break;
                }
            }
        }

        if ($allRead) {
            $connection->forceFill(['messages_checked_at' => $checkedAt])->saveQuietly();
        }

        return $added;
    }

    private function since(ChannelConnection $connection): Carbon
    {
        $from = ($connection->messages_checked_at ?? $connection->created_at)->copy()->subMinutes(self::OVERLAP_MINUTES);

        return collect([$from, $connection->created_at, now()->subDay()])->max();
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
