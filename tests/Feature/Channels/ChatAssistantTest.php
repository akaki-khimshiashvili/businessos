<?php

use App\Enums\ChatStatus;
use App\Enums\HandoffReason;
use App\Enums\OrderStatus;
use App\Jobs\ProcessMetaWebhook;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\User;
use App\Notifications\AssistantAllowanceNotification;
use App\Notifications\BuyerKeepsWritingNotification;
use App\Notifications\ChatHandoffNotification;
use App\Notifications\NewChatNotification;
use App\Services\Assistant\AssistantDecision;
use App\Services\Assistant\ChatAssistant;
use App\Services\Notifications\NotificationPresenter;
use App\Services\Orders\OrderStatusService;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The AI assistant answers buyers in imported chats, and hands the chat to a person when it should.
| (Tests run the queue synchronously, so the assistant answers at once.)
*/

/**
 * A shop with a connected Instagram account and the assistant switched on (or off).
 *
 * @return array{0: User, 1: Shop, 2: ChannelConnection}
 */
function shopWithAssistant(bool $enabled = true): array
{
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['ai_replies' => $enabled]]);
    $connection = ChannelConnection::factory()->create(['shop_id' => $shop->id]);

    inShop($shop, function () use ($shop): void {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი საღამოს კაბა', 'sell_price' => 12000]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'size' => 'M', 'color' => null, 'stock_qty' => 4]);
    });

    return [$owner, $shop, $connection];
}

function buyerWrites(ChannelConnection $connection, string $text, string $buyer = 'igsid-1'): void
{
    ProcessMetaWebhook::dispatchSync([
        'object' => 'instagram',
        'entry' => [['id' => $connection->external_id, 'messaging' => [[
            'sender' => ['id' => $buyer], 'recipient' => ['id' => $connection->external_id], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => 'm_'.fake()->uuid(), 'text' => $text],
        ]]]],
    ]);
}

/**
 * @return list<array<string, mixed>> What was sent to the buyer
 */
function sentToBuyer(): array
{
    return Http::recorded(fn ($request) => str_ends_with($request->url(), '/messages'))
        ->map(fn ($pair) => $pair[0]['message']['text'])
        ->values()
        ->all();
}

beforeEach(function () {
    Notification::fake();
    config(['businessos.assistant.reply_delay' => 0]);
    Http::fake([
        'graph.facebook.com/*/messages' => Http::sequence()->whenEmpty(Http::response(['recipient_id' => 'igsid-1', 'message_id' => 'm_'.uniqid()])),
        'graph.facebook.com/*' => Http::response(['name' => 'Nino', 'username' => 'nino.b_92']),
    ]);
});

it('answers a question itself, introducing itself the first time, and keeps the chat in “AI is answering”', function () {
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'გამარჯობა, შავი საღამოს კაბა რა ღირს?');

    $sent = sentToBuyer();
    expect($sent)->toHaveCount(1)
        ->and($sent[0])->toContain('ოპერატორი')
        ->and($sent[0])->toContain('120');

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($chat->handoff_reason)->toBeNull()
        ->and($chat->section(true))->toBe('ai')
        ->and(collect($chat->messages)->last())->toMatchArray(['fromShop' => true, 'byAssistant' => true]);

    // The team is not pinged for chats the assistant handles.
    Notification::assertNotSentTo($owner, NewChatNotification::class);

    // Second question: no second introduction.
    buyerWrites($connection, 'M ზომა გაქვთ?');
    expect(sentToBuyer()[1])->not->toContain('ოპერატორი');
});

it('passes the chat to a person when the buyer asks for one, and tells the team', function (string $text) {
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, $text);

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($chat)
        ->handler->toBe(ChatConversation::HANDLER_PERSON)
        ->handoff_reason->toBe(HandoffReason::Requested)
        ->and($chat->section(true))->toBe('person')
        ->and(sentToBuyer())->toHaveCount(1);

    Notification::assertSentTo($owner, ChatHandoffNotification::class);
})->with([
    'georgian' => ['ოპერატორთან მინდა დალაპარაკება'],
    'georgian, a person' => ['ადამიანს შეიძლება ველაპარაკო?'],
    'english' => ['Can I talk to a real person please'],
    'russian' => ['Позовите оператора'],
]);

it('collects missing order details, then hands the ready order to a person', function () {
    [, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა M ზომაში ავიღებ');

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($chat->handoff_reason)->toBeNull()
        ->and(sentToBuyer())->toHaveCount(1);

    buyerWrites($connection, 'ჩემი ნომერია 599 12 34 56, მისამართი: თბილისი, პეკინის ქ. 24');

    expect(inShop($shop, fn () => ChatConversation::sole()->handoff_reason))->toBe(HandoffReason::OrderReady);
});

it('leaves returns and complaints to people', function () {
    [, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'კაბა დაზიანებული მოვიდა, მინდა დაბრუნება');

    expect(inShop($shop, fn () => ChatConversation::sole()->handoff_reason))->toBe(HandoffReason::Return);
});

it('stays quiet while the owner has it switched off', function () {
    [$owner, $shop, $connection] = shopWithAssistant(enabled: false);

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect(sentToBuyer())->toBe([]);
    Notification::assertSentTo($owner, NewChatNotification::class);
    expect(inShop($shop, fn () => ChatConversation::sole()->section(false)))->toBe('questions');
});

it('stops answering once someone takes over, and answers again after “Finished”', function () {
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());

    $this->actingAs($owner)->post("/inbox/{$chat->id}/take-over")->assertRedirect();
    buyerWrites($connection, 'M ზომა გაქვთ?');
    expect(sentToBuyer())->toHaveCount(1);

    $this->actingAs($owner)->patch("/inbox/{$chat->id}", ['status' => 'done'])->assertRedirect();
    expect(inShop($shop, fn () => $chat->fresh()))
        ->status->toBe(ChatStatus::Done)
        ->handler->toBe(ChatConversation::HANDLER_AI)
        ->handoff_reason->toBeNull();

    buyerWrites($connection, 'მიწოდება ბათუმში რა ღირს?');
    expect(sentToBuyer())->toHaveCount(2)
        ->and(inShop($shop, fn () => $chat->fresh()->status))->toBe(ChatStatus::Open);
});

