<?php

use App\Enums\ChannelProvider;
use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Enums\CustomerStage;
use App\Enums\OrderChannel;
use App\Events\ChatUpdated;
use App\Jobs\ProcessMetaWebhook;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Notifications\NewChatNotification;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Messages imported from a connected Instagram / Facebook account: one chat per buyer, kept going over time.
*/

/**
 * A webhook delivery as Meta sends it.
 */
function metaDelivery(ChannelConnection $connection, string $buyerId, string $text, ?string $mid = null, bool $fromShop = false, ?int $at = null): array
{
    return [
        'object' => $connection->provider->webhookObject(),
        'entry' => [[
            'id' => $connection->external_id,
            'time' => $at ?? now()->getTimestampMs(),
            'messaging' => [[
                'sender' => ['id' => $fromShop ? $connection->external_id : $buyerId],
                'recipient' => ['id' => $fromShop ? $buyerId : $connection->external_id],
                'timestamp' => $at ?? now()->getTimestampMs(),
                'message' => array_filter(['mid' => $mid ?? 'm_'.fake()->uuid(), 'text' => $text, 'is_echo' => $fromShop ?: null]),
            ]],
        ]],
    ];
}

function deliver(ChannelConnection $connection, string $buyerId, string $text, ?string $mid = null, bool $fromShop = false, ?int $at = null): void
{
    ProcessMetaWebhook::dispatchSync(metaDelivery($connection, $buyerId, $text, $mid, $fromShop, $at));
}

function connectedShop(ChannelProvider $provider = ChannelProvider::Instagram): array
{
    [$owner, $shop] = ownerWithShop();
    $factory = ChannelConnection::factory()->state(['shop_id' => $shop->id]);
    $connection = ($provider === ChannelProvider::Facebook ? $factory->facebook() : $factory)->create();

    return [$owner, $shop, $connection];
}

beforeEach(function () {
    Notification::fake();
    // Both providers' profiles come from graph.facebook.com; the requested fields tell them apart.
    Http::fake(fn ($request) => str_contains($request->url(), 'first_name')
        ? Http::response(['first_name' => 'მარიამ', 'last_name' => 'ლომიძე'])
        : Http::response(['name' => 'Nino Beridze', 'username' => 'nino.b_92']));
});

it('turns a buyer’s first message into an open chat, sorted, with the buyer kept as a potential customer', function () {
    Event::fake([ChatUpdated::class]);
    [$owner, $shop, $connection] = connectedShop();

    deliver($connection, 'igsid-1', 'გამარჯობა, ოვერსაიზ ჰუდი რა ზომებია? 165 სმ ვარ');

    $chat = inShop($shop, fn () => ChatConversation::sole());

    expect($chat)
        ->status->toBe(ChatStatus::Open)
        ->intent->toBe(ChatIntent::Size)
        ->channel_connection_id->toBe($connection->id)
        ->external_thread_id->toBe('igsid-1')
        ->buyer_name->toBe('nino.b_92')
        ->request_from->toBe(0)
        ->last_buyer_message_at->not->toBeNull();

    expect(inShop($shop, fn () => Customer::sole()))->instagram_handle->toBe('nino.b_92');

    Notification::assertSentTo($owner, NewChatNotification::class);
    Event::assertDispatched(ChatUpdated::class, fn (ChatUpdated $event) => $event->conversationId === $chat->id && $event->shopId === $shop->id);
});

it('keeps one chat per buyer and skips a message Meta delivers twice', function () {
    [, $shop, $connection] = connectedShop();

    deliver($connection, 'igsid-1', 'გამარჯობა', mid: 'm_1');
    deliver($connection, 'igsid-1', 'ეს კაბა რა ღირს?', mid: 'm_2');
    deliver($connection, 'igsid-1', 'ეს კაბა რა ღირს?', mid: 'm_2');
    deliver($connection, 'igsid-2', 'სხვა მყიდველი ვარ', mid: 'm_3');

    $chats = inShop($shop, fn () => ChatConversation::query()->orderBy('id')->get());

    expect($chats)->toHaveCount(2)
        ->and($chats[0]->messages)->toHaveCount(2)
        ->and(array_column($chats[0]->messages, 'mid'))->toBe(['m_1', 'm_2']);
});

