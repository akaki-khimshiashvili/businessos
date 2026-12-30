<?php

use App\Enums\ChatIntent;
use App\Enums\OrderStatus;
use App\Jobs\AnswerChatAutomatically;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\StockRequest;
use App\Notifications\BackInStockNotification;
use App\Services\Assistant\AssistantDecision;
use App\Services\Assistant\ChatAssistant;
use App\Services\Catalog\StockRequests;
use App\Services\Chat\UnfinishedOrderNudger;
use App\Services\Notifications\NotificationPresenter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
| When a sold-out size is back, the AI assistant tells the buyers who asked for it (where Meta allows), and the team
| sends the rest with one tap or calls them. Never at night.
*/

beforeEach(function () {
    // Midday in Tbilisi: messages may go out.
    Carbon::setTestNow('2026-12-03 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * A dress whose M is sold out.
 *
 * @return array{0: Product, 1: ProductVariant}
 */
function soldOutDress(Shop $shop): array
{
    return inShop($shop, function () use ($shop) {
        $dress = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი საღამოს კაბა']);
        $m = ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $dress->id, 'size' => 'M', 'color' => null, 'stock_qty' => 0]);

        return [$dress, $m];
    });
}

/**
 * An Instagram chat (demo connection, so nothing goes to Meta) where the buyer asked for the dress in M.
 *
 * @param  array<string, mixed>  $overrides
 */
function chatAskingFor(Shop $shop, Product $dress, int $hoursAgo = 3, array $overrides = [], string $buyerText = 'M ზომა გაქვთ?'): ChatConversation
{
    return inShop($shop, function () use ($shop, $dress, $hoursAgo, $overrides, $buyerText) {
        $connection = ChannelConnection::factory()->demo()->create(['shop_id' => $shop->id]);
        $at = now()->subHours($hoursAgo);

        return ChatConversation::factory()->intent(ChatIntent::Order)->create([
            'shop_id' => $shop->id,
            'channel_connection_id' => $connection->id,
            'external_thread_id' => 'igsid-'.fake()->unique()->numberBetween(1, 99999),
            'last_buyer_message_at' => $at,
            'messages' => [['author' => 'nino', 'fromShop' => false, 'text' => $buyerText, 'time' => null, 'at' => $at->toIso8601String()]],
            'extracted' => ['phone' => '+995592159966', 'city' => null, 'address' => null, 'items' => [['productId' => $dress->id, 'name' => $dress->name, 'size' => 'M', 'color' => null, 'quantity' => 1]]],
            ...$overrides,
        ]);
    });
}

function shopTellingBuyers(): array
{
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['ai_replies' => true]]);

    return [$owner, $shop];
}

/**
 * @return Collection<int, array<string, mixed>>
 */
function backInStockMessages(ChatConversation $chat): Collection
{
    return collect($chat->fresh()->messages)->where('assistantTag', StockRequests::TAG)->values();
}

function restock(Shop $shop, ProductVariant $variant, int $qty = 5): void
{
    inShop($shop, fn () => $variant->update(['stock_qty' => $qty]));
}

it('messages the waiting buyer as soon as the size is back, asking if they want to order it', function () {
    Notification::fake();
    [$owner, $shop] = shopTellingBuyers();
    [$dress, $m] = soldOutDress($shop);
    $chat = chatAskingFor($shop, $dress);
    $cyrillic = chatAskingFor($shop, $dress, buyerText: 'Есть размер M?');

    restock($shop, $m);

    $sent = backInStockMessages($chat);
    expect($sent)->toHaveCount(1)
        ->and($sent->first())->toMatchArray(['fromShop' => true, 'byAssistant' => true])
        ->and($sent->first()['text'])->toBe('კარგი ამბავი! შავი საღამოს კაბა (M) ისევ მარაგშია 🎉 გსურთ შეკვეთა? მოგვწერეთ და აქვე გავაფორმებთ შეკვეთას.')
        ->and(backInStockMessages($cyrillic)->first()['text'])->toStartWith('Good news! შავი საღამოს კაბა (M) is back in stock')
        ->and($chat->fresh()->isAnsweredByAi())->toBeTrue()
        ->and(inShop($shop, fn () => StockRequest::query()->whereNotNull('told_at')->whereNull('told_by')->count()))->toBe(2);

    Notification::assertSentTo($owner, BackInStockNotification::class, function (BackInStockNotification $notification) use ($owner): bool {
        return app(NotificationPresenter::class)->present('n1', $notification->toArray($owner), null, Carbon::now())['body']
            === 'The AI assistant told all 2 buyers who asked for it.';
    });

    // Sold out and back again with nobody new asking: nobody is messaged twice.
    restock($shop, $m, 0);
    restock($shop, $m, 2);
    expect(backInStockMessages($chat))->toHaveCount(1);
});

