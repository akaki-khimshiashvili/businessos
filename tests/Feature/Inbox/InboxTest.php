<?php

use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use Carbon\CarbonInterface;
use Inertia\Testing\AssertableInertia as Assert;

const ORDER_CHAT = "მარიამ: შავი კაბა M ზომაში ავიღებ\nმარიამ: 599 12 34 56, თბილისი, პეკინის ქ. 24";

it('sorts a pasted chat and shows what it found with a reply to send', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    inShop($shop, function () use ($shop) {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი კაბა', 'sku' => null, 'sell_price' => 11900]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'size' => 'M', 'color' => null, 'stock_qty' => 2]);
    });

    $response = $this->actingAs($staff)->post('/inbox', ['channel' => 'whatsapp', 'transcript' => ORDER_CHAT]);

    $conversation = inShop($shop, fn () => ChatConversation::sole());
    $response->assertRedirect("/inbox/{$conversation->id}");

    expect($conversation)
        ->intent->toBe(ChatIntent::Order)
        ->status->toBe(ChatStatus::Open)
        ->analyzer->toBe('simulated')
        ->created_by->toBe($staff->id)
        ->shop_id->toBe($shop->id);

    $this->actingAs($staff)->get("/inbox/{$conversation->id}")->assertInertia(fn (Assert $page) => $page
        ->component('Inbox/Show')
        ->where('conversation.intent', 'order')
        ->where('conversation.phone', '+995 599 12 34 56')
        ->where('conversation.items.0.stock', 'in')
        ->where('conversation.total', 11900)
        ->where('conversation.missing', [])
        ->where('canDelete', false));

    // A reply is drafted only when asked for ("AI suggestion").
    $this->actingAs($staff)->postJson("/inbox/{$conversation->id}/suggest")
        ->assertOk()
        ->assertJsonPath('reply', fn (?string $reply) => $reply !== null && str_contains($reply, 'მარიამ') && str_contains($reply, '119 ₾'));
});

it('groups chats into orders, questions, returns and handled', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, function () use ($shop) {
        ChatConversation::factory()->intent(ChatIntent::Order)->count(2)->create(['shop_id' => $shop->id]);
        ChatConversation::factory()->intent(ChatIntent::Size)->create(['shop_id' => $shop->id]);
        ChatConversation::factory()->intent(ChatIntent::Price)->create(['shop_id' => $shop->id]);
        ChatConversation::factory()->intent(ChatIntent::Return)->create(['shop_id' => $shop->id]);
        ChatConversation::factory()->intent(ChatIntent::Size)->done()->create(['shop_id' => $shop->id]);
    });

    // Orders open first: they are money waiting.
    $this->actingAs($owner)->get('/inbox')->assertInertia(fn (Assert $page) => $page
        ->component('Inbox/Index')
        ->where('filters.section', 'orders')
        ->has('conversations.data', 2)
        ->where('conversations.data.0.missing', ['product', 'phone', 'address'])
        ->where('counts.orders', 2)
        ->where('counts.questions', 2)
        ->where('counts.returns', 1)
        ->where('counts.done', 1)
        ->where('counts.topics', ['price' => 1, 'size' => 1])
        ->where('openCount', 5)
        ->missing('samples'));

    // All question topics share one section. No reply is drafted for the cards: it is one press away in the chat.
    $this->actingAs($owner)->get('/inbox?section=questions')->assertInertia(fn (Assert $page) => $page
        ->has('conversations.data', 2)
        ->missing('conversations.data.0.reply'));
    $this->actingAs($owner)->get('/inbox?section=questions&topic=size')->assertInertia(fn (Assert $page) => $page
        ->has('conversations.data', 1)
        ->where('filters.topic', 'size'));

    $this->actingAs($owner)->get('/inbox?section=returns')->assertInertia(fn (Assert $page) => $page->has('conversations.data', 1));
    $this->actingAs($owner)->get('/inbox?section=done')->assertInertia(fn (Assert $page) => $page->has('conversations.data', 1));
});