it('keeps the shop’s own replies from the Meta apps in the thread, without counting them as the buyer writing', function () {
    [, $shop, $connection] = connectedShop();
    $buyerAt = now()->subHours(2)->getTimestampMs();

    deliver($connection, 'igsid-1', 'რა ღირს?', at: $buyerAt);
    deliver($connection, 'igsid-1', '120 ლარი', fromShop: true);

    $chat = inShop($shop, fn () => ChatConversation::sole());

    expect($chat->messages[1])->toMatchArray(['fromShop' => true, 'text' => '120 ლარი', 'author' => $connection->name])
        ->and($chat->last_buyer_message_at->getTimestamp())->toBe(intdiv($buyerAt, 1000));
});

it('reopens a handled chat as a new request and sorts it by what the buyer wants now, not by last week', function () {
    [, $shop, $connection] = connectedShop(ChannelProvider::Facebook);

    // Ten days ago: an order, with phone and address. It was handled.
    $tenDaysAgo = now()->subDays(10)->getTimestampMs();
    deliver($connection, 'psid-7', 'შავი საღამოს კაბა M ზომაში ავიღებ', at: $tenDaysAgo);
    deliver($connection, 'psid-7', 'ჩემი ნომერია 599 12 34 56, მისამართი: თბილისი, პეკინის ქ. 24', at: $tenDaysAgo + 60_000);
    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($chat->intent)->toBe(ChatIntent::Order);
    $chat->update(['status' => ChatStatus::Done]);

    // Today: a question.
    deliver($connection, 'psid-7', 'გამარჯობა, მიწოდება ბათუმში რა ღირს?');

    $chat = inShop($shop, fn () => ChatConversation::sole());

    expect($chat)
        ->status->toBe(ChatStatus::Open)
        ->request_from->toBe(2)
        ->and($chat->intent->section())->toBe('questions')
        ->and($chat->messages)->toHaveCount(3);
});

it('does not reshuffle a chat a person sorted by hand while the same request goes on', function () {
    [$owner, $shop, $connection] = connectedShop();

    deliver($connection, 'igsid-1', 'ეს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $this->actingAs($owner)->patch("/inbox/{$chat->id}", ['intent' => 'stock'])->assertSessionHasNoErrors();

    deliver($connection, 'igsid-1', 'და მიწოდება რამდენია?');

    expect(inShop($shop, fn () => ChatConversation::sole()->intent))->toBe(ChatIntent::Stock);
});

it('ignores messages for accounts no shop has connected', function () {
    ProcessMetaWebhook::dispatchSync([
        'object' => 'instagram',
        'entry' => [['id' => 'unknown-account', 'messaging' => [['sender' => ['id' => 'x'], 'recipient' => ['id' => 'unknown-account'], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => 'm', 'text' => 'hi']]]]],
    ]);

    expect(ChatConversation::withoutGlobalScopes()->count())->toBe(0);
});

it('delivers each message only into the shop that owns the account', function () {
    [, $shopA, $connectionA] = connectedShop();
    [, $shopB] = connectedShop();

    deliver($connectionA, 'igsid-1', 'რა ღირს?');

    expect(inShop($shopA, fn () => ChatConversation::count()))->toBe(1)
        ->and(inShop($shopB, fn () => ChatConversation::count()))->toBe(0);
});