it('leaves buyers to the team when Meta or the shop does not allow the assistant to write', function () {
    Notification::fake();
    [$owner, $shop] = shopTellingBuyers();
    [$dress, $m] = soldOutDress($shop);
    $windowClosed = chatAskingFor($shop, $dress, hoursAgo: 30);
    $withAPerson = chatAskingFor($shop, $dress, overrides: ['handler' => ChatConversation::HANDLER_PERSON]);
    $blocked = chatAskingFor($shop, $dress, overrides: ['ai_blocked_at' => now()]);
    $open = chatAskingFor($shop, $dress);

    restock($shop, $m);

    expect(backInStockMessages($windowClosed))->toBeEmpty()
        ->and(backInStockMessages($withAPerson))->toBeEmpty()
        ->and(backInStockMessages($blocked))->toBeEmpty()
        ->and(backInStockMessages($open))->toHaveCount(1);

    Notification::assertSentTo($owner, BackInStockNotification::class, function (BackInStockNotification $notification) use ($owner): bool {
        return app(NotificationPresenter::class)->present('n1', $notification->toArray($owner), null, Carbon::now())['body']
            === 'The AI assistant told 1 buyer. 3 still need a message from you.';
    });
});

it('writes to a buyer it missed once the assistant may, but not after the team has written', function () {
    Notification::fake();
    [$owner, $shop] = ownerWithShop();
    [$dress, $m] = soldOutDress($shop);
    $missed = chatAskingFor($shop, $dress);
    $answered = chatAskingFor($shop, $dress);
    restock($shop, $m);
    $answered->update(['messages' => [...$answered->messages, ['author' => 'shop', 'fromShop' => true, 'text' => 'გვაქვს!', 'time' => null, 'at' => now()->toIso8601String()]]]);
    Carbon::setTestNow(now()->addHours(2));

    $this->actingAs($owner)->get('/customers/waiting?show=back')->assertInertia(fn (Assert $page) => $page
        ->where('groups.0.waiting', fn (Collection $rows) => $rows->pluck('status')->unique()->all() === ['send']));

    $shop->update(['settings' => ['ai_replies' => true]]);
    $this->actingAs($owner)->get('/customers/waiting?show=back')->assertInertia(fn (Assert $page) => $page
        ->where('groups.0.waiting', fn (Collection $rows) => $rows->pluck('status')->unique()->all() === ['queued']));

    $this->artisan('stock:tell-waiting')->assertSuccessful();
    $this->artisan('stock:tell-waiting')->assertSuccessful();

    expect(backInStockMessages($missed))->toHaveCount(1)
        ->and(backInStockMessages($answered))->toBeEmpty();
    // The team heard once, when it came back.
    Notification::assertSentToTimes($owner, BackInStockNotification::class, 1);

    $this->actingAs($owner)->get('/customers/waiting?show=back')->assertInertia(fn (Assert $page) => $page
        ->where('groups.0.waiting', fn (Collection $rows) => $rows->where('toldByAssistant', true)->count() === 1));
});

it('does not message anyone while the assistant is off, or when the product is hidden', function () {
    Notification::fake();
    [$owner, $shop] = ownerWithShop();
    [$dress, $m] = soldOutDress($shop);
    $chat = chatAskingFor($shop, $dress);

    restock($shop, $m);

    expect(backInStockMessages($chat))->toBeEmpty();
    Notification::assertSentTo($owner, BackInStockNotification::class, fn (BackInStockNotification $notification): bool => $notification->toArray($owner)['told'] === 0);

    [, $other] = shopTellingBuyers();
    [$hidden, $hiddenM] = soldOutDress($other);
    $hiddenChat = chatAskingFor($other, $hidden);
    inShop($other, fn () => $hidden->update(['is_active' => false]));
    restock($other, $hiddenM);
    expect(backInStockMessages($hiddenChat))->toBeEmpty();
});

it('skips a buyer who ordered the size anyway since asking', function () {
    Notification::fake();
    [, $shop] = shopTellingBuyers();
    [$dress, $m] = soldOutDress($shop);
    $customer = inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id]));
    $chat = chatAskingFor($shop, $dress, overrides: ['customer_id' => $customer->id]);

    inShop($shop, function () use ($shop, $customer, $m) {
        $order = Order::factory()->create(['shop_id' => $shop->id, 'customer_id' => $customer->id, 'status' => OrderStatus::Confirmed, 'created_at' => now()->addMinute()]);
        OrderItem::factory()->create(['shop_id' => $shop->id, 'order_id' => $order->id, 'variant_id' => $m->id]);
    });

    restock($shop, $m);

    expect(backInStockMessages($chat))->toBeEmpty();
    Notification::assertNothingSent();
});

