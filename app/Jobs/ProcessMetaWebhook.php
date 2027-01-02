<?php

namespace App\Jobs;

use App\Enums\ChannelProvider;
use App\Models\AccountPost;
use App\Models\ChannelConnection;
use App\Models\Scopes\ShopScope;
use App\Services\Channels\ChannelMessageIngestor;
use App\Services\Channels\MetaWebhookParser;
use App\Services\Channels\WebhookHealth;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One verified webhook from Meta, handled off the request so Meta gets its 200 at once (it retries slow endpoints).
 * Safe to run twice: messages already in a chat are skipped.
 */
class ProcessMetaWebhook implements ShouldQueue
{
    use Queueable;

    private const POSTS_SETTLE_SECONDS = 15;

    public int $tries = 5;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public array $payload) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 30, 120, 600];
    }

    public function handle(MetaWebhookParser $parser, ChannelMessageIngestor $ingestor, WebhookHealth $health): void
    {
        foreach ($parser->parse($this->payload) as $message) {
            $health->received($message);
            $ingestor->ingest($message);
        }

        $this->followPosts($parser->postChanges($this->payload));
        $this->noteDisconnected($parser->disconnectedBusinessAccounts($this->payload));
    }

    /**
     * @param  list<string>  $businessAccountIds
     */
    private function noteDisconnected(array $businessAccountIds): void
    {
        ChannelConnection::withoutGlobalScope(ShopScope::class)
            ->where('provider', ChannelProvider::Whatsapp)
            ->where('is_demo', false)
            ->whereIn('business_account_id', $businessAccountIds)
            ->where('status', ChannelConnection::STATUS_ACTIVE)
            ->get()
            ->each(fn (ChannelConnection $connection) => $connection->markLoginExpired(ChannelConnection::DISCONNECTED_ON_PHONE));
    }

    /**
     * A Page's posts are brought in as they change, so a buyer asking about a new post gets its product at once; the
     * hourly sync stays for Instagram and for notices that never came.
     *
     * @param  list<array{accountId: string, postId: string, removed: bool}>  $changes
     */
    private function followPosts(array $changes): void
    {
        foreach ($changes as $change) {
            $connection = ChannelConnection::withoutGlobalScope(ShopScope::class)
                ->where('provider', ChannelProvider::Facebook)
                ->where('external_id', $change['accountId'])
                ->where('status', ChannelConnection::STATUS_ACTIVE)
                ->first();

            if ($connection === null) {
                continue;
            }

            if ($change['removed']) {
                AccountPost::withoutGlobalScope(ShopScope::class)->where('channel_connection_id', $connection->id)->where('external_id', $change['postId'])->delete();

                continue;
            }

            // One post brings several notices (the post, each photo): they become one sync.
            SyncAccountPosts::dispatch($connection->id)->delay(now()->addSeconds(self::POSTS_SETTLE_SECONDS));
        }
    }
}