it('notes photos and other attachments instead of dropping them', function () {
    [, $shop, $connection] = connectedShop();
    $payload = metaDelivery($connection, 'igsid-1', '');
    $payload['entry'][0]['messaging'][0]['message'] = ['mid' => 'm_photo', 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://example.test/x.jpg']]]];

    ProcessMetaWebhook::dispatchSync($payload);

    expect(inShop($shop, fn () => ChatConversation::sole()->messages[0]))->toMatchArray(['attachment' => 'image', 'text' => '']);
});

it('shows earlier requests as history on the chat page and says whether a reply can be sent from here', function () {
    [$owner, $shop, $connection] = connectedShop();

    deliver($connection, 'igsid-1', 'რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $chat->update(['status' => ChatStatus::Done]);
    deliver($connection, 'igsid-1', 'მიწოდება რამდენია?');

    $this->actingAs($owner)->get("/inbox/{$chat->id}")->assertInertia(fn (Assert $page) => $page
        ->where('conversation.requestFrom', 1)
        ->where('conversation.reach.canSend', true)
        ->where('conversation.reach.windowClosed', false)
        ->has('conversation.messages', 2));
});

it('lists the most recently active chat first', function () {
    [$owner, $shop, $connection] = connectedShop();

    deliver($connection, 'igsid-old', 'რა ღირს?', at: now()->subHour()->getTimestampMs());
    $pasted = inShop($shop, fn () => ChatConversation::factory()->create(['shop_id' => $shop->id, 'created_at' => now()->subMinutes(30)]));
    deliver($connection, 'igsid-old', 'და ფერები?');

    $this->actingAs($owner)->get('/inbox?section=questions')->assertInertia(fn (Assert $page) => $page
        ->where('conversations.data.0.isImported', true)
        ->where('conversations.data.1.id', $pasted->id));
});

it('adds every new Instagram and Facebook buyer to the customers with the platform they wrote from', function () {
    [, $shop, $instagram] = connectedShop();
    $facebook = ChannelConnection::factory()->facebook()->create(['shop_id' => $shop->id]);

    deliver($instagram, 'igsid-1', 'გამარჯობა');
    deliver($facebook, 'psid-1', 'გამარჯობა');

    $customers = inShop($shop, fn () => Customer::query()->orderBy('id')->get());
    expect($customers)->toHaveCount(2)
        ->and($customers[0])->source_channel->toBe(OrderChannel::Instagram)->stage->toBe(CustomerStage::Lead)->instagram_handle->toBe('nino.b_92')
        ->and($customers[1])->source_channel->toBe(OrderChannel::Facebook)->stage->toBe(CustomerStage::Lead)->name->toBe('მარიამ ლომიძე');
});

it('keeps a buyer Meta gives no name for, once, however many times they write', function () {
    Http::swap(new HttpFactory);
    Http::fake(['*' => Http::response([], 404)]);
    [, $shop, $connection] = connectedShop();

    deliver($connection, 'igsid-1', 'გამარჯობა');
    deliver($connection, 'igsid-1', 'კაბა რა ღირს?');

    $customer = inShop($shop, fn () => Customer::sole());
    expect($customer)->name->toBe('Buyer from Instagram')->source_channel->toBe(OrderChannel::Instagram)
        ->and(inShop($shop, fn () => ChatConversation::sole())->customer_id)->toBe($customer->id);
});

it('does not add the same buyer again with each message when their name is shared by other customers', function () {
    [, $shop, $connection] = connectedShop(ChannelProvider::Facebook);
    inShop($shop, fn () => Customer::factory()->count(2)->create(['shop_id' => $shop->id, 'name' => 'მარიამ ლომიძე', 'phone' => null]));

    deliver($connection, 'psid-1', 'გამარჯობა');
    deliver($connection, 'psid-1', 'კაბა რა ღირს?');
    deliver($connection, 'psid-1', 'ჩემი ნომერია 592159966');

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect(inShop($shop, fn () => Customer::query()->count()))->toBe(3)
        ->and(inShop($shop, fn () => Customer::query()->find($chat->customer_id)))->source_channel->toBe(OrderChannel::Facebook)->phone->toBe('+995592159966');
});

it('notes the platform of someone added by hand when they write in', function () {
    [, $shop, $connection] = connectedShop();
    $customer = inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'Nino', 'instagram_handle' => 'nino.b_92', 'source_channel' => null]));

    deliver($connection, 'igsid-1', 'გამარჯობა');

    expect($customer->fresh())->source_channel->toBe(OrderChannel::Instagram)
        ->and(inShop($shop, fn () => Customer::query()->count()))->toBe(1);
});