it('takes a chat back once the team confirms its order, silently, and answers when the buyer writes', function () {
    [$owner, $shop, $connection] = shopWithAssistant();
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $this->actingAs($owner)->post("/inbox/{$chat->id}/take-over")->assertRedirect();

    inShop($shop, function () use ($shop, $chat, $owner) {
        $order = Order::factory()->create(['shop_id' => $shop->id, 'chat_conversation_id' => $chat->id, 'status' => OrderStatus::New]);
        app(OrderStatusService::class)->transition($order, OrderStatus::Confirmed, $owner);
    });

    expect(inShop($shop, fn () => $chat->fresh()))
        ->handler->toBe(ChatConversation::HANDLER_AI)
        ->handoff_reason->toBeNull()
        ->and(sentToBuyer())->toHaveCount(1);

    buyerWrites($connection, 'მიწოდება ბათუმში რა ღირს?');
    expect(sentToBuyer())->toHaveCount(2);
});

it('sends nothing when someone takes over while the reply is being written', function () {
    [, $shop, $connection] = shopWithAssistant();
    app()->instance(ChatAssistant::class, new class implements ChatAssistant
    {
        public function decide(ChatConversation $conversation): AssistantDecision
        {
            $taken = $conversation->fresh();
            $taken->handOff(HandoffReason::TakenOver);
            $taken->save();

            return AssistantDecision::answer('M ზომა გვაქვს.');
        }
    });

    buyerWrites($connection, 'M ზომა გაქვთ?');

    expect(sentToBuyer())->toBe([]);
});

it('lets a returning buyer order again, and keeps a deleted order with the team', function () {
    [$owner, $shop, $connection] = shopWithAssistant();
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $order = inShop($shop, fn () => Order::factory()->create(['shop_id' => $shop->id, 'chat_conversation_id' => $chat->id, 'status' => OrderStatus::New]));
    inShop($shop, fn () => $chat->fresh()->update(['status' => ChatStatus::Done]));

    $this->actingAs($owner)->get("/orders/new?chat={$chat->id}")->assertRedirect("/orders/{$order->id}");

    $this->travel(3)->days();
    buyerWrites($connection, 'კიდევ ერთი კაბა მინდა');

    $this->actingAs($owner)->get("/orders/new?chat={$chat->id}")->assertOk();

    $this->travelBack();
    $this->actingAs($owner)->delete("/orders/{$order->id}")->assertRedirect();

    expect(inShop($shop, fn () => $chat->fresh()))
        ->status->toBe(ChatStatus::Open)
        ->handoff_reason->toBe(HandoffReason::TakenOver);
});

it('keeps a problem raised after the order with the team when the order is confirmed', function () {
    [$owner, $shop, $connection] = shopWithAssistant();
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $order = inShop($shop, fn () => Order::factory()->create(['shop_id' => $shop->id, 'chat_conversation_id' => $chat->id, 'status' => OrderStatus::New, 'created_at' => now()->subHour()]));
    inShop($shop, function () use ($chat) {
        $problem = $chat->fresh();
        $problem->handOff(HandoffReason::Return);
        $problem->save();
    });

    inShop($shop, fn () => app(OrderStatusService::class)->transition($order, OrderStatus::Confirmed, $owner));

    expect(inShop($shop, fn () => $chat->fresh()))
        ->handler->toBe(ChatConversation::HANDLER_PERSON)
        ->handoff_reason->toBe(HandoffReason::Return);
});

it('is not taken over again by an older team message that Meta delivers late', function () {
    [$owner, $shop, $connection] = shopWithAssistant();
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $typedAt = now()->subMinute();
    $this->actingAs($owner)->post("/inbox/{$chat->id}/take-over")->assertRedirect();
    $this->actingAs($owner)->post("/inbox/{$chat->id}/resume-ai")->assertRedirect();

    ProcessMetaWebhook::dispatchSync([
        'object' => 'instagram',
        'entry' => [['id' => $connection->external_id, 'messaging' => [[
            'sender' => ['id' => $connection->external_id], 'recipient' => ['id' => 'igsid-1'], 'timestamp' => $typedAt->getTimestampMs(),
            'message' => ['mid' => 'm_late', 'text' => 'ერთი წუთით', 'is_echo' => true],
        ]]]],
    ]);

    expect(inShop($shop, fn () => $chat->fresh()->handler))->toBe(ChatConversation::HANDLER_AI);
});

it('keeps the chat for a word sent right after confirming, and gives it to the team for a later one', function () {
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $this->actingAs($owner)->post("/inbox/{$chat->id}/take-over")->assertRedirect();
    inShop($shop, function () use ($shop, $chat, $owner) {
        $order = Order::factory()->create(['shop_id' => $shop->id, 'chat_conversation_id' => $chat->id, 'status' => OrderStatus::New]);
        app(OrderStatusService::class)->transition($order, OrderStatus::Confirmed, $owner);
    });

    $this->travel(2)->minutes();
    shopWritesInInstagramApp($connection, 'დადასტურებულია, მადლობა!');
    buyerWrites($connection, 'მადლობა, როდის მომივა?');

    expect(sentToBuyer())->toHaveCount(2)
        ->and(inShop($shop, fn () => $chat->fresh()->handler))->toBe(ChatConversation::HANDLER_AI);

    $this->travel(15)->minutes();
    shopWritesInInstagramApp($connection, 'ხვალ მე დაგირეკავთ');
    buyerWrites($connection, 'კარგი');

    expect(sentToBuyer())->toHaveCount(2)
        ->and(inShop($shop, fn () => $chat->fresh()->handoff_reason))->toBe(HandoffReason::TakenOver);
});

it('sends the buyer what they ordered when the team confirms it, once', function () {
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();
    buyerWrites($connection, 'შავი საღამოს კაბა მინდა');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $order = inShop($shop, function () use ($shop, $chat) {
        $order = Order::factory()->create(['shop_id' => $shop->id, 'number' => 77, 'chat_conversation_id' => $chat->id, 'status' => OrderStatus::New, 'delivery_fee' => 500, 'discount' => 0, 'total' => 12500, 'city' => 'ბათუმი', 'delivery_address' => 'გორგასლის 5']);
        OrderItem::factory()->create(['shop_id' => $shop->id, 'order_id' => $order->id, 'variant_id' => null, 'product_name' => 'შავი საღამოს კაბა', 'variant_label' => 'M', 'qty' => 1, 'unit_price' => 12000]);

        return $order;
    });
    $before = count(sentToBuyer());

    $this->actingAs($owner)->patch(route('orders.status', $order), ['status' => 'confirmed'])->assertRedirect();

    $sent = sentToBuyer();
    expect($sent)->toHaveCount($before + 1)
        ->and(end($sent))->toContain('#77', 'შავი საღამოს კაბა (M) × 1', 'ბათუმი, გორგასლის 5', 'დადასტურებულია')
        ->and(inShop($shop, fn () => $chat->fresh()->handler))->toBe(ChatConversation::HANDLER_AI);

    // Cancelled, reopened and confirmed again: the buyer is not told twice.
    foreach (['cancelled', 'new', 'confirmed'] as $status) {
        $this->actingAs($owner)->patch(route('orders.status', $order), ['status' => $status]);
    }

    expect(sentToBuyer())->toHaveCount($before + 1);
});

