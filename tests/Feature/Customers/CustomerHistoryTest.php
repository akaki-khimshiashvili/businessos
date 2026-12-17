<?php

use App\Enums\CustomerEventType;
use App\Enums\CustomerStage;
use App\Enums\LeadLevel;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\CustomerEvent;
use App\Services\Chat\LeadScoring;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Every person who wrote in keeps a history: when they were saved, how good a lead they were and why, when they became a
| client. It loads a page at a time.
*/

beforeEach(function () {
    [$this->owner, $this->shop] = ownerWithShop();
    $this->shop->update(['business_type' => 'responder']);
    $this->customer = inShop($this->shop, fn () => Customer::factory()->create(['shop_id' => $this->shop->id, 'stage' => CustomerStage::Lead]));
});

function historyOf(Customer $customer): array
{
    return CustomerEvent::withoutGlobalScopes()->where('customer_id', $customer->id)->orderBy('id')->get()
        ->map(fn (CustomerEvent $event): array => [$event->type, $event->detail])->all();
}

it('records each step from first message to client', function () {
    inShop($this->shop, function () {
        $chat = ChatConversation::factory()->create(['shop_id' => $this->shop->id, 'customer_id' => $this->customer->id]);
        $scoring = app(LeadScoring::class);

        $scoring->signal($this->customer->id, LeadLevel::Warm, 'asked the price', $chat);
        $scoring->signal($this->customer->id, LeadLevel::Warm, 'asked the price', $chat);
        $scoring->signal($this->customer->id, LeadLevel::Hot, 'wants to book Friday', $chat);
        $this->customer->refresh()->update(['stage' => CustomerStage::Customer]);
    });

    expect(historyOf($this->customer))->toBe([
        [CustomerEventType::Joined, null],
        [CustomerEventType::Warm, 'asked the price'],
        [CustomerEventType::Hot, 'wants to book Friday'],
        [CustomerEventType::Client, null],
    ]);
});

it('records who on the team changed the level', function () {
    $this->actingAs($this->owner)->patch(route('customers.lead', $this->customer), ['level' => 'none'])->assertRedirect();

    $event = CustomerEvent::withoutGlobalScopes()->where('type', CustomerEventType::NotALead)->sole();
    expect($event->user_id)->toBe($this->owner->id);
});

it('records the blacklist, both ways', function () {
    inShop($this->shop, function () {
        $this->customer->blacklist($this->owner, 'spam');
        $this->customer->removeFromBlacklist();
    });

    expect(array_slice(historyOf($this->customer), 1))->toBe([
        [CustomerEventType::Blacklisted, 'spam'],
        [CustomerEventType::Unblacklisted, null],
    ]);
});

it('records nothing when only contact details change', function () {
    inShop($this->shop, fn () => $this->customer->update(['city' => 'Batumi', 'last_contacted_at' => now()]));

    expect(historyOf($this->customer))->toHaveCount(1);
});

it('shows the history a page at a time, newest first', function () {
    inShop($this->shop, fn () => CustomerEvent::factory()->count(20)->create(['shop_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'type' => CustomerEventType::Warm, 'occurred_at' => now()->subWeek()]));

    $this->actingAs($this->owner)->get(route('customers.show', $this->customer))->assertInertia(fn (Assert $page) => $page
        ->component('Customers/ClientShow')
        ->has('history.data', 15)
        ->where('history.data.0.type', 'joined'));

    $this->actingAs($this->owner)->get(route('customers.show', ['customer' => $this->customer, 'history' => 2]))->assertInertia(fn (Assert $page) => $page
        ->has('history.data', 6));
});

it('loads a person’s chats a page at a time, without a cap', function () {
    inShop($this->shop, fn () => ChatConversation::factory()->count(22)->create(['shop_id' => $this->shop->id, 'customer_id' => $this->customer->id]));

    $this->actingAs($this->owner)->get(route('customers.show', ['customer' => $this->customer, 'chats' => 2]))->assertInertia(fn (Assert $page) => $page
        ->has('chats.data', 7));
});

it('keeps how good a lead a client was on the list', function () {
    inShop($this->shop, function () {
        $this->customer->forceFill(['lead_level' => LeadLevel::Hot])->save();
        $this->customer->update(['stage' => CustomerStage::Customer]);
    });

    $this->actingAs($this->owner)->get(route('customers.index'))->assertInertia(fn (Assert $page) => $page
        ->where('customers.data.0.leadStatus', 'customer')
        ->where('customers.data.0.wasLead', 'hot'));
});
