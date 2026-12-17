<?php

use App\Enums\CustomerStage;
use App\Enums\OrderChannel;
use App\Models\ChatConversation;
use App\Models\Customer;
use Inertia\Testing\AssertableInertia as Assert;

it('keeps a buyer who only asked a question as a potential customer', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/inbox', ['channel' => 'facebook', 'transcript' => 'გიორგი კაპანაძე: ბათუმში თუ აგზავნით?']);

    $lead = inShop($shop, fn () => Customer::sole());
    expect($lead)
        ->name->toBe('გიორგი კაპანაძე')
        ->stage->toBe(CustomerStage::Lead)
        ->source_channel->toBe(OrderChannel::Facebook)
        ->city->toBe('ბათუმი')
        ->last_contacted_at->not->toBeNull()
        ->and(inShop($shop, fn () => ChatConversation::sole()->customer_id))->toBe($lead->id);
});

it('recognises the same person when they write again and fills in what was missing', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/inbox', ['channel' => 'facebook', 'transcript' => 'გიორგი კაპანაძე: ბათუმში თუ აგზავნით?']);
    $this->actingAs($owner)->post('/inbox', ['channel' => 'facebook', 'transcript' => "გიორგი კაპანაძე: კარგი, ავიღებ\nგიორგი კაპანაძე: 577 12 34 56, გორგასლის ქ. 5"]);
    // Later on WhatsApp: matched by the phone now on file.
    $this->actingAs($owner)->post('/inbox', ['channel' => 'whatsapp', 'transcript' => 'გიო: კიდევ ერთი, 577 12 34 56']);

    $person = inShop($shop, fn () => Customer::sole());
    expect($person)
        ->phone->toBe('+995577123456')
        ->address->toBe('გორგასლის ქ. 5')
        ->city->toBe('ბათუმი')
        ->and(inShop($shop, fn () => ChatConversation::query()->pluck('customer_id')->unique()->all()))->toBe([$person->id]);
});

it('matches Instagram buyers by handle and never overwrites what the owner saved', function () {
    [$owner, $shop] = ownerWithShop();
    $saved = inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'ნინო ბერიძე', 'instagram_handle' => 'nino.b_92', 'city' => 'თბილისი']));

    $this->actingAs($owner)->post('/inbox', ['channel' => 'instagram', 'transcript' => 'nino.b_92: ბათუმში ვარ ახლა, იქ გამიგზავნით?']);

    expect($saved->fresh())
        ->city->toBe('თბილისი')
        ->name->toBe('ნინო ბერიძე')
        ->stage->toBe(CustomerStage::Customer)
        ->and(inShop($shop, fn () => Customer::count()))->toBe(1);
});

it('does not merge two different people who share a common name', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => Customer::factory()->count(2)->create(['shop_id' => $shop->id, 'name' => 'ნინო', 'phone' => null]));

    $this->actingAs($owner)->post('/inbox', ['channel' => 'facebook', 'transcript' => 'ნინო: რა ღირს?']);

    expect(inShop($shop, fn () => Customer::count()))->toBe(3)
        ->and(inShop($shop, fn () => ChatConversation::sole()->customer->stage))->toBe(CustomerStage::Lead);
});

it('does not save anyone when the chat says nothing about who wrote it', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/inbox', ['channel' => 'other', 'transcript' => 'რა ღირს?']);

    $chat = inShop($shop, fn () => ChatConversation::sole());
    expect($chat->customer_id)->toBeNull()
        ->and(inShop($shop, fn () => Customer::count()))->toBe(0);

    // The owner can still save them by hand.
    $this->actingAs($owner)->post("/inbox/{$chat->id}/customer")->assertSessionHasNoErrors();
    expect($chat->fresh()->customer->stage)->toBe(CustomerStage::Lead);
});

it('lists potential customers, most recent first, and turns them into customers', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    [$older, $newer] = inShop($shop, fn () => [
        Customer::factory()->lead()->create(['shop_id' => $shop->id, 'name' => 'ა ძველი', 'last_contacted_at' => now()->subDays(3)]),
        Customer::factory()->lead()->create(['shop_id' => $shop->id, 'name' => 'ბ ახალი', 'last_contacted_at' => now()->subHour()]),
        Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'გ მყიდველი']),
    ]);

    $this->actingAs($staff)->get('/customers?stage=lead')->assertInertia(fn (Assert $page) => $page
        ->has('customers.data', 2)
        ->where('customers.data.0.name', 'ბ ახალი')
        ->where('customers.data.0.isLead', true)
        ->where('leadCount', 2)
        ->where('filters.leads', true));

    $this->actingAs($staff)->patch("/customers/{$older->id}/stage", ['stage' => 'customer'])->assertSessionHasNoErrors();

    expect($older->fresh()->stage)->toBe(CustomerStage::Customer);
    $this->actingAs($staff)->get('/customers?stage=lead')->assertInertia(fn (Assert $page) => $page->has('customers.data', 1));
});

it('shows a person\'s chats on their profile', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/inbox', ['channel' => 'facebook', 'transcript' => 'გიორგი კაპანაძე: ბათუმში თუ აგზავნით?']);
    $lead = inShop($shop, fn () => Customer::sole());

    $this->actingAs($owner)->get("/customers/{$lead->id}")->assertInertia(fn (Assert $page) => $page
        ->where('customer.isLead', true)
        ->where('customer.sourceChannel', 'facebook')
        ->has('chats.data', 1)
        ->where('chats.data.0.intent', 'delivery'));
});