it('asks the team to tell the buyer themselves when the chat can no longer be written to automatically', function () {
    [$owner, $shop, $connection] = shopWithAssistant();
    buyerWrites($connection, 'შავი საღამოს კაბა მინდა');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $order = inShop($shop, fn () => Order::factory()->create(['shop_id' => $shop->id, 'chat_conversation_id' => $chat->id, 'status' => OrderStatus::New]));
    $before = count(sentToBuyer());
    $this->travel(2)->days();

    $this->actingAs($owner)->patch(route('orders.status', $order), ['status' => 'confirmed'])->assertRedirect();

    expect(sentToBuyer())->toHaveCount($before);
});

it('steps back when someone answers from the chat page or the Instagram app', function () {
    [$owner, $shop, $connection] = shopWithAssistant();
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());

    // Someone types in the Instagram app (not sent from here).
    ProcessMetaWebhook::dispatchSync([
        'object' => 'instagram',
        'entry' => [['id' => $connection->external_id, 'messaging' => [[
            'sender' => ['id' => $connection->external_id], 'recipient' => ['id' => 'igsid-1'], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => 'm_app', 'text' => 'გამარჯობა, მე ნინო ვარ, დაგეხმარებით', 'is_echo' => true],
        ]]]],
    ]);

    expect(inShop($shop, fn () => $chat->fresh()->handoff_reason))->toBe(HandoffReason::TakenOver);
});

it('does not take the assistant’s own message, echoed back by Meta, for a person answering', function () {
    [, $shop, $connection] = shopWithAssistant();
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $assistantText = collect($chat->messages)->last()['text'];

    ProcessMetaWebhook::dispatchSync([
        'object' => 'instagram',
        'entry' => [['id' => $connection->external_id, 'messaging' => [[
            'sender' => ['id' => $connection->external_id], 'recipient' => ['id' => 'igsid-1'], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => 'm_other_id', 'text' => $assistantText, 'is_echo' => true],
        ]]]],
    ]);

    expect(inShop($shop, fn () => $chat->fresh()->handoff_reason))->toBeNull();
});

it('hands over instead of going silent when Meta refuses the reply', function () {
    [$owner, $shop, $connection] = shopWithAssistant();
    // Replace the default "sent" answer with Meta refusing.
    Http::swap(new HttpFactory);
    Http::fake([
        'graph.facebook.com/*/messages' => Http::response(['error' => ['message' => 'Unknown error', 'code' => 2]], 500),
        'graph.facebook.com/*' => Http::response(['name' => 'Nino', 'username' => 'nino.b_92']),
    ]);

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect(inShop($shop, fn () => ChatConversation::sole()->handoff_reason))->toBe(HandoffReason::Failed);
    Notification::assertSentTo($owner, ChatHandoffNotification::class);
});

it('lists handed-over chats first and keeps the assistant’s chats out of the team’s count', function () {
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', buyer: 'buyer-a');
    buyerWrites($connection, 'ოპერატორი მინდა', buyer: 'buyer-b');

    $this->actingAs($owner)->get('/inbox')->assertInertia(fn (Assert $page) => $page
        ->where('filters.section', 'person')
        ->where('counts.person', 1)
        ->where('counts.ai', 1)
        ->where('openCount', 1)
        ->where('openChats', 1)
        ->has('conversations.data', 1)
        ->where('conversations.data.0.handoff.reason', 'requested'));
});

it('lets only the owner switch the assistant on', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs(staffOf($shop))->put('/settings/channels/assistant', ['enabled' => true])->assertForbidden();
    $this->actingAs($owner)->put('/settings/channels/assistant', ['enabled' => true])->assertRedirect();

    expect($shop->fresh()->aiRepliesEnabled())->toBeTrue();
});

/*
| The owner's own first message.
*/

it('introduces itself with the owner’s own first message, used as written', function () {
    [$owner, $shop, $connection] = shopWithAssistant();
    $this->actingAs($owner)->put('/settings/channels/assistant/intro', ['intro' => 'სალამი! ნინოს ბუტიკის ბოტი ვარ. ოპერატორთან დასაკავშირებლად დაწერეთ „ოპერატორი“.'])->assertSessionHasNoErrors();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect(sentToBuyer()[0])
        ->toStartWith('სალამი! ნინოს ბუტიკის ბოტი ვარ.')
        ->not->toContain('ავტომატური ასისტენტი')
        ->and(substr_count(sentToBuyer()[0], 'ოპერატორი'))->toBe(1);
});

it('adds how to reach a person when the owner’s message does not say it', function () {
    [$owner, , $connection] = shopWithAssistant();
    $this->actingAs($owner)->put('/settings/channels/assistant/intro', ['intro' => 'სალამი, მადლობა რომ მოგვწერეთ!'])->assertSessionHasNoErrors();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect(sentToBuyer()[0])->toStartWith("სალამი, მადლობა რომ მოგვწერეთ!\nადამიანთან სასაუბროდ ნებისმიერ დროს მომწერეთ „ოპერატორი“.");
});

it('goes back to the built-in first message when the owner clears theirs, and shows it as the placeholder', function () {
    [$owner, $shop] = shopWithAssistant();
    $this->actingAs($owner)->put('/settings/channels/assistant/intro', ['intro' => 'სალამი!']);

    $this->actingAs($owner)->put('/settings/channels/assistant/intro', ['intro' => '   '])->assertSessionHasNoErrors();

    expect($shop->fresh()->assistantIntro())->toBeNull();
    $this->actingAs($owner)->get('/settings/channels')->assertInertia(fn (Assert $page) => $page
        ->where('aiIntro', null)
        ->where('aiIntroDefault', fn (string $text) => str_contains($text, $shop->name)));
});

it('lets only the owner change the first message, and keeps it short', function () {
    [$owner, $shop] = shopWithAssistant();

    $this->actingAs(staffOf($shop))->put('/settings/channels/assistant/intro', ['intro' => 'სალამი'])->assertForbidden();
    $this->actingAs($owner)->put('/settings/channels/assistant/intro', ['intro' => str_repeat('ა', 601)])->assertSessionHasErrors('intro');
});

