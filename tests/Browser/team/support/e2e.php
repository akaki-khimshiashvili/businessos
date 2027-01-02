<?php

/**
 * Small reads and state changes for the browser tests: php e2e.php <command> '<json>'. Prints JSON after "@@".
 */

use App\Enums\ChannelProvider;
use App\Enums\ChatStatus;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopifyStore;
use App\Models\User;
use App\Services\Channels\ChannelMessageIngestor;
use App\Services\Channels\ChannelReplySender;
use App\Services\Channels\IncomingMessage;
use App\Services\Posts\PostPhotos;
use App\Services\Shopify\ShopifyOrderImporter;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$app = require __DIR__.'/bootstrap.php';
[, $command, $json] = $argv;
$data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

$shopId = $data['shopId'] ?? DB::table('chat_conversations')->where('id', $data['id'])->value('shop_id');
$shop = Shop::query()->findOrFail($shopId);

$result = $app->make(CurrentShop::class)->runAs($shop, function () use ($app, $command, $data, $shop): array {
    switch ($command) {
        case 'chat:create':
            $connection = ChannelConnection::query()->firstOrCreate(
                ['provider' => ChannelProvider::Instagram, 'external_id' => "demo-instagram-{$shop->id}"],
                ['shop_id' => $shop->id, 'name' => $shop->name, 'username' => 'e2e.demo', 'status' => ChannelConnection::STATUS_ACTIVE, 'is_demo' => true],
            );

            if (! $connection->is_demo) {
                throw new RuntimeException('The connection is not a demo one.');
            }

            $buyer = $data['buyer'] ?? 'მარიამ ბერიძე';
            $text = $data['text'] ?? 'გამარჯობა, ხვალ მობრძანება მინდა';
            $attributes = [];

            if ($data['withItem'] ?? false) {
                $product = Product::query()->with('variants')->get()->first(fn (Product $product): bool => $product->variants->contains(fn ($variant): bool => $variant->stock_qty > 0));
                $variant = $product->variants->first(fn ($variant): bool => $variant->stock_qty > 0);
                $attributes = ['intent' => 'order', 'extracted' => [
                    'phone' => '+995599123456', 'city' => 'თბილისი', 'address' => 'რუსთაველის 1',
                    'items' => [['productId' => $product->id, 'name' => $product->name, 'size' => $variant->size, 'color' => $variant->color, 'quantity' => 1]],
                ]];
            }

            $chat = ChatConversation::factory()->create([
                'shop_id' => $shop->id,
                'channel_connection_id' => $connection->id,
                'external_thread_id' => 'e2e-'.Str::uuid(),
                'buyer_name' => $buyer,
                'status' => ChatStatus::Open,
                'handler' => ChatConversation::HANDLER_PERSON,
                'intent' => 'info',
                'transcript' => "{$buyer}: {$text}",
                'messages' => [['author' => $buyer, 'fromShop' => false, 'text' => $text, 'time' => null, 'at' => now()->toIso8601String(), 'mid' => 'e2e-'.Str::uuid()]],
                'last_buyer_message_at' => now(),
                'last_message_at' => now(),
                ...$attributes,
            ]);

            return ['id' => $chat->id];

        case 'chat:read':
            $chat = ChatConversation::query()->findOrFail($data['id']);

            return [
                'id' => $chat->id,
                'status' => $chat->status->value,
                'handler' => $chat->handler,
                'claimedBy' => $chat->claimed_by,
                'claimedAt' => $chat->claimed_at?->toIso8601String(),
                'messages' => array_map(fn (array $message): array => ['text' => $message['text'], 'fromShop' => $message['fromShop'], 'sentBy' => $message['sentBy'] ?? null], $chat->messages),
            ];

        case 'chat:age':
            ChatConversation::query()->whereKey($data['id'])->update(['claimed_at' => now()->subHours($data['hours'])]);

            return [];

        case 'chat:buyer':
            $chat = ChatConversation::query()->with('channelConnection')->findOrFail($data['id']);
            $conversation = $app->make(ChannelMessageIngestor::class)->ingest(new IncomingMessage(
                provider: ChannelProvider::Instagram,
                accountId: $chat->channelConnection->external_id,
                buyerId: $chat->external_thread_id,
                mid: 'e2e-'.Str::uuid(),
                text: $data['text'],
                fromShop: false,
                sentAt: now(),
            ), ['name' => $chat->buyer_name, 'username' => null]);

            if ($conversation?->id !== $chat->id) {
                throw new RuntimeException('The message did not land in the chat.');
            }

            return [];

        case 'chat:assistant':
            $app->make(ChannelReplySender::class)->send(ChatConversation::query()->with('channelConnection')->findOrFail($data['id']), $data['text'], sender: null, byAssistant: true);

            return [];

        case 'post:create':
            // A post made from here on the demo account, with a real photo: the demo feed shows it.
            $connection = ChannelConnection::query()->firstOrCreate(
                ['provider' => ChannelProvider::Instagram, 'external_id' => "demo-instagram-{$shop->id}"],
                ['shop_id' => $shop->id, 'name' => $shop->name, 'username' => 'e2e.demo', 'status' => ChannelConnection::STATUS_ACTIVE, 'is_demo' => true],
            );
            $photo = app(PostPhotos::class)->fromUpload(UploadedFile::fake()->image('post.jpg', 600, 600), $shop->id);
            $post = Post::factory()->create(['shop_id' => $shop->id, 'caption' => $data['caption'], 'media' => [$photo], 'status' => Post::PUBLISHED, 'published_at' => now()]);
            PostTarget::factory()->create(['post_id' => $post->id, 'channel_connection_id' => $connection->id, 'status' => PostTarget::PUBLISHED, 'published_at' => now()]);

            return ['id' => $post->id];

        case 'post:comment':
            // A new person's comment under a post made with post:create, delivered the way a real webhook would.
            $target = PostTarget::query()->with('channelConnection')->where('post_id', $data['postId'])->firstOrFail();
            $conversation = $app->make(ChannelMessageIngestor::class)->ingest(new IncomingMessage(
                provider: ChannelProvider::Instagram,
                accountId: $target->channelConnection->external_id,
                buyerId: 'e2e-'.Str::uuid(),
                mid: 'e2e-'.Str::uuid(),
                text: $data['text'],
                fromShop: false,
                sentAt: now(),
                context: ['kind' => 'comment', 'mediaId' => (string) ($target->external_id ?? $target->id)],
                commentId: 'e2e-'.Str::uuid(),
            ), ['name' => $data['buyer'], 'username' => $data['buyer']]);

            return ['id' => $conversation?->id];

        case 'order:shopify':
            // An order placed in the shop's Shopify store a moment ago, as Shopify describes it. Nothing is asked from Shopify.
            $store = ShopifyStore::query()->first() ?? ShopifyStore::factory()->create(['shop_id' => $shop->id, 'orders_imported_at' => now()->subDay()]);
            $order = $app->make(ShopifyOrderImporter::class)->importNode($store, [
                'id' => 'gid://shopify/Order/'.random_int(1_000_000, 9_999_999),
                'name' => $data['name'],
                'createdAt' => now()->toIso8601String(),
                'displayFinancialStatus' => 'PAID',
                'displayFulfillmentStatus' => 'UNFULFILLED',
                'shippingAddress' => ['name' => $data['buyer'], 'city' => 'Tbilisi', 'address1' => 'Rustaveli 1'],
                'lineItems' => ['nodes' => [['title' => 'Snowboard', 'quantity' => 1, 'discountedUnitPriceAfterAllDiscountsSet' => ['shopMoney' => ['amount' => '45.00']]]]],
            ]);

            return ['id' => $order?->id];

        case 'chat:clear':
            ChatConversation::query()->get()->each->delete();

            return [];

        case 'member:reset':
            $shop->members()->where('user_id', User::query()->findOrFail($data['userId'])->id)->firstOrFail()->update(['permissions' => null]);

            return [];

        default:
            throw new InvalidArgumentException("Unknown command {$command}.");
    }
});

echo '@@'.json_encode($result, JSON_UNESCAPED_UNICODE);