it('shows chats finished today on the handled pile, with earlier periods a chip away', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, function () use ($shop) {
        $finished = fn (CarbonInterface $at) => ChatConversation::factory()->intent(ChatIntent::Price)->done()->create(['shop_id' => $shop->id])
            ->forceFill(['updated_at' => $at])->saveQuietly();

        $finished(now()->subMinutes(5));
        $finished(now()->subDay()->startOfDay()->addHours(10));
        $finished(now()->subDays(4));
        $finished(now()->subDays(20));
        $finished(now()->subDays(60));
    });

    $page = fn (string $query = '') => $this->actingAs($owner)->get('/inbox?section=done'.$query);

    $page()->assertInertia(fn (Assert $page) => $page
        ->where('filters.period', 'today')
        ->has('conversations.data', 1)
        ->where('periodCounts', ['today' => 1, 'yesterday' => 1, 'week' => 3, 'month' => 4, 'all' => 5]));

    $page('&period=yesterday')->assertInertia(fn (Assert $page) => $page->has('conversations.data', 1));
    $page('&period=week')->assertInertia(fn (Assert $page) => $page->has('conversations.data', 3));
    $page('&period=all')->assertInertia(fn (Assert $page) => $page->has('conversations.data', 5));

    // Other piles ignore the period.
    $this->actingAs($owner)->get('/inbox?section=questions')->assertInertia(fn (Assert $page) => $page
        ->where('filters.period', null)
        ->where('periodCounts', null));
});

it('searches every chat by name, phone or message, open ones first', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, function () use ($shop) {
        ChatConversation::factory()->intent(ChatIntent::Order)->done()->create([
            'shop_id' => $shop->id,
            'buyer_name' => 'მარიამ ლომიძე',
            'extracted' => ['phone' => '+995599123456', 'city' => null, 'address' => null, 'items' => []],
        ]);
        ChatConversation::factory()->intent(ChatIntent::Size)->create(['shop_id' => $shop->id, 'buyer_name' => 'მარიამ ბერიძე']);
        ChatConversation::factory()->intent(ChatIntent::Price)->create([
            'shop_id' => $shop->id,
            'buyer_name' => 'nino.b_92',
            'transcript' => 'nino.b_92: ტყავის ჩანთა რა ღირს?',
        ]);
    });

    $search = fn (string $q) => $this->actingAs($owner)->get('/inbox?q='.urlencode($q));

    // Across sections and statuses, with chats still waiting first.
    $search('მარიამ')->assertInertia(fn (Assert $page) => $page
        ->where('resultCount', 2)
        ->where('conversations.data.0.buyerName', 'მარიამ ბერიძე')
        ->where('conversations.data.1.status', 'done'));

    foreach (['599 12 34 56', '+995599123456', '123456'] as $phone) {
        $search($phone)->assertInertia(fn (Assert $page) => $page
            ->where('resultCount', 1)
            ->where('conversations.data.0.buyerName', 'მარიამ ლომიძე'));
    }

    $search('@nino.b')->assertInertia(fn (Assert $page) => $page->where('resultCount', 1));
    $search('ჩანთა')->assertInertia(fn (Assert $page) => $page->where('resultCount', 1));
    $search('არაფერი')->assertInertia(fn (Assert $page) => $page->where('resultCount', 0)->has('conversations.data', 0));

    // Without a search the sections behave as before.
    $this->actingAs($owner)->get('/inbox')->assertInertia(fn (Assert $page) => $page->where('resultCount', null));
});

it('opens the first section that has work in it', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => ChatConversation::factory()->intent(ChatIntent::Delivery)->create(['shop_id' => $shop->id]));

    $this->actingAs($owner)->get('/inbox')->assertInertia(fn (Assert $page) => $page
        ->where('filters.section', 'questions')
        ->has('conversations.data', 1));
});