/**
 * Meta gives every sent reply its own id, so each one is kept as a separate message (the default fake reuses one id).
 */
function metaGivesEachReplyAnId(): void
{
    Http::swap(new HttpFactory);
    Http::fake([
        'graph.facebook.com/*/messages' => fn () => Http::response(['recipient_id' => 'igsid-1', 'message_id' => 'm_'.uniqid()]),
        'graph.facebook.com/*' => Http::response(['name' => 'Nino', 'username' => 'nino.b_92']),
    ]);
}

it('hands the chat to the owner after 20 AI replies in one chat session', function () {
    config(['businessos.assistant.max_replies_per_session' => 2]);
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    $sent = sentToBuyer();
    expect($sent)->toHaveCount(3)
        ->and($sent[2])->toBe('ჩატი ჩვენს გუნდს გადავეცი, მალე ადამიანი გიპასუხებთ.')
        ->and(inShop($shop, fn () => ChatConversation::sole()->handoff_reason))->toBe(HandoffReason::TooManyMessages);
    Notification::assertSentToTimes($owner, ChatHandoffNotification::class, 1);
});

it('lets the owner answer a chat the assistant handed over for its reply limit', function () {
    config(['businessos.assistant.max_replies_per_session' => 1]);
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());

    $this->actingAs($owner)->post("/inbox/{$chat->id}/reply", ['text' => 'გამარჯობა, ნინო ვარ მაღაზიიდან'])->assertSessionHasNoErrors();
    buyerWrites($connection, 'კარგი, გმადლობთ');

    expect(sentToBuyer())->toHaveCount(3)
        ->and(sentToBuyer()[2])->toBe('გამარჯობა, ნინო ვარ მაღაზიიდან');
});

it('starts a new session for the assistant once the owner marks the chat finished', function () {
    config(['businessos.assistant.max_replies_per_session' => 1]);
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $this->actingAs($owner)->patch("/inbox/{$chat->id}", ['status' => 'done'])->assertRedirect();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect(sentToBuyer())->toHaveCount(3)
        ->and(sentToBuyer()[2])->toContain('120 ₾')
        ->and(inShop($shop, fn () => $chat->fresh()->handoff_reason))->toBeNull();
});

it('caps AI replies to one buyer per day across chat sessions', function () {
    config(['businessos.assistant.max_replies_per_day' => 2]);
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $this->actingAs($owner)->patch("/inbox/{$chat->id}", ['status' => 'done'])->assertRedirect();
    $this->travel(6)->hours();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect(inShop($shop, fn () => $chat->fresh()->handoff_reason))->toBe(HandoffReason::TooManyMessages);

    // A day later the assistant may answer this buyer again.
    $this->actingAs($owner)->patch("/inbox/{$chat->id}", ['status' => 'done'])->assertRedirect();
    $this->travel(25)->hours();
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect(inShop($shop, fn () => $chat->fresh()->handoff_reason))->toBeNull();
});

it('tells the owner when a handed-over buyer keeps writing without an answer', function () {
    config(['businessos.assistant.max_replies_per_session' => 1, 'businessos.assistant.busy_buyer_every' => 3]);
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    foreach (range(1, 5) as $unused) {
        buyerWrites($connection, 'გამარჯობა???');
    }

    Notification::assertSentToTimes($owner, BuyerKeepsWritingNotification::class, 1);
    Notification::assertSentTo($owner, BuyerKeepsWritingNotification::class, function (BuyerKeepsWritingNotification $notification) use ($owner): bool {
        $item = app(NotificationPresenter::class)->present('n1', $notification->toArray($owner), null, now());

        return $item['kind'] === 'handoff' && $item['title'] === 'nino.b_92' && $item['body'] === '3 messages waiting for your answer';
    });

    // Once someone answers, the count starts again.
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $this->actingAs($owner)->post("/inbox/{$chat->id}/reply", ['text' => 'ერთი წუთით'])->assertSessionHasNoErrors();
    buyerWrites($connection, 'კარგი');

    Notification::assertSentToTimes($owner, BuyerKeepsWritingNotification::class, 1);
});

it('sends new chats to the owner once the shop used up its AI chats for the month', function () {
    config(['businessos.plans.start.ai_chats' => 2, 'businessos.assistant.count_from_reply' => 1]);
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-1');
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-2');
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-3');

    $third = inShop($shop, fn () => ChatConversation::query()->where('external_thread_id', 'buyer-3')->sole());

    // The third buyer hears nothing from the assistant: the owner answers them.
    expect(sentToBuyer())->toHaveCount(2)
        ->and($third->handoff_reason)->toBe(HandoffReason::AllowanceUsed);
    Notification::assertSentTo($owner, ChatHandoffNotification::class, fn (ChatHandoffNotification $notification): bool => $notification->toArray($owner)['conversationId'] === $third->id);
});

