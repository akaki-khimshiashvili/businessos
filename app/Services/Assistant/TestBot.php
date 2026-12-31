<?php

namespace App\Services\Assistant;

use App\Enums\ChannelProvider;
use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Enums\HandoffReason;
use App\Enums\OrderChannel;
use App\Http\Controllers\ChatPhotoController;
use App\Models\AiUsage;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\PostTarget;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use App\Services\Booking\ClinicNotifier;
use App\Services\Booking\SilentClinicNotifier;
use App\Services\Catalog\ProductPhotoReader;
use App\Services\Channels\IncomingMessage;
use App\Services\Channels\MessageEnricher;
use App\Services\Channels\MetaClient;
use App\Services\Posts\AccountFeed;
use App\Services\Posts\PostCatalog;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The owner talks to their own AI assistant as if they were a buyer, to see what it says after they filled in their
 * details.
 *
 * It is the production assistant: the same ChatAssistant, instructions, catalog or knowledge, and the same
 * AssistantMessage around its reply. The difference is that nothing happens: each turn runs in a database transaction
 * that is rolled back (no chat in the inbox, no order, no booked visit), nothing is sent and nobody is notified. The
 * conversation itself lives in the cache for a day. Messages are capped per shop per day and do not use the plan's AI
 * replies.
 *
 * The buyer can also send photos or share one of the shop's posts. Those go through the same MessageEnricher as a real
 * message (photo matching, the post's products, Claude looking at the picture); the pictures are kept in a folder of
 * their own until the test is started over.
 *
 * @phpstan-type TestMessage array{fromShop: bool, text: string, at: string, byAssistant?: bool, photos?: list<string>, debug?: array<string, mixed>, files?: list<string>, attachment?: string, media?: list<array<string, mixed>>, context?: array<string, mixed>, productIds?: list<int>, matchedBy?: string, seen?: string, seenItems?: list<array<string, mixed>>}
 * @phpstan-type TestState array{messages: list<TestMessage>, extracted: array<string, mixed>, handoff: string|null}
 */
class TestBot
{
    /** How long a test conversation is kept after its last message. */
    private const KEEP_HOURS = 24;

    /** Longest side of a test photo as it is kept. */
    private const PHOTO_SIDE = 1440;

    public function __construct(private ProductPhotoReader $images, private AccountFeed $feed, private PostCatalog $posts, private MetaClient $meta, private CurrentShop $currentShop) {}

    public function dailyLimit(): int
    {
        return (int) config('businessos.assistant.test_messages_per_day');
    }

    /**
     * How many messages the shop can still send today (the day is the shop's own).
     */
    public function left(Shop $shop): int
    {
        return max(0, $this->dailyLimit() - (int) Cache::get($this->counterKey($shop), 0));
    }

    /**
     * @return list<TestMessage>
     */
    public function messages(Shop $shop, User $user): array
    {
        return $this->state($shop, $user)['messages'];
    }

    public function reset(Shop $shop, User $user): void
    {
        Cache::forget($this->stateKey($shop, $user));
        $this->disk()->deleteDirectory($this->folder($shop, $user));
    }

    /**
     * Where a picture of this user's test chat is on the private disk; null when there is no such picture.
     */
    public function file(Shop $shop, User $user, string $name): ?string
    {
        $path = $this->folder($shop, $user).'/'.basename($name);

        return $this->disk()->exists($path) ? $path : null;
    }

    /**
     * Sends one message as the buyer (words, photos, or one of the shop's posts shared) and keeps the assistant's
     * answer. False when today's messages are used up.
     *
     * @param  list<UploadedFile>  $photos
     * @param  array{connection: ChannelConnection, id: string}|null  $post
     */
    public function send(Shop $shop, User $user, string $text, array $photos = [], ?array $post = null): bool
    {
        if (! $this->takeOne($shop)) {
            return false;
        }

        try {
            Cache::lock($this->stateKey($shop, $user).':turn', 120)->block(5, function () use ($shop, $user, $text, $photos, $post): void {
                $state = $this->state($shop, $user);
                $state['messages'][] = ['fromShop' => false, 'text' => $text, 'at' => now()->toIso8601String()];

                Cache::put($this->stateKey($shop, $user), $this->answered($shop, $user, $state, $photos, $post), now()->addHours(self::KEEP_HOURS));
            });
        } catch (\Throwable $exception) {
            // Nothing was answered, so it does not count against the day.
            Cache::decrement($this->counterKey($shop));

            throw $exception;
        }

        return true;
    }

    /**
     * @param  TestState  $state
     * @param  list<UploadedFile>  $photos
     * @param  array{connection: ChannelConnection, id: string}|null  $post
     * @return TestState
     */
    private function answered(Shop $shop, User $user, array $state, array $photos, ?array $post): array
    {
        $started = hrtime(true);
        $calls = collect();

        app()->instance(ClinicNotifier::class, app(SilentClinicNotifier::class));
        DB::beginTransaction();

        try {
            $lastUsageId = (int) AiUsage::query()->max('id');

            if ($photos !== [] || $post !== null) {
                $last = array_key_last($state['messages']);
                $state['messages'][$last] = [...$state['messages'][$last], ...$this->attached($shop, $user, $state['messages'][$last]['text'], $photos, $post)];
            }

            $conversation = $this->conversation($shop, $state);

            $decision = app(ChatAssistant::class)->decide($conversation);
            $text = app(AssistantMessage::class)->compose($conversation, $shop, $decision);
            $chosen = PhotosToSend::for($decision, $conversation);
            $photos = array_map(fn (array $one): string => ChatPhotoController::url($one['product'], $one['photo']), $chosen);

            // Looking at a photo or a post happens before there is a chat, so those calls carry only the shop.
            $calls = AiUsage::query()->where('id', '>', $lastUsageId)
                ->where(fn ($query) => $query->where('chat_conversation_id', $conversation->id)->orWhere(fn ($query) => $query->whereNull('chat_conversation_id')->where('shop_id', $shop->id)))
                ->get();
        } finally {
            DB::rollBack();
            app()->forgetInstance(ClinicNotifier::class);
        }

        // The Claude calls did happen and cost money: their record is kept, without the chat that no longer exists.
        foreach ($calls as $call) {
            AiUsage::query()->create([...$call->except(['id']), 'chat_conversation_id' => null]);
        }

        if ($decision->order !== null) {
            $state['extracted'] = [...$decision->order, 'source' => 'assistant'];
        }

        $state['messages'][] = array_filter([
            'fromShop' => true,
            'byAssistant' => true,
            'text' => $text,
            'at' => now()->toIso8601String(),
            'photos' => $photos,
            'productIds' => array_values(array_unique(array_map(fn (array $one): int => $one['product']->id, $chosen))),
            'sentPhotos' => PhotosToSend::remembered($chosen),
            'debug' => [
                'seconds' => round((hrtime(true) - $started) / 1e9, 1),
                'handoff' => $decision->handoff?->value,
                'order' => $decision->order,
                'usedAi' => $calls->isNotEmpty(),
                ...$this->recognised($state['messages'][array_key_last($state['messages'])]),
            ],
        ], fn (mixed $value): bool => $value !== []);

        // As in a real chat, a finished order stays known to the assistant. After any other handover the test simply
        // goes on, so the owner can keep asking.
        $state['handoff'] = $decision->handoff === HandoffReason::OrderReady ? HandoffReason::OrderReady->value : $state['handoff'];

        return $state;
    }

    /**
     * What the app works out from the photos or the shared post, exactly as for a message from Instagram or Messenger,
     * plus the pictures to show in the test chat.
     *
     * @param  list<UploadedFile>  $photos
     * @param  array{connection: ChannelConnection, id: string}|null  $post
     * @return array<string, mixed>
     */
    private function attached(Shop $shop, User $user, string $text, array $photos, ?array $post): array
    {
        $files = [];
        $media = [];
        $context = null;

        foreach ($photos as $photo) {
            $path = $this->keep($shop, $user, (string) $photo->get()) ?? throw new RuntimeException('A test photo could not be read.');
            $files[] = basename($path);
            $media[] = ['type' => 'image', 'url' => 'local:'.$path];
        }

        if ($post === null) {
            $connection = (new ChannelConnection)->forceFill(['shop_id' => $shop->id, 'provider' => ChannelProvider::Instagram, 'is_demo' => true]);
        } else {
            $connection = $post['connection'];
            $item = $this->feed->chosen($connection, [$post['id']])[0] ?? throw new RuntimeException('The shared post is not on the account.');
            $this->posts->listed($connection, [$item]);

            $bytes = $this->postPicture($connection, $item);
            $path = $bytes !== null ? $this->keep($shop, $user, $bytes) : null;

            if ($path !== null) {
                $files[] = basename($path);
            }

            $isFacebook = $connection->provider === ChannelProvider::Facebook;
            $context = [
                'kind' => 'post_share',
                'url' => $connection->is_demo ? ($path !== null ? 'local:'.$path : null) : $item['imageUrl'],
                'permalink' => $item['permalink'],
                'mediaId' => $isFacebook ? null : $item['id'],
                'postId' => $isFacebook ? $item['id'] : null,
            ];
        }

        $incoming = new IncomingMessage(
            provider: $connection->provider,
            accountId: (string) $connection->external_id,
            buyerId: 'test-bot',
            mid: 'test-bot:'.Str::uuid()->toString(),
            text: $text,
            fromShop: false,
            sentAt: now(),
            attachment: $media !== [] ? 'image' : null,
            media: $media,
            context: $context,
        );

        // A post's picture is only read for a shop with the assistant on, and testing comes before switching it on.
        $switchedOn = clone $shop;
        $switchedOn->settings = [...($shop->settings ?? []), 'ai_replies' => true];
        $extras = $this->currentShop->runAs($switchedOn, fn (): array => app(MessageEnricher::class)->enrich($connection, $incoming));

        // The enricher saved its own copies as for a real chat; the test chat shows the ones kept above.
        $this->disk()->delete(array_values(array_filter([...array_column($extras['media'], 'path'), $extras['context']['imagePath'] ?? null])));

        return array_filter([
            'files' => $files,
            'attachment' => $incoming->attachment,
            'media' => array_map(fn (array $item): array => [...$item, 'path' => null], $extras['media']),
            'context' => $extras['context'],
            'productIds' => $extras['productIds'],
            'matchedBy' => $extras['matchedBy'],
            'seen' => $extras['seen'],
            'seenItems' => $extras['seenItems'],
        ], fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /**
     * @param  array{id: string, imageUrl: string|null}  $item
     */
    private function postPicture(ChannelConnection $connection, array $item): ?string
    {
        if (! $connection->is_demo) {
            return $item['imageUrl'] !== null ? ($this->meta->download($item['imageUrl'])['bytes'] ?? null) : null;
        }

        $target = PostTarget::query()->with('post')->whereHas('post')->where('channel_connection_id', $connection->id)
            ->where(fn ($query) => $query->where('external_id', $item['id'])->when(ctype_digit($item['id']), fn ($query) => $query->orWhere(fn ($query) => $query->whereNull('external_id')->whereKey((int) $item['id']))))
            ->first();
        $path = $target?->post->media[0]['path'] ?? null;

        return $path !== null && $this->disk()->exists($path) ? $this->disk()->get($path) : null;
    }

    /**
     * Keeps a picture for the test chat, as a JPEG. Null when it is not a readable image.
     */
    private function keep(Shop $shop, User $user, string $bytes): ?string
    {
        $jpeg = $this->images->jpeg($bytes, self::PHOTO_SIDE);

        if ($jpeg === null) {
            return null;
        }

        $path = $this->folder($shop, $user).'/'.Str::uuid()->toString().'.jpg';
        $this->disk()->put($path, $jpeg, ['visibility' => 'private']);

        return $path;
    }

    /**
     * What was recognised in the buyer's message, for the note under the answer. Read while the products still exist.
     *
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    private function recognised(array $message): array
    {
        if (! isset($message['files']) && ! isset($message['context'])) {
            return [];
        }

        $ids = $message['productIds'] ?? [];

        return [
            'attached' => true,
            'products' => $ids === [] ? [] : Product::query()->whereKey($ids)->pluck('name')->all(),
            'seen' => $message['seen'] ?? $message['context']['shows'] ?? null,
        ];
    }

    /**
     * The test conversation as the assistant expects one. It exists only inside the transaction.
     *
     * @param  TestState  $state
     */
    private function conversation(Shop $shop, array $state): ChatConversation
    {
        $messages = array_map(fn (array $message): array => [
            'author' => $message['fromShop'] ? $shop->name : null,
            'fromShop' => $message['fromShop'],
            'text' => $message['text'],
            'time' => null,
            'at' => $message['at'],
            ...(($message['byAssistant'] ?? false) ? ['byAssistant' => true] : []),
            ...array_intersect_key($message, array_flip(['attachment', 'media', 'context', 'productIds', 'matchedBy', 'seen', 'seenItems', 'sentPhotos'])),
        ], $state['messages']);

        return ChatConversation::withoutEvents(fn (): ChatConversation => ChatConversation::query()->create([
            'shop_id' => $shop->id,
            'channel' => OrderChannel::Instagram,
            'status' => ChatStatus::Open,
            'intent' => ChatIntent::Info,
            'tags' => [],
            'confidence' => 0,
            'analyzer' => 'test',
            'language' => $shop->buyerLanguage(),
            'transcript' => collect($messages)->pluck('text')->implode("\n"),
            'messages' => $messages,
            'request_from' => 0,
            'extracted' => $state['extracted'],
            'handoff_reason' => $state['handoff'],
            'last_message_at' => now(),
        ])->refresh());
    }

    /**
     * @return TestState
     */
    private function state(Shop $shop, User $user): array
    {
        return Cache::get($this->stateKey($shop, $user), [
            'messages' => [],
            'extracted' => ['phone' => null, 'city' => null, 'address' => null, 'items' => []],
            'handoff' => null,
        ]);
    }

    /**
     * Counts one message against today, atomically, so parallel requests cannot go over the limit.
     */
    private function takeOne(Shop $shop): bool
    {
        $key = $this->counterKey($shop);
        Cache::add($key, 0, now()->addDays(2));

        if ((int) Cache::increment($key) > $this->dailyLimit()) {
            Cache::decrement($key);

            return false;
        }

        return true;
    }

    private function folder(Shop $shop, User $user): string
    {
        return "test-bot/{$shop->id}/{$user->id}";
    }

    private function disk(): Filesystem
    {
        return Storage::disk(config('filesystems.default'));
    }

    private function counterKey(Shop $shop): string
    {
        return "test-bot:sent:{$shop->id}:".now($shop->timezone())->toDateString();
    }

    private function stateKey(Shop $shop, User $user): string
    {
        return "test-bot:chat:{$shop->id}:{$user->id}";
    }
}