it('lets the team re-sort a chat and mark it done', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $conversation = inShop($shop, fn () => ChatConversation::factory()->intent(ChatIntent::Price)->create(['shop_id' => $shop->id, 'tags' => ['stock']]));

    $this->actingAs($staff)->patch("/inbox/{$conversation->id}", ['intent' => 'stock'])->assertSessionHasNoErrors();
    $this->actingAs($staff)->patch("/inbox/{$conversation->id}", ['status' => 'done'])->assertSessionHasNoErrors();

    expect($conversation->fresh())
        ->intent->toBe(ChatIntent::Stock)
        ->tags->toBe([])
        ->confidence->toBe(100)
        ->status->toBe(ChatStatus::Done);
});

it('saves the buyer as a customer, or links the one with the same phone', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/inbox', ['channel' => 'instagram', 'transcript' => 'nino.b_92: ავიღებ, 555 11 12 22, ბათუმი, გორგასლის ქ. 5']);
    $first = inShop($shop, fn () => ChatConversation::sole());

    $this->actingAs($owner)->post("/inbox/{$first->id}/customer")->assertSessionHasNoErrors();

    $customer = inShop($shop, fn () => Customer::sole());
    expect($customer)
        ->name->toBe('nino.b_92')
        ->phone->toBe('+995555111222')
        ->instagram_handle->toBe('nino.b_92')
        ->city->toBe('ბათუმი')
        ->and($first->fresh()->customer_id)->toBe($customer->id);

    // A later chat from the same phone is linked to her right away.
    $this->actingAs($owner)->post('/inbox', ['channel' => 'whatsapp', 'transcript' => 'ნინო: კიდევ ერთს ავიღებ, 555 11 12 22']);
    expect(inShop($shop, fn () => ChatConversation::query()->latest('id')->first()->customer_id))->toBe($customer->id)
        ->and(inShop($shop, fn () => Customer::count()))->toBe(1);
});

it('keeps chats inside their shop', function () {
    [$owner] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    $foreign = inShop($otherShop, fn () => ChatConversation::factory()->create(['shop_id' => $otherShop->id]));

    $this->actingAs($owner)->get("/inbox/{$foreign->id}")->assertNotFound();
    $this->actingAs($owner)->patch("/inbox/{$foreign->id}", ['status' => 'done'])->assertNotFound();
    $this->actingAs($owner)->get('/inbox')->assertInertia(fn (Assert $page) => $page->has('conversations.data', 0));
});

it('lets only the owner delete a chat', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $conversation = inShop($shop, fn () => ChatConversation::factory()->create(['shop_id' => $shop->id]));

    $this->actingAs($staff)->delete("/inbox/{$conversation->id}")->assertForbidden();
    $this->actingAs($owner)->delete("/inbox/{$conversation->id}")->assertRedirect('/inbox');

    expect(inShop($shop, fn () => ChatConversation::count()))->toBe(0);
});

it('rejects an empty paste and unknown channels', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->post('/inbox', ['channel' => 'whatsapp', 'transcript' => ''])->assertSessionHasErrors('transcript');
    $this->actingAs($owner)->post('/inbox', ['channel' => 'telegram', 'transcript' => 'გამარჯობა'])->assertSessionHasErrors('channel');
});

it('shares how many chats of the current shop are still open on every page', function () {
    [$owner, $shop] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    inShop($shop, function () use ($shop) {
        ChatConversation::factory()->count(2)->create(['shop_id' => $shop->id]);
        ChatConversation::factory()->done()->create(['shop_id' => $shop->id]);
    });
    inShop($otherShop, fn () => ChatConversation::factory()->create(['shop_id' => $otherShop->id]));

    $this->actingAs($owner)->get('/orders')->assertInertia(fn (Assert $page) => $page->where('openChats', 2));
});

it('reminds the owner, not staff, that the assistant is off while the plan includes it', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);

    $this->actingAs($owner)->get('/inbox')->assertInertia(fn (Assert $page) => $page->where('assistantSwitchedOff', true));
    $this->actingAs($staff)->get('/inbox')->assertInertia(fn (Assert $page) => $page->where('assistantSwitchedOff', false));

    $this->actingAs($owner)->put('/settings/channels/assistant', ['enabled' => true])->assertRedirect();
    $this->get('/inbox')->assertInertia(fn (Assert $page) => $page->where('assistantSwitchedOff', false));
});