it('keeps answering a chat it already took on after the month’s AI chats run out', function () {
    config(['businessos.plans.start.ai_chats' => 1, 'businessos.assistant.count_from_reply' => 1]);
    metaGivesEachReplyAnId();
    [, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-1');
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-2');
    buyerWrites($connection, 'შავი საღამოს კაბა M ზომა გაქვთ?', 'buyer-1');

    expect(sentToBuyer())->toHaveCount(2)
        ->and(inShop($shop, fn () => ChatConversation::query()->where('external_thread_id', 'buyer-1')->sole()->handoff_reason))->toBeNull();
});

it('counts a new chat session of the same buyer as another AI chat', function () {
    config(['businessos.plans.start.ai_chats' => 1, 'businessos.assistant.count_from_reply' => 1]);
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $this->actingAs($owner)->patch("/inbox/{$chat->id}", ['status' => 'done'])->assertRedirect();
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect(inShop($shop, fn () => $chat->fresh()->handoff_reason))->toBe(HandoffReason::AllowanceUsed);
});

it('starts the AI chats again on the 1st of the month', function () {
    $this->travelTo(now()->setDate(2026, 11, 28));
    config(['businessos.plans.start.ai_chats' => 1, 'businessos.assistant.count_from_reply' => 1]);
    metaGivesEachReplyAnId();
    [, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-1');
    $this->travelTo(now()->setDate(2026, 12, 1)->setTime(9, 0));
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-2');

    expect(sentToBuyer())->toHaveCount(2)
        ->and(inShop($shop, fn () => ChatConversation::query()->where('external_thread_id', 'buyer-2')->sole()->handoff_reason))->toBeNull();
});

it('tells the owner at 80% of the month’s AI chats and when they are used up', function () {
    config(['businessos.plans.start.ai_chats' => 5, 'businessos.assistant.count_from_reply' => 1]);
    metaGivesEachReplyAnId();
    [$owner, , $connection] = shopWithAssistant();

    foreach (range(1, 6) as $buyer) {
        buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', "buyer-{$buyer}");
    }

    $sent = Notification::sent($owner, AssistantAllowanceNotification::class)
        ->map(fn (AssistantAllowanceNotification $notification): array => app(NotificationPresenter::class)->present('n', $notification->toArray($owner), null, now()))
        ->values();

    expect($sent)->toHaveCount(2)
        ->and($sent[0]['title'])->toBe('4 of 5 AI chats used this month')
        ->and($sent[0]['body'])->toBe('When they run out, new chats come to you until '.now()->addMonthNoOverflow()->startOfMonth()->translatedFormat('j F').'. Business gives 1 200 AI chats a month for 249 ₾.')
        ->and($sent[1]['title'])->toBe('AI chats for this month are used up')
        ->and($sent[1]['body'])->toEndWith('Business gives 1 200 AI chats a month for 249 ₾.')
        ->and($sent[1]['url'])->toBe(route('settings.plan'));
});

it('shows the owner how many AI chats are used this month', function () {
    config(['businessos.plans.start.ai_chats' => 500, 'businessos.assistant.count_from_reply' => 1]);
    metaGivesEachReplyAnId();
    [$owner, , $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-1');
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-2');

    $this->actingAs($owner)->get('/settings/channels')->assertInertia(fn (Assert $page) => $page
        ->where('aiUsage.used', 2)
        ->where('aiUsage.allowance', 500)
        ->where('aiUsage.resetsOn', now()->addMonthNoOverflow()->startOfMonth()->translatedFormat('j F')));
});

it('uses the extra chats only after the month’s chats run out, and keeps them across months', function () {
    config(['businessos.plans.start.ai_chats' => 1, 'businessos.assistant.count_from_reply' => 1]);
    metaGivesEachReplyAnId();
    [, $shop, $connection] = shopWithAssistant();
    $shop->update(['settings' => [...$shop->settings, 'ai_chat_credits' => 2]]);

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-1');

    // The plan's chat paid for the first one: the extra chats are untouched.
    expect($shop->fresh()->aiChatCredits())->toBe(2);

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-2');

    expect($shop->fresh()->aiChatCredits())->toBe(1)
        ->and(inShop($shop, fn () => ChatConversation::query()->where('external_thread_id', 'buyer-2')->sole()->handoff_reason))->toBeNull();

    // Next month the plan's chat is back first; the one extra chat left is still there.
    $this->travel(1)->months();
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-3');

    expect($shop->fresh()->aiChatCredits())->toBe(1);
});

it('hands new chats to the owner only once both the month’s and the extra chats are used up', function () {
    config(['businessos.plans.start.ai_chats' => 1, 'businessos.assistant.count_from_reply' => 1]);
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();
    $shop->update(['settings' => [...$shop->settings, 'ai_chat_credits' => 1]]);

    foreach (range(1, 3) as $buyer) {
        buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', "buyer-{$buyer}");
    }

    expect(sentToBuyer())->toHaveCount(2)
        ->and($shop->fresh()->aiChatCredits())->toBe(0)
        ->and(inShop($shop, fn () => ChatConversation::query()->where('external_thread_id', 'buyer-3')->sole()->handoff_reason))->toBe(HandoffReason::AllowanceUsed);

    $titles = Notification::sent($owner, AssistantAllowanceNotification::class)
        ->map(fn (AssistantAllowanceNotification $notification): array => app(NotificationPresenter::class)->present('n', $notification->toArray($owner), null, now()))
        ->values();

    // The month's chat ran out while extra chats were left, then the extra chats ran out.
    expect($titles->pluck('title')->all())->toBe(['AI chats for this month are used up', 'Extra AI chats are used up'])
        ->and($titles[0]['body'])->toBe('The assistant now uses your extra chats: 1 left.');
});

/*
| Guards: short chats are free, long AI chats are flagged, buyers can be blocked from AI replies, and the assistant never
| cuts into a conversation a person is having.
*/

function shopWritesInInstagramApp(ChannelConnection $connection, string $text, string $buyer = 'igsid-1'): void
{
    ProcessMetaWebhook::dispatchSync([
        'object' => 'instagram',
        'entry' => [['id' => $connection->external_id, 'messaging' => [[
            'sender' => ['id' => $connection->external_id], 'recipient' => ['id' => $buyer], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => 'm_app_'.fake()->uuid(), 'text' => $text, 'is_echo' => true],
        ]]]],
    ]);
}

it('does not count a chat session as an AI chat until the assistant sends its third reply', function () {
    config(['businessos.plans.start.ai_chats' => 500]);
    metaGivesEachReplyAnId();
    [$owner, , $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    buyerWrites($connection, 'შავი საღამოს კაბა M ზომა გაქვთ?');

    expect(sentToBuyer())->toHaveCount(2);
    $this->actingAs($owner)->get('/settings/channels')->assertInertia(fn (Assert $page) => $page->where('aiUsage.used', 0));

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect(sentToBuyer())->toHaveCount(3);
    $this->actingAs($owner)->get('/settings/channels')->assertInertia(fn (Assert $page) => $page->where('aiUsage.used', 1));
});

it('hands a new chat to the team once a counted chat used up the month', function () {
    config(['businessos.plans.start.ai_chats' => 1]);
    metaGivesEachReplyAnId();
    [, $shop, $connection] = shopWithAssistant();

    // The first buyer uses the month's only chat.
    foreach (range(1, 3) as $ignored) {
        buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-1');
    }

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-2');

    expect(inShop($shop, fn () => ChatConversation::query()->where('external_thread_id', 'buyer-2')->sole()->handoff_reason))->toBe(HandoffReason::AllowanceUsed);
});

it('hands a short chat to the team when it would start counting and other chats used up the month meanwhile', function () {
    config(['businessos.plans.start.ai_chats' => 1]);
    metaGivesEachReplyAnId();
    [, $shop, $connection] = shopWithAssistant();

    // Both buyers start while the month's chat is still free.
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-1');
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-2');

    foreach (range(1, 2) as $ignored) {
        buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-1');
    }

    // Buyer 2's third reply would count, but buyer 1 took the last chat: a person carries on (the buyer is told).
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-2');
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-2');

    expect(inShop($shop, fn () => ChatConversation::query()->where('external_thread_id', 'buyer-2')->sole()->handoff_reason))->toBe(HandoffReason::AllowanceUsed)
        ->and(collect(sentToBuyer())->last())->toBe(__('I have passed the chat to our team, a person will answer you soon.', [], 'ka'));
});

it('puts a long AI chat into “Might need help”, and takes it out when the owner says it looks fine', function () {
    config(['businessos.assistant.review_after_replies' => 2]);
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();

    foreach (range(1, 3) as $ignored) {
        buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    }

    $chat = inShop($shop, fn () => ChatConversation::sole());

    expect($chat->ai_replies)->toBe(3)
        ->and($chat->section(true))->toBe('review');

    $this->actingAs($owner)->get('/inbox')->assertInertia(fn (Assert $page) => $page
        ->where('counts.review', 1)
        ->where('counts.ai', 0)
        ->where('filters.section', 'review')
        ->where('conversations.data.0.needsReview', true));

    $this->actingAs($owner)->post("/inbox/{$chat->id}/looks-fine")->assertRedirect();

    expect(inShop($shop, fn () => $chat->fresh()->section(true)))->toBe('ai');
});

it('never answers a buyer blocked from AI replies, and keeps them blocked after the chat is finished', function () {
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());

    $this->actingAs($owner)->post("/inbox/{$chat->id}/block")->assertRedirect();
    buyerWrites($connection, 'შავი საღამოს კაბა M ზომა გაქვთ?');

    expect(sentToBuyer())->toHaveCount(1)
        ->and(inShop($shop, fn () => $chat->fresh()->section(true)))->toBe('blocked');

    // Finished, and the buyer writes again: still no AI, and the team is not alerted.
    $this->actingAs($owner)->patch("/inbox/{$chat->id}", ['status' => 'done'])->assertRedirect();
    Notification::fake();
    buyerWrites($connection, 'გამარჯობა');

    expect(sentToBuyer())->toHaveCount(1)
        ->and(inShop($shop, fn () => $chat->fresh()->section(true)))->toBe('blocked');
    Notification::assertNotSentTo($owner, NewChatNotification::class);

    $this->actingAs($owner)->get('/inbox?section=blocked')->assertInertia(fn (Assert $page) => $page
        ->where('counts.blocked', 1)
        ->where('conversations.data.0.blocked', true));

    // Unblocked: after the next "Finished" the assistant answers again.
    $this->actingAs($owner)->delete("/inbox/{$chat->id}/block")->assertRedirect();
    $this->actingAs($owner)->patch("/inbox/{$chat->id}", ['status' => 'done'])->assertRedirect();
    $this->travel(1)->hours();
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect(sentToBuyer())->toHaveCount(2);
});

it('does not answer a buyer the owner started writing to from the Instagram app', function () {
    metaGivesEachReplyAnId();
    [, $shop, $connection] = shopWithAssistant();

    shopWritesInInstagramApp($connection, 'გამარჯობა ნინო, თქვენი შეკვეთა მზადაა');
    buyerWrites($connection, 'დიდი მადლობა, როდის მოიტანთ?');

    $chat = inShop($shop, fn () => ChatConversation::sole());

    expect(sentToBuyer())->toBe([])
        ->and($chat->status)->toBe(ChatStatus::Open)
        ->and($chat->handoff_reason)->toBe(HandoffReason::TakenOver);
});

it('does not answer when the owner writes into a handled chat', function () {
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $this->actingAs($owner)->patch("/inbox/{$chat->id}", ['status' => 'done'])->assertRedirect();

    // Hours later the owner writes to the buyer from the app, and the buyer answers a while later (before the
    // assistant would take an unanswered chat back).
    config(['businessos.assistant.take_back_after_hours' => 1]);
    $this->travel(3)->hours();
    shopWritesInInstagramApp($connection, 'ახალი კაბები შემოვიდა, გაინტერესებთ?');
    $this->travel(45)->minutes();
    buyerWrites($connection, 'კი, მაჩვენეთ');

    expect(sentToBuyer())->toHaveCount(1)
        ->and(inShop($shop, fn () => $chat->fresh()->handoff_reason))->toBe(HandoffReason::TakenOver);
});

it('stays quiet when the buyer answers a person right after the chat was finished', function () {
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $this->actingAs($owner)->post("/inbox/{$chat->id}/reply", ['text' => 'გამოგიგზავნით ხვალ'])->assertSessionHasNoErrors();
    $this->actingAs($owner)->patch("/inbox/{$chat->id}", ['status' => 'done'])->assertRedirect();

    $this->travel(5)->minutes();
    buyerWrites($connection, 'კარგი, მადლობა!');

    expect(sentToBuyer())->toHaveCount(2)
        ->and(inShop($shop, fn () => $chat->fresh()->handoff_reason))->toBe(HandoffReason::TakenOver);
});

it('leaves a chat the owner was answering with the owner when the assistant is turned on', function () {
    metaGivesEachReplyAnId();
    [, $shop, $connection] = shopWithAssistant(enabled: false);

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    shopWritesInInstagramApp($connection, '120 ლარი');
    $shop->update(['settings' => [...$shop->settings, 'ai_replies' => true]]);
    config(['businessos.assistant.take_back_after_hours' => 1]);
    $this->travel(45)->minutes();
    buyerWrites($connection, 'M ზომა გაქვთ?');

    expect(sentToBuyer())->toBe([]);
});

it('gives a chat nobody from the team has written in for hours back to the assistant when the buyer writes again', function () {
    metaGivesEachReplyAnId();
    [, $shop, $connection] = shopWithAssistant();

    shopWritesInInstagramApp($connection, 'ახალი კაბები შემოვიდა, გაინტერესებთ?');
    buyerWrites($connection, 'კი');
    expect(sentToBuyer())->toBe([]);

    $this->travel(5)->hours();
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect(sentToBuyer())->toHaveCount(1)
        ->and($chat->isAnsweredByAi())->toBeTrue();
});

it('brings a deleted chat back when the buyer writes again, and the assistant answers it', function () {
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $this->actingAs($owner)->delete("/inbox/{$chat->id}")->assertRedirect();
    expect(inShop($shop, fn () => ChatConversation::count()))->toBe(0);

    buyerWrites($connection, 'M ზომა გაქვთ?');

    $back = inShop($shop, fn () => ChatConversation::sole());
    expect($back->status)->toBe(ChatStatus::Open)
        ->and($back->isAnsweredByAi())->toBeTrue()
        ->and(array_column($back->messages, 'text'))->toContain('M ზომა გაქვთ?')
        ->and(sentToBuyer())->toHaveCount(2);
});

it('stays quiet while the assistant answers, and sounds the order alert when the order is ready', function () {
    [$owner, , $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა M ზომაში ავიღებ');

    Notification::assertNotSentTo($owner, NewChatNotification::class);
    Notification::assertNotSentTo($owner, ChatHandoffNotification::class);

    buyerWrites($connection, 'ჩემი ნომერია 599 12 34 56, მისამართი: თბილისი, პეკინის ქ. 24');

    Notification::assertSentTo($owner, ChatHandoffNotification::class, function (ChatHandoffNotification $notification) use ($owner): bool {
        $item = app(NotificationPresenter::class)->present('n1', $notification->toArray($owner), null, now());

        return $item['sound'] === 'order' && $item['title'] === 'nino.b_92';
    });
});

it('alerts the team once for a chat that needs them, not for each further message', function () {
    metaGivesEachReplyAnId();
    [$owner, , $connection] = shopWithAssistant();

    buyerWrites($connection, 'ოპერატორი');

    foreach (range(1, 12) as $unused) {
        buyerWrites($connection, 'გამარჯობა???');
    }

    Notification::assertSentToTimes($owner, ChatHandoffNotification::class, 1);
    Notification::assertNotSentTo($owner, BuyerKeepsWritingNotification::class);
    Notification::assertNotSentTo($owner, NewChatNotification::class);
});

it('keeps a chat the assistant handed to a person with the team, however long it waits', function () {
    metaGivesEachReplyAnId();
    [, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'ოპერატორი');
    $handOffNotes = count(sentToBuyer());

    $this->travel(5)->hours();
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect(sentToBuyer())->toHaveCount($handOffNotes)
        ->and(inShop($shop, fn () => ChatConversation::sole()->handoff_reason))->toBe(HandoffReason::Requested);
});

it('never gives chats back to the assistant when the owner turned that off', function () {
    metaGivesEachReplyAnId();
    config(['businessos.assistant.take_back_after_hours' => 0]);
    [, $shop, $connection] = shopWithAssistant();

    shopWritesInInstagramApp($connection, 'ახალი კაბები შემოვიდა, გაინტერესებთ?');
    $this->travel(5)->hours();
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect(sentToBuyer())->toBe([]);
});

it('lets the owner hand a chat they took over back to the assistant, which answers the waiting message', function () {
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();

    shopWritesInInstagramApp($connection, 'გამარჯობა ნინო, ახალი კაბები შემოვიდა');
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());

    expect(sentToBuyer())->toBe([]);
    $this->actingAs($owner)->get("/inbox/{$chat->id}")->assertInertia(fn (Assert $page) => $page->where('conversation.canResumeAi', true));

    // Right away, although the owner wrote a moment ago.
    $this->actingAs($owner)->post("/inbox/{$chat->id}/resume-ai")->assertRedirect();

    expect(sentToBuyer())->toHaveCount(1)
        ->and(inShop($shop, fn () => $chat->fresh()->section(true)))->toBe('ai');

    // The assistant keeps going with this buyer.
    buyerWrites($connection, 'M ზომა გაქვთ?');

    expect(sentToBuyer())->toHaveCount(2);

    // The owner writing again takes it back over.
    shopWritesInInstagramApp($connection, 'მე გიპასუხებთ');
    buyerWrites($connection, 'კარგი');

    expect(sentToBuyer())->toHaveCount(2)
        ->and(inShop($shop, fn () => $chat->fresh()->handoff_reason))->toBe(HandoffReason::TakenOver);
});

it('lets the assistant answer again after it handed a chat over, with its reply limit starting again', function () {
    config(['businessos.assistant.max_replies_per_session' => 1]);
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    buyerWrites($connection, 'M ზომა გაქვთ?');
    $chat = inShop($shop, fn () => ChatConversation::sole());

    expect($chat->handoff_reason)->toBe(HandoffReason::TooManyMessages);

    $this->actingAs($owner)->post("/inbox/{$chat->id}/resume-ai")->assertRedirect();

    expect(inShop($shop, fn () => $chat->fresh()->handoff_reason))->toBeNull()
        ->and(collect(inShop($shop, fn () => $chat->fresh()->messages))->last()['byAssistant'] ?? false)->toBeTrue();
});

it('does not hand a blocked buyer back to the assistant', function () {
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $this->actingAs($owner)->post("/inbox/{$chat->id}/block")->assertRedirect();
    buyerWrites($connection, 'M ზომა გაქვთ?');

    $this->actingAs($owner)->post("/inbox/{$chat->id}/resume-ai")->assertRedirect();

    expect(sentToBuyer())->toHaveCount(1)
        ->and(inShop($shop, fn () => $chat->fresh()->section(true)))->toBe('blocked');
});

/*
| The customer blacklist: the AI never answers people on it, and buyers blocked from AI replies in a chat join it.
*/

it('puts a buyer blocked from AI replies in a chat on the customer blacklist', function () {
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());

    $this->actingAs($owner)->post("/inbox/{$chat->id}/block")->assertRedirect();

    $customer = inShop($shop, fn () => $chat->fresh()->customer);
    expect($customer)->not->toBeNull()
        ->and($customer->isBlacklisted())->toBeTrue();

    $this->actingAs($owner)->get('/customers?blacklisted=1')->assertInertia(fn (Assert $page) => $page
        ->where('blacklistCount', 1)
        ->where('customers.data.0.id', $customer->id)
        ->where('customers.data.0.isBlacklisted', true));

    // Unblocking the chat takes them off the blacklist.
    $this->actingAs($owner)->delete("/inbox/{$chat->id}/block")->assertRedirect();

    expect(inShop($shop, fn () => $customer->fresh()->isBlacklisted()))->toBeFalse();
});

it('stops the AI answering a customer the owner blacklists, also in their later chats, until removed', function () {
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $customer = inShop($shop, fn () => $chat->fresh()->customer);

    $this->actingAs($owner)->post("/customers/{$customer->id}/blacklist", ['reason' => 'არ იღებს შეკვეთებს'])->assertRedirect();

    expect(inShop($shop, fn () => $chat->fresh()->isBlockedFromAi()))->toBeTrue();

    // The chat is finished; the same person writes again later: still no AI.
    $this->actingAs($owner)->patch("/inbox/{$chat->id}", ['status' => 'done'])->assertRedirect();
    $this->travel(2)->hours();
    buyerWrites($connection, 'M ზომა გაქვთ?');

    expect(sentToBuyer())->toHaveCount(1);

    $this->actingAs($owner)->get("/customers/{$customer->id}")->assertInertia(fn (Assert $page) => $page
        ->where('customer.blacklist.reason', 'არ იღებს შეკვეთებს'));

    $this->actingAs($owner)->delete("/customers/{$customer->id}/blacklist")->assertRedirect();
    $this->actingAs($owner)->patch("/inbox/{$chat->id}", ['status' => 'done'])->assertRedirect();
    $this->travel(2)->hours();
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect(sentToBuyer())->toHaveCount(2);
});

it('blocks a new chat as soon as it is recognised as a blacklisted customer', function () {
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();
    $customer = inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'Nino', 'instagram_handle' => 'nino.b_92']));
    inShop($shop, fn () => $customer->blacklist($owner));

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect(sentToBuyer())->toBe([])
        ->and($chat->customer_id)->toBe($customer->id)
        ->and($chat->isBlockedFromAi())->toBeTrue();
    Notification::assertNotSentTo($owner, NewChatNotification::class);
});

