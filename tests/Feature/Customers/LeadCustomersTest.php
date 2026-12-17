<?php

use App\Enums\CustomerStage;
use App\Enums\LeadLevel;
use App\Enums\OrderChannel;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Shop;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Leads on the Customers page: an online shop's extra filters, and the simpler page an AI responder gets.
*/

/**
 * @return array{0: User, 1: Shop, 2: array<string, Customer>}
 */
function peopleOf(string $type): array
{
    $factory = $type === 'responder' ? Shop::factory()->responder() : Shop::factory();
    $shop = $factory->create();
    $owner = User::factory()->owner($shop)->create();

    $people = inShop($shop, fn (): array => [
        'fresh' => Customer::factory()->hot('wants dyeing')->create(['shop_id' => $shop->id, 'name' => 'Ana', 'instagram_handle' => null, 'last_contacted_at' => now()->subHour()]),
        'silent' => Customer::factory()->hot()->create(['shop_id' => $shop->id, 'name' => 'Beka', 'instagram_handle' => null, 'last_contacted_at' => now()->subDays(3), 'source_channel' => OrderChannel::Facebook]),
        'warm' => Customer::factory()->warm()->create(['shop_id' => $shop->id, 'name' => 'Gio', 'instagram_handle' => null, 'last_contacted_at' => now()->subDays(2)]),
        'plain' => Customer::factory()->lead()->create(['shop_id' => $shop->id, 'name' => 'Dato', 'instagram_handle' => null]),
        'client' => Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'Eka', 'instagram_handle' => null]),
    ]);

    return [$owner, $shop, $people];
}

/**
 * @param  list<string>  $names
 */
function listedNames(Assert $page, array $names): Assert
{
    return $page->where('customers.data', fn ($rows): bool => collect($rows)->pluck('name')->all() === $names);
}

