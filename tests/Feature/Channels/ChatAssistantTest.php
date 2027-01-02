<?php

use App\Enums\ChannelProvider;
use App\Enums\ChatStatus;
use App\Enums\HandoffReason;
use App\Enums\OrderStatus;
use App\Jobs\ProcessMetaWebhook;
use App\Models\AssistantReply;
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
use App\Services\Assistant\AssistantAllowance;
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
    $shop->update(['settings' => [...$shop->settings, 'ai_intro' => 'გამარჯობა! გწერთ მაღაზია „ნინოს ბუტიკი“-ის ავტომატური ასისტენტი. ადამიანთან სასაუბროდ დაწერეთ „ოპერატორი“.']]);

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
        ->and(end($sent))->toContain('#77', 'შავი საღამოს კაბა (M) × 1', 'ბათუმი, გორგასლის 5', 'დადასტურდა')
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

it('does not take Meta’s own line about a comment for a person answering, but does take a person’s link for one', function (string $text, ?HandoffReason $handoff) {
    [, $shop, $connection] = shopWithAssistant();
    $connection->update(['provider' => ChannelProvider::Facebook]);
    $page = fn (string $from, string $to, array $message) => ProcessMetaWebhook::dispatchSync(['object' => 'page', 'entry' => [['id' => $connection->external_id, 'messaging' => [[
        'sender' => ['id' => $from], 'recipient' => ['id' => $to], 'timestamp' => now()->getTimestampMs(), 'message' => $message,
    ]]]]]);
    $page('psid-1', $connection->external_id, ['mid' => 'm_buyer', 'text' => 'შავი საღამოს კაბა რა ღირს?']);

    $page($connection->external_id, 'psid-1', ['mid' => 'm_line', 'text' => $text, 'is_echo' => true]);

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($chat->handoff_reason)->toBe($handoff)
        ->and(collect($chat->messages)->contains('text', $text))->toBe($handoff !== null);
})->with([
    'Meta’s line' => ['You are responding to a user comment to a post on your Page. View comment.(https://facebook.com/61590000000000/posts/122120000000000000/?comment_id=2364870000000000)', null],
    'Meta’s line in another language' => ['თქვენ პასუხობთ კომენტარს. კომენტარის ნახვა.(https://www.facebook.com/61590000000000/posts/122120000000000000/?comment_id=2364870000000000)', null],
    'a person’s link' => ['ნახეთ აქ: https://facebook.com/61590000000000/posts/122120000000000000/', HandoffReason::TakenOver],
]);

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

    $this->actingAs(staffOf($shop))->put('/settings/ai/assistant', ['enabled' => true])->assertForbidden();
    $this->actingAs($owner)->put('/settings/ai/assistant', ['enabled' => true])->assertRedirect();

    expect($shop->fresh()->aiRepliesEnabled())->toBeTrue();
});

/*
| The owner's own first message.
*/

it('introduces itself with the owner’s own first message, used as written', function () {
    [$owner, $shop, $connection] = shopWithAssistant();
    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'ai_intro' => 'სალამი! ნინოს ბუტიკის ბოტი ვარ. ოპერატორთან დასაკავშირებლად დაწერეთ „ოპერატორი“.'])->assertSessionHasNoErrors();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect(sentToBuyer()[0])
        ->toStartWith('სალამი! ნინოს ბუტიკის ბოტი ვარ.')
        ->not->toContain('ავტომატური ასისტენტი')
        ->and(substr_count(sentToBuyer()[0], 'ოპერატორი'))->toBe(1);
});

it('adds how to reach a person when the owner’s message does not say it', function () {
    [$owner, $shop, $connection] = shopWithAssistant();
    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'ai_intro' => 'სალამი, მადლობა რომ მოგვწერეთ!'])->assertSessionHasNoErrors();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect(sentToBuyer()[0])->toStartWith("სალამი, მადლობა რომ მოგვწერეთ!\nადამიანთან სასაუბროდ ნებისმიერ დროს მომწერეთ „ოპერატორი“.");
});

it('has no first message when the owner clears theirs', function () {
    [$owner, $shop] = shopWithAssistant();
    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'ai_intro' => 'სალამი!']);

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'ai_intro' => '   '])->assertSessionHasNoErrors();

    expect($shop->fresh()->assistantIntro())->toBeNull();
    $this->actingAs($owner)->get('/settings/shop')->assertInertia(fn (Assert $page) => $page
        ->where('details.aiIntro', null)
        ->missing('aiIntroDefault'));
});