it('warns about a blacklisted customer in the order form', function () {
    [$owner, $shop] = ownerWithShop();
    $customer = inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id]));
    inShop($shop, fn () => $customer->blacklist($owner, 'ყალბი შეკვეთები'));

    $this->actingAs($owner)->get("/orders/new?customer={$customer->id}")->assertInertia(fn (Assert $page) => $page
        ->where('draft.customer.isBlacklisted', true)
        ->where('draft.customer.blacklistReason', 'ყალბი შეკვეთები'));
});

it('lets only the team members who can edit customers change the blacklist', function () {
    [, $shop] = ownerWithShop();
    $customer = inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id]));
    [$otherOwner] = ownerWithShop();

    $this->actingAs($otherOwner)->post("/customers/{$customer->id}/blacklist")->assertNotFound();
});

it('suggests nothing on its own: the chat page carries no drafted reply', function () {
    [$owner, $shop, $connection] = shopWithAssistant(enabled: false);

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());

    $this->actingAs($owner)->get("/inbox/{$chat->id}")->assertInertia(fn (Assert $page) => $page
        ->missing('conversation.reply')
        ->missing('suggestion'));
});

it('drafts a reply from the chat when someone presses “AI suggestion”', function () {
    [$owner, $shop, $connection] = shopWithAssistant(enabled: false);

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());

    $this->actingAs($owner)->postJson("/inbox/{$chat->id}/suggest")
        ->assertOk()
        ->assertJsonPath('reply', fn (?string $reply) => $reply !== null && str_contains($reply, '120'));

    // Nothing is sent to the buyer; the person decides.
    expect(sentToBuyer())->toBe([]);
});