describe('filters', function () {
    it('lists people by lead status, hot first then the latest contact', function (string $type, string $lead, array $names) {
        [$owner] = peopleOf($type);

        $this->actingAs($owner)->get(route('customers.index', ['lead' => $lead]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => listedNames($page, $names)
                ->where('filters.lead', $lead)
                ->where('hotCount', 2)
                ->where('warmCount', 1)
                ->where('writeCount', 1));
    })->with(['shop', 'responder'])->with([
        'hot' => ['hot', ['Ana', 'Beka']],
        'warm' => ['warm', ['Gio']],
        'write to them' => ['write', ['Beka']],
    ]);

    it('does not ask to write to a blacklisted hot lead', function () {
        [$owner, $shop, $people] = peopleOf('responder');
        inShop($shop, fn () => $people['silent']->blacklist($owner));

        $this->actingAs($owner)->get(route('customers.index', ['lead' => 'write']))
            ->assertInertia(fn (Assert $page) => listedNames($page, []));
    });

    it('keeps a shop’s own filters working', function () {
        [$owner, $shop] = peopleOf('shop');
        inShop($shop, fn () => Customer::factory()->risky()->create(['shop_id' => $shop->id, 'name' => 'Zaza']));

        $this->actingAs($owner)->get(route('customers.index', ['risky' => 1]))->assertInertia(fn (Assert $page) => listedNames($page, ['Zaza'])->component('Customers/Index'));
        $this->actingAs($owner)->get(route('customers.index', ['stage' => 'lead', 'sort' => 'name']))->assertInertia(fn (Assert $page) => listedNames($page, ['Ana', 'Beka', 'Dato', 'Gio']));
    });
});

describe('an AI responder', function () {
    it('gets its own customers page with this month’s numbers', function () {
        [$owner, $shop, $people] = peopleOf('responder');
        inShop($shop, fn () => $people['plain']->update(['stage' => CustomerStage::Customer]));

        $this->actingAs($owner)->get(route('customers.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Customers/Clients')
                ->where('can.customers', true)
                ->where('thisMonth', ['leads' => 3, 'clients' => 1]));
    });

    it('filters clients and platforms', function () {
        [$owner] = peopleOf('responder');

        $this->actingAs($owner)->get(route('customers.index', ['stage' => 'customer']))->assertInertia(fn (Assert $page) => listedNames($page, ['Eka']));
        $this->actingAs($owner)->get(route('customers.index', ['channel' => 'facebook']))->assertInertia(fn (Assert $page) => listedNames($page, ['Beka']));
    });

    it('opens a person without anything about orders, and can edit them', function () {
        [$owner, $shop, $people] = peopleOf('responder');
        inShop($shop, fn () => ChatConversation::factory()->create(['shop_id' => $shop->id, 'customer_id' => $people['fresh']->id]));

        $this->actingAs($owner)->get(route('customers.show', $people['fresh']->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Customers/ClientShow')
                ->where('customer.leadStatus', 'hot')
                ->where('customer.leadReason', 'wants dyeing')
                ->has('chats.data', 1)
                ->missing('orders')
                ->missing('profile'));

        $this->get(route('customers.edit', $people['fresh']->id))->assertOk();
        $this->put(route('customers.update', $people['fresh']->id), ['name' => 'Ana B', 'notes' => 'Evenings'])->assertSessionHasNoErrors();
        $this->get(route('customers.create'))->assertOk();
    });

    it('marks someone a client, sets their level, blacklists and deletes them', function () {
        [$owner, $shop, $people] = peopleOf('responder');
        $id = $people['warm']->id;
        $fresh = fn (): ?Customer => inShop($shop, fn () => Customer::query()->find($id));
        $this->actingAs($owner);

        $this->patch(route('customers.lead', $id), ['level' => 'hot'])->assertRedirect();
        expect($fresh()->lead_level)->toBe(LeadLevel::Hot)->and($fresh()->lead_by_person)->toBeTrue();

        $this->patch(route('customers.stage', $id), ['stage' => 'customer'])->assertRedirect();
        expect($fresh()->stage)->toBe(CustomerStage::Customer)->and($fresh()->converted_at)->not->toBeNull();

        $this->post(route('customers.blacklist', $id))->assertRedirect();
        expect($fresh()->isBlacklisted())->toBeTrue();

        $this->delete(route('customers.destroy', $id))->assertRedirect(route('customers.index'));
        expect($fresh())->toBeNull();
    });

    it('stays out of the shop’s own customer pages', function () {
        [$owner] = peopleOf('responder');
        $this->actingAs($owner);

        foreach (['/customers/lookup?q=ana', '/customers/analytics', '/customers/waiting'] as $path) {
            $this->get($path)->assertNotFound();
        }
    });

    it('follows the owner’s switch for staff', function () {
        [, $shop, $people] = peopleOf('responder');

        $this->actingAs(staffOf($shop))->get(route('customers.index'))->assertOk();
        $this->actingAs(staffWith($shop, ['customers' => false]))->get(route('customers.index'))->assertForbidden();
        $this->patch(route('customers.lead', $people['warm']->id), ['level' => 'hot'])->assertForbidden();
    });

    it('offers the Customers switch on the Team page', function () {
        [$owner] = peopleOf('responder');

        $this->actingAs($owner)->get(route('team.index'))
            ->assertOk()
            ->assertSee('customers');
    });
});

describe('tenancy and business types', function () {
    it('cannot touch another business’s person', function () {
        [$owner] = peopleOf('responder');
        [, $otherShop, $others] = peopleOf('responder');
        $this->actingAs($owner);

        $id = $others['warm']->id;
        $this->get(route('customers.show', $id))->assertNotFound();
        $this->patch(route('customers.lead', $id), ['level' => 'none'])->assertNotFound();
        $this->patch(route('customers.stage', $id), ['stage' => 'customer'])->assertNotFound();

        $person = inShop($otherShop, fn () => Customer::query()->findOrFail($id));
        expect($person->lead_level)->toBe(LeadLevel::Warm)->and($person->stage)->toBe(CustomerStage::Lead);
    });

    it('gives a clinic no customers pages', function () {
        $shop = Shop::factory()->clinic()->create();
        $owner = User::factory()->owner($shop)->create();
        $person = inShop($shop, fn () => Customer::factory()->hot()->create(['shop_id' => $shop->id]));
        $this->actingAs($owner);

        $this->get('/customers')->assertNotFound();
        $this->get("/customers/{$person->id}")->assertNotFound();
        $this->patch("/customers/{$person->id}/lead", ['level' => 'none'])->assertNotFound();
    });
});