it('answers straight away without introducing itself when the owner emptied the first message on purpose', function () {
    [$owner, $shop, $connection] = shopWithAssistant();
    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'ai_intro' => '', 'ai_intro_off' => true])->assertSessionHasNoErrors();

    expect($shop->fresh()->assistantIntroIsOff())->toBeTrue()->and($shop->fresh()->assistantIntro())->toBeNull();
    $this->actingAs($owner)->get('/settings/shop')->assertInertia(fn (Assert $page) => $page->where('details.aiIntroOff', true));

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect(sentToBuyer()[0])->not->toContain('ავტომატური ასისტენტი')->not->toContain('„ოპერატორი“');

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'ai_intro' => '', 'ai_intro_off' => false])->assertSessionHasNoErrors();

    expect($shop->fresh()->assistantIntroIsOff())->toBeFalse();
});

it('lets only the owner change the first message, and keeps it short', function () {
    [$owner, $shop] = shopWithAssistant();

    $this->actingAs(staffOf($shop))->put('/settings/shop', ['name' => $shop->name, 'ai_intro' => 'სალამი'])->assertForbidden();
    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'ai_intro' => str_repeat('ა', 601)])->assertSessionHasErrors('ai_intro');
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

    // The fourth message is the buyer writing after the handover: one holding line, no new answer.
    $sent = sentToBuyer();
    expect($sent)->toHaveCount(4)
        ->and($sent[2])->toBe('ჩატი ჩვენს გუნდს გადავეცი, მალე ადამიანი გიპასუხებთ.')
        ->and($sent[3])->toBe('თქვენი შეტყობინება ჩვენს გუნდს აქვს, მალე გიპასუხებთ.')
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