it('offers “AI suggestion” in a chat the assistant is answering too, and in one blocked from AI', function () {
    [$owner, $shop, $connection] = shopWithAssistant();
    buyerWrites($connection, 'გამარჯობა');
    $chat = inShop($shop, fn () => ChatConversation::sole());

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $this->actingAs($owner)->postJson("/inbox/{$chat->id}/suggest")->assertOk();

    $this->actingAs($owner)->post("/inbox/{$chat->id}/block");
    buyerWrites($connection, 'M ზომა გაქვთ?');

    $this->actingAs($owner)->postJson("/inbox/{$chat->id}/suggest")
        ->assertOk()
        ->assertJsonPath('reply', fn (?string $reply) => $reply !== null && $reply !== '');
});

it('does not suggest replies in another shop’s chat', function () {
    [, $shop, $connection] = shopWithAssistant(enabled: false);
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    [$stranger] = ownerWithShop();

    $this->actingAs($stranger)->postJson("/inbox/{$chat->id}/suggest")->assertNotFound();
});

it('pauses AI reply suggestions once the month’s AI chats are used up', function () {
    config(['businessos.plans.start.ai_chats' => 0]);
    [$owner, $shop, $connection] = shopWithAssistant(enabled: false);

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());

    $this->actingAs($owner)->get("/inbox/{$chat->id}")->assertInertia(fn (Assert $page) => $page->where('aiDrafts', ['allowed' => false, 'reason' => 'used_up']));
    $this->actingAs($owner)->postJson("/inbox/{$chat->id}/suggest")->assertForbidden()->assertJsonPath('blocked', 'used_up');

    // Extra chats bring the suggestions back.
    $shop->update(['settings' => [...$shop->fresh()->settings, 'ai_chat_credits' => 10]]);
    $this->actingAs($owner)->postJson("/inbox/{$chat->id}/suggest")->assertOk();
});