it('shows the team who was told, who they can still message, and who they must call', function () {
    Notification::fake();
    [$owner, $shop] = shopTellingBuyers();
    [$dress, $m] = soldOutDress($shop);
    chatAskingFor($shop, $dress);
    $person = chatAskingFor($shop, $dress, hoursAgo: 48);
    chatAskingFor($shop, $dress, hoursAgo: 24 * 10);
    $stillOut = soldOutDress($shop);
    chatAskingFor($shop, $stillOut[0]);

    restock($shop, $m);

    $this->actingAs($owner)->get("/products/{$dress->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->has('waiting', 3)
        ->where('waiting', fn (Collection $rows) => $rows->pluck('status')->sort()->values()->all() === ['call', 'send', 'told'])
        ->where('waiting', fn (Collection $rows) => $rows->firstWhere('status', 'told')['toldBy'] === 'AI assistant')
        ->where('waiting', fn (Collection $rows) => $rows->firstWhere('status', 'call')['phone'] === '+995592159966'));

    $this->actingAs($owner)->get("/products/{$stillOut[0]->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->where('waiting.0.status', 'waiting'));

    // One tap sends the same message as a person (Meta's human agent reply); the chat is then the team's.
    $request = inShop($shop, fn () => StockRequest::query()->where('chat_conversation_id', $person->id)->sole());
    $this->actingAs($owner)->post("/stock-requests/{$request->id}/tell")->assertRedirect();

    $last = collect($person->fresh()->messages)->last();
    expect($last['text'])->toContain('შავი საღამოს კაბა (M) ისევ მარაგშია')
        ->and($last['sentBy'])->toBe($owner->name)
        ->and($request->fresh())->told_at->not->toBeNull()->told_by->toBe($owner->id)
        ->and($person->fresh()->handler)->toBe(ChatConversation::HANDLER_PERSON);

    // Sending again does nothing; too late for the last buyer; strangers cannot.
    $this->actingAs($owner)->post("/stock-requests/{$request->id}/tell");
    expect(collect($person->fresh()->messages)->where('text', $last['text']))->toHaveCount(1);

    $late = inShop($shop, fn () => StockRequest::query()->whereNull('told_at')->where('product_id', $dress->id)->sole());
    $this->actingAs($owner)->post("/stock-requests/{$late->id}/tell")->assertRedirect();
    expect($late->fresh()->told_at)->toBeNull();

    [$stranger] = ownerWithShop();
    $this->actingAs($stranger)->post("/stock-requests/{$late->id}/tell")->assertNotFound();
});

it('asks the buyer once whether they want a reminder, and reads their answer', function () {
    [, $shop] = shopTellingBuyers();
    [$dress, $m] = soldOutDress($shop);
    $chat = chatAskingFor($shop, $dress, buyerText: 'M ზომა მინდა');
    app()->instance(ChatAssistant::class, new class implements ChatAssistant
    {
        public function decide(ChatConversation $conversation): AssistantDecision
        {
            return AssistantDecision::answer('M ზომა ამჟამად გაყიდულია, L გვაქვს.');
        }
    });

    AnswerChatAutomatically::dispatchSync($chat->id);

    $reply = collect($chat->fresh()->messages)->last();
    expect($reply['text'])->toEndWith('გსურთ, შეგახსენოთ, როცა შავი საღამოს კაბა (M) ისევ მარაგში გვექნება? მოგვწერეთ „კი“ და დაგვიტოვეთ ტელეფონის ნომერი, რომ დაგიკავშირდეთ.')
        ->and($reply['text'])->toContain('M ზომა ამჟამად გაყიდულია, L გვაქვს.')
        ->and(inShop($shop, fn () => StockRequest::sole())->offered_at)->not->toBeNull();

    // The buyer answers: "yes" with a phone number. Asked only once.
    $say = function (ChatConversation $chat, string $text): void {
        $at = now()->addMinutes(2)->toIso8601String();
        $chat->refresh()->update(['messages' => [...$chat->messages, ['author' => 'nino', 'fromShop' => false, 'text' => $text, 'time' => null, 'at' => $at]], 'last_buyer_message_at' => now()]);
    };
    $say($chat, 'კი, 599 12 34 56');
    expect(inShop($shop, fn () => StockRequest::sole())->wants_reminder)->toBeTrue();

    AnswerChatAutomatically::dispatchSync($chat->id);
    expect(collect($chat->fresh()->messages)->last()['text'])->not->toContain('შეგახსენოთ');

    // Another buyer says no; one more just asks something else.
    $no = chatAskingFor($shop, $dress);
    $other = chatAskingFor($shop, $dress);
    inShop($shop, fn () => StockRequest::query()->whereIn('chat_conversation_id', [$no->id, $other->id])->update(['offered_at' => now()]));
    $say($no, 'არა, მადლობა');
    $say($other, 'მიწოდება რა ღირს?');

    $answers = inShop($shop, fn () => StockRequest::query()->pluck('wants_reminder', 'chat_conversation_id'));
    expect($answers[$no->id])->toBeFalse()->and($answers[$other->id])->toBeNull();

    // When it is back, the buyer who said no is left alone.
    Notification::fake();
    restock($shop, $m);
    expect(backInStockMessages($no))->toBeEmpty();
});

it('never messages buyers at night: what comes back late is told in the morning', function () {
    Notification::fake();
    [$owner, $shop] = shopTellingBuyers();
    [$dress, $m] = soldOutDress($shop);
    Carbon::setTestNow('2026-12-03 23:30:00');
    $chat = chatAskingFor($shop, $dress, hoursAgo: 1);

    restock($shop, $m);
    $this->artisan('stock:tell-waiting')->assertSuccessful();

    expect(backInStockMessages($chat))->toBeEmpty();
    Notification::assertNothingSent();

    Carbon::setTestNow('2026-12-04 10:05:00');
    $this->artisan('stock:tell-waiting')->assertSuccessful();
    $this->artisan('stock:tell-waiting')->assertSuccessful();

    expect(backInStockMessages($chat))->toHaveCount(1);
    Notification::assertSentToTimes($owner, BackInStockNotification::class, 1);
});

it('keeps the order reminder for the daytime too', function () {
    [, $shop] = shopTellingBuyers();
    Carbon::setTestNow('2026-12-03 22:00:00');
    [$dress, $m] = soldOutDress($shop);
    inShop($shop, fn () => $m->update(['stock_qty' => 2]));
    $chat = chatAskingFor($shop, $dress, hoursAgo: 4, overrides: ['messages' => [
        ['author' => 'nino', 'fromShop' => false, 'text' => 'კაბა მინდა', 'time' => null, 'at' => now()->subHours(4)->toIso8601String()],
        ['author' => 'shop', 'fromShop' => true, 'text' => 'ტელეფონი?', 'time' => null, 'byAssistant' => true, 'at' => now()->subHours(4)->addMinute()->toIso8601String()],
    ]]);

    expect(inShop($shop, fn () => app(UnfinishedOrderNudger::class)->nudge($shop)))->toBe(0);

    Carbon::setTestNow('2026-12-04 10:00:00');
    // Nothing to remind about once an order was saved for this chat.
    $order = inShop($shop, fn () => Order::factory()->create(['shop_id' => $shop->id, 'chat_conversation_id' => $chat->id]));
    expect(inShop($shop, fn () => app(UnfinishedOrderNudger::class)->nudge($shop)))->toBe(0);
    inShop($shop, fn () => $order->delete());

    expect(inShop($shop, fn () => app(UnfinishedOrderNudger::class)->nudge($shop)))->toBe(1)
        ->and(collect($chat->fresh()->messages)->last()['assistantTag'])->toBe(UnfinishedOrderNudger::TAG);
});

it('lists everyone waiting for a restock, by product, for the owner', function () {
    Notification::fake();
    [$owner, $shop] = shopTellingBuyers();
    [$dress, $m] = soldOutDress($shop);
    [$coat] = soldOutDress($shop);
    $coat->update(['name' => 'Coat']);
    chatAskingFor($shop, $dress, hoursAgo: 48);
    chatAskingFor($shop, $coat);
    restock($shop, $m);

    $this->actingAs($owner)->get('/products')->assertInertia(fn (Assert $page) => $page->where('waitingCount', 2));

    $this->actingAs($owner)->get('/customers/waiting')->assertInertia(fn (Assert $page) => $page
        ->component('Customers/Waiting')
        ->where('counts', ['all' => 2, 'soldout' => 1, 'back' => 1])
        ->has('groups', 2));

    $this->actingAs($owner)->get('/customers/waiting?show=back')->assertInertia(fn (Assert $page) => $page
        ->where('filter', 'back')
        ->has('groups', 1)
        ->where('groups.0.name', 'შავი საღამოს კაბა')
        ->where('groups.0.waiting.0.status', 'send')
        ->where('groups.0.waiting.0.phone', '+995592159966'));

    $this->actingAs(staffOf($shop))->get('/customers/waiting')->assertOk();
});