it('sends new chats to the owner once the shop used up its AI replies for the month', function () {
    config(['businessos.plans.start.ai_replies' => 2]);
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

it('stops mid-chat once the replies run out, telling the buyer a person will answer', function () {
    config(['businessos.plans.start.ai_replies' => 1]);
    metaGivesEachReplyAnId();
    [, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    buyerWrites($connection, 'შავი საღამოს კაბა M ზომა გაქვთ?');

    expect(sentToBuyer())->toHaveCount(2)
        ->and(collect(sentToBuyer())->last())->toBe(__('I have passed the chat to our team, a person will answer you soon.', [], 'ka'))
        ->and(inShop($shop, fn () => ChatConversation::sole()->handoff_reason))->toBe(HandoffReason::AllowanceUsed)
        // The note is the app's own: it is not counted.
        ->and(inShop($shop, fn () => AssistantReply::query()->count()))->toBe(1);
});

it('counts every reply the assistant sends as one AI reply', function () {
    config(['businessos.plans.start.ai_replies' => 500]);
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect(sentToBuyer())->toHaveCount(1);
    $this->actingAs($owner)->get('/settings/ai')->assertInertia(fn (Assert $page) => $page->where('aiUsage.used', 1));

    buyerWrites($connection, 'შავი საღამოს კაბა M ზომა გაქვთ?');

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect(inShop($shop, fn () => AssistantReply::query()->where('chat_conversation_id', $chat->id)->where('from_credit', false)->count()))->toBe(2);
});

it('does not count the app’s own handover messages', function () {
    config(['businessos.assistant.max_replies_per_session' => 1]);
    metaGivesEachReplyAnId();
    [, $shop, $connection] = shopWithAssistant();

    // A reply, then the reply limit's note; and a buyer asking for a person, who only hears the handover line.
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-1');
    buyerWrites($connection, 'შავი საღამოს კაბა M ზომა გაქვთ?', 'buyer-1');
    buyerWrites($connection, 'ოპერატორი', 'buyer-2');

    expect(sentToBuyer())->toHaveCount(3)
        ->and(inShop($shop, fn () => AssistantReply::query()->count()))->toBe(1);
});

it('starts the AI replies again on the 1st of the month', function () {
    $this->travelTo(now()->setDate(2026, 11, 28));
    config(['businessos.plans.start.ai_replies' => 1]);
    metaGivesEachReplyAnId();
    [, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-1');
    $this->travelTo(now()->setDate(2026, 12, 1)->setTime(9, 0));
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-2');

    expect(sentToBuyer())->toHaveCount(2)
        ->and(inShop($shop, fn () => ChatConversation::query()->where('external_thread_id', 'buyer-2')->sole()->handoff_reason))->toBeNull();
});

it('tells the owner at 80% of the month’s AI replies and when they are used up', function () {
    config(['businessos.plans.start.ai_replies' => 5]);
    metaGivesEachReplyAnId();
    [$owner, , $connection] = shopWithAssistant();

    foreach (range(1, 6) as $buyer) {
        buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', "buyer-{$buyer}");
    }

    $sent = Notification::sent($owner, AssistantAllowanceNotification::class)
        ->map(fn (AssistantAllowanceNotification $notification): array => app(NotificationPresenter::class)->present('n', $notification->toArray($owner), null, now()))
        ->values();

    expect($sent)->toHaveCount(2)
        ->and($sent[0]['title'])->toBe('4 of 5 AI replies used this month')
        ->and($sent[0]['body'])->toBe('When they run out, your team answers until '.now()->addMonthNoOverflow()->startOfMonth()->translatedFormat('j F').'. Business gives 12 000 AI replies a month for 299 ₾.')
        ->and($sent[1]['title'])->toBe('AI replies for this month are used up')
        ->and($sent[1]['body'])->toEndWith('Business gives 12 000 AI replies a month for 299 ₾.')
        ->and($sent[1]['url'])->toBe(route('settings.ai'));
});

it('shows the owner how many AI replies are used this month', function () {
    config(['businessos.plans.start.ai_replies' => 500]);
    metaGivesEachReplyAnId();
    [$owner, , $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-1');
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-2');

    $this->actingAs($owner)->get('/settings/ai')->assertInertia(fn (Assert $page) => $page
        ->where('aiUsage.used', 2)
        ->where('aiUsage.allowance', 500)
        ->where('aiUsage.resetsOn', now()->addMonthNoOverflow()->startOfMonth()->translatedFormat('j F')));
});

it('uses the extra replies only after the month’s replies run out, and keeps them across months', function () {
    config(['businessos.plans.start.ai_replies' => 1]);
    metaGivesEachReplyAnId();
    [, $shop, $connection] = shopWithAssistant();
    $shop->update(['settings' => [...$shop->settings, 'ai_reply_credits' => 2]]);

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-1');

    // The plan paid for the first one: the extra replies are untouched.
    expect($shop->fresh()->aiReplyCredits())->toBe(2);

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-2');

    expect($shop->fresh()->aiReplyCredits())->toBe(1)
        ->and(inShop($shop, fn () => AssistantReply::query()->where('from_credit', true)->count()))->toBe(1)
        ->and(inShop($shop, fn () => ChatConversation::query()->where('external_thread_id', 'buyer-2')->sole()->handoff_reason))->toBeNull();

    // Next month the plan's reply is back first; the one extra reply left is still there.
    $this->travel(1)->months();
    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', 'buyer-3');

    expect($shop->fresh()->aiReplyCredits())->toBe(1);
});

it('hands chats to the owner only once both the month’s and the extra replies are used up', function () {
    config(['businessos.plans.start.ai_replies' => 1]);
    metaGivesEachReplyAnId();
    [$owner, $shop, $connection] = shopWithAssistant();
    $shop->update(['settings' => [...$shop->settings, 'ai_reply_credits' => 1]]);

    foreach (range(1, 3) as $buyer) {
        buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?', "buyer-{$buyer}");
    }

    expect(sentToBuyer())->toHaveCount(2)
        ->and($shop->fresh()->aiReplyCredits())->toBe(0)
        ->and(inShop($shop, fn () => ChatConversation::query()->where('external_thread_id', 'buyer-3')->sole()->handoff_reason))->toBe(HandoffReason::AllowanceUsed);

    $titles = Notification::sent($owner, AssistantAllowanceNotification::class)
        ->map(fn (AssistantAllowanceNotification $notification): array => app(NotificationPresenter::class)->present('n', $notification->toArray($owner), null, now()))
        ->values();

    // The month's reply ran out while extra replies were left, then the extra replies ran out.
    expect($titles->pluck('title')->all())->toBe(['AI replies for this month are used up', 'Extra AI replies are used up'])
        ->and($titles[0]['body'])->toBe('The assistant now uses your extra replies: 1 left.');
});

it('counts a reply made after the last one was taken against the plan, never below zero extra replies', function () {
    config(['businessos.plans.start.ai_replies' => 1]);
    [, $shop] = shopWithAssistant();

    inShop($shop, function () use ($shop): void {
        $chat = ChatConversation::factory()->create(['shop_id' => $shop->id]);
        app(AssistantAllowance::class)->record($chat, $shop);
        app(AssistantAllowance::class)->record($chat, $shop);
    });

    expect(inShop($shop, fn () => app(AssistantAllowance::class)->used($shop->fresh())))->toBe(2)
        ->and($shop->fresh()->aiReplyCredits())->toBe(0)
        ->and(inShop($shop, fn () => AssistantReply::query()->where('from_credit', true)->count()))->toBe(0);
});

it('counts an “AI suggestion” as one AI reply', function () {
    config(['businessos.plans.start.ai_replies' => 1]);
    [$owner, $shop, $connection] = shopWithAssistant(enabled: false);

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());

    $this->actingAs($owner)->postJson("/inbox/{$chat->id}/suggest")->assertOk();

    expect(inShop($shop, fn () => AssistantReply::query()->where('chat_conversation_id', $chat->id)->count()))->toBe(1);

    // That was the month's only reply.
    $this->actingAs($owner)->postJson("/inbox/{$chat->id}/suggest")->assertForbidden()->assertJsonPath('blocked', 'used_up');
});

/*
| Guards: long AI chats are flagged, buyers can be blocked from AI replies, and the assistant never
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

    // No new answer, only the holding line.
    expect(sentToBuyer())->toHaveCount($handOffNotes + 1)
        ->and(collect(sentToBuyer())->last())->toBe('თქვენი შეტყობინება ჩვენს გუნდს აქვს, მალე გიპასუხებთ.')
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

it('pauses AI reply suggestions once the month’s AI replies are used up', function () {
    config(['businessos.plans.start.ai_replies' => 0]);
    [$owner, $shop, $connection] = shopWithAssistant(enabled: false);

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');
    $chat = inShop($shop, fn () => ChatConversation::sole());

    $this->actingAs($owner)->get("/inbox/{$chat->id}")->assertInertia(fn (Assert $page) => $page->where('aiDrafts', ['allowed' => false, 'reason' => 'used_up']));
    $this->actingAs($owner)->postJson("/inbox/{$chat->id}/suggest")->assertForbidden()->assertJsonPath('blocked', 'used_up');

    // Extra replies bring the suggestions back.
    $shop->update(['settings' => [...$shop->fresh()->settings, 'ai_reply_credits' => 10]]);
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

it('starts with one short line until the owner writes their own first message', function () {
    [, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'შავი საღამოს კაბა რა ღირს?');

    expect($shop->fresh()->assistantIntro())->toBeNull()
        ->and(sentToBuyer()[0])->toStartWith("გწერთ „{$shop->name}“-ის ავტომოპასუხე.")->toContain('120')->not->toContain('ოპერატორი');
});

/**
 * The assistant always makes this decision, whatever the buyer writes.
 */
function assistantDecides(AssistantDecision $decision): void
{
    app()->instance(ChatAssistant::class, new class($decision) implements ChatAssistant
    {
        public function __construct(private AssistantDecision $decision) {}

        public function decide(ChatConversation $conversation): AssistantDecision
        {
            return $this->decision;
        }
    });
}

it('speaks Russian in its fixed lines to a buyer writing Cyrillic', function () {
    [, $shop, $connection] = shopWithAssistant();
    assistantDecides(AssistantDecision::handOff(HandoffReason::Requested, 'Цена платья 120 лари.'));

    buyerWrites($connection, 'Позовите оператора, сколько стоит платье?');

    $sent = sentToBuyer();
    expect($sent)->toHaveCount(1)
        ->and($sent[0])->toContain('автоответчик')->toContain('Конечно! Я передал(а) чат')
        ->and($sent[0])->not->toContain('This is the autoresponder')->not->toContain('Of course');
});

it('translates the order confirmation tail and the other handover notes to Russian', function () {
    expect(__(HandoffReason::OrderReady->buyerMessage(), [], 'ru'))->toBe('Спасибо! Кто-то из нашей команды скоро подтвердит ваш заказ.')
        ->and(__(HandoffReason::Unsure->buyerMessage(), [], 'ru'))->not->toContain('Let me pass')
        ->and(__(HandoffReason::Return->buyerMessage(), [], 'ru'))->not->toContain('I am sorry')
        ->and(__(HandoffReason::TooManyMessages->buyerMessage(), [], 'ru'))->not->toContain('I have passed');

    foreach (['You are booked: :service with :doctor, :date at :time.', 'Your visit is moved: :service with :doctor, :date at :time.', 'Your visit is cancelled: :service, :date at :time.', 'Address: :address.'] as $key) {
        expect(__($key, [], 'ru'))->not->toBe($key)->and(__($key, [], 'ka'))->not->toBe($key);
    }
});

it('keeps Georgian script lines for Georgian typed in Latin letters', function () {
    [, $shop, $connection] = shopWithAssistant();
    assistantDecides(AssistantDecision::answer('კაბა 120 ლარი ღირს.'));

    buyerWrites($connection, 'ra girs kaba?');

    expect(sentToBuyer()[0])->toStartWith("გწერთ „{$shop->name}“-ის ავტომოპასუხე.");
});

it('adds no handover note to a normal answer and keeps answering afterwards', function () {
    [, $shop, $connection] = shopWithAssistant();
    assistantDecides(AssistantDecision::answer('კაბა 120 ლარი ღირს.'));

    buyerWrites($connection, 'რა ღირს?');
    buyerWrites($connection, 'და მიწოდება?');

    expect(sentToBuyer())->toHaveCount(2)
        ->and(sentToBuyer()[0])->not->toContain('გუნდს')
        ->and(inShop($shop, fn () => ChatConversation::sole()->handoff_reason))->toBeNull();
});

it('does not hand over when the assistant says "asked for a person" and the buyer never did', function () {
    [, $shop, $connection] = shopWithAssistant();
    assistantDecides(AssistantDecision::handOff(HandoffReason::Requested, 'გადახდა შესაძლებელია ბარათით.'));

    buyerWrites($connection, 'როგორ შემიძლია გადახდა?');

    expect(sentToBuyer())->toHaveCount(1)
        ->and(sentToBuyer()[0])->not->toContain('ჩატი ჩვენს გუნდს')
        ->and(inShop($shop, fn () => ChatConversation::sole()))->handoff_reason->toBeNull()->handler->toBe(ChatConversation::HANDLER_AI);
});

it('sends one closing line when the answer already hands the chat over', function () {
    [, $shop, $connection] = shopWithAssistant();
    assistantDecides(AssistantDecision::handOff(HandoffReason::Return, 'დაბრუნება 14 დღეშია შესაძლებელი. ჩატს ჩვენს გუნდს გადავცემ.'));

    buyerWrites($connection, 'მინდა დაბრუნება');

    $sent = sentToBuyer();
    expect($sent)->toHaveCount(1)
        ->and(substr_count($sent[0], 'გუნდ'))->toBe(1);
});

it('does not hand over for an emoji-only message', function () {
    [, $shop, $connection] = shopWithAssistant();
    assistantDecides(AssistantDecision::handOff(HandoffReason::Unsure));

    buyerWrites($connection, '👍');

    expect(sentToBuyer())->toBe([])
        ->and(inShop($shop, fn () => ChatConversation::sole()->handoff_reason))->toBeNull();
});

it('tells a buyer who writes after a handover that the team will reply, once per half hour', function () {
    [, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'Позовите оператора');
    expect(sentToBuyer())->toHaveCount(1);

    buyerWrites($connection, 'Алло?');
    $sent = sentToBuyer();
    expect($sent)->toHaveCount(2)->and($sent[1])->toBe('Ваше сообщение у нашей команды, скоро вам ответят.');

    buyerWrites($connection, 'Вы тут?');
    expect(sentToBuyer())->toHaveCount(2);

    $this->travel(31)->minutes();
    buyerWrites($connection, 'Вы тут?');
    expect(sentToBuyer())->toHaveCount(3);

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($chat->handler)->toBe(ChatConversation::HANDLER_PERSON)->and($chat->ai_replies)->toBe(1);
});

it('holds in Georgian and stays silent once the team has answered', function () {
    [, $shop, $connection] = shopWithAssistant();

    buyerWrites($connection, 'ოპერატორთან მინდა დალაპარაკება');
    buyerWrites($connection, 'ჰალო?');
    expect(sentToBuyer()[1])->toBe('თქვენი შეტყობინება ჩვენს გუნდს აქვს, მალე გიპასუხებთ.');

    inShop($shop, function (): void {
        $chat = ChatConversation::sole();
        $chat->messages = [...$chat->messages, ['mid' => 'm_team', 'text' => 'გამარჯობა, გიპასუხებთ', 'fromShop' => true, 'at' => now()->toIso8601String()]];
        $chat->save();
    });
    $this->travel(40)->minutes();
    buyerWrites($connection, 'გმადლობთ');

    expect(sentToBuyer())->toHaveCount(2);
});