it('keeps answering after a chat is deleted, when Meta delivers the old thread again', function () {
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());
    $assistantText = collect($chat->messages)->last()['text'];
    $assistantSentAt = now()->subSecond()->getTimestampMs();

    $this->actingAs($owner)->delete("/inbox/{$chat->id}")->assertRedirect();
    $this->travel(2)->seconds();

    // The assistant's own earlier reply comes back first, then the buyer writes again.
    ProcessMetaWebhook::dispatchSync([
        'object' => 'instagram',
        'entry' => [['id' => $connection->external_id, 'messaging' => [[
            'sender' => ['id' => $connection->external_id], 'recipient' => ['id' => 'igsid-1'], 'timestamp' => $assistantSentAt,
            'message' => ['mid' => 'm_old_echo', 'text' => $assistantText, 'is_echo' => true],
        ]]]],
    ]);
    expect(inShop($shop, fn () => ChatConversation::count()))->toBe(0);

    buyerWrites($connection, 'M ზომა გაქვთ?');

    $back = inShop($shop, fn () => ChatConversation::sole());
    // Only the new buyer message was added; the assistant (not a person) answered it.
    expect(array_column(array_filter($back->messages, fn (array $message): bool => ! $message['fromShop']), 'text'))->toBe(['M ზომა გაქვთ?'])
        ->and(collect($back->messages)->where('fromShop', true)->every(fn (array $message): bool => ($message['byAssistant'] ?? false) === true))->toBeTrue()
        ->and($back->status)->toBe(ChatStatus::Open)
        ->and($back->handoff_reason)->toBeNull()
        ->and($back->isAnsweredByAi())->toBeTrue()
        ->and(sentToBuyer())->toHaveCount(2);
});
