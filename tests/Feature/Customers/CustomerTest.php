<?php

use App\Enums\OrderChannel;
use App\Models\Customer;
use Inertia\Testing\AssertableInertia as Assert;

it('adds a customer with a normalized phone and Instagram handle', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);

    $this->actingAs($staff)->post('/customers', [
        'name' => 'მარიამ ლომიძე',
        'phone' => '599 12 34 56',
        'instagram_handle' => '@mariam.l',
        'city' => 'ბათუმი',
    ])->assertSessionHasNoErrors();

    $customer = inShop($shop, fn () => Customer::sole());

    expect($customer)
        ->phone->toBe('+995599123456')
        ->instagram_handle->toBe('mariam.l')
        ->shop_id->toBe($shop->id);
});

it('keeps phone numbers unique within a shop only', function () {
    [$owner, $shop] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    inShop($otherShop, fn () => Customer::factory()->create(['shop_id' => $otherShop->id, 'phone' => '+995599123456']));

    $this->actingAs($owner)->post('/customers', ['name' => 'ა', 'phone' => '599123456'])->assertSessionHasNoErrors();
    $this->actingAs($owner)->post('/customers', ['name' => 'ბ', 'phone' => '+995 599 12 34 56'])->assertSessionHasErrors('phone');

    expect(inShop($shop, fn () => Customer::count()))->toBe(1);
});

it('rejects phones that are not Georgian mobiles', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->post('/customers', ['name' => 'ა', 'phone' => '32 2 12 34 56'])->assertSessionHasErrors('phone');
});

it('finds customers by phone digits, name or Instagram', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, function () use ($shop) {
        Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'ნინო ბერიძე', 'phone' => '+995555111222', 'instagram_handle' => 'nino_b']);
        Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'გიორგი კაპანაძე', 'phone' => '+995577999888', 'instagram_handle' => null]);
    });

    foreach (['555 11', '+995 555', '111222', 'ნინო', '@nino', 'NINO_B'] as $query) {
        $this->actingAs($owner)->get('/customers?q='.urlencode($query))->assertInertia(fn (Assert $page) => $page
            ->has('customers.data', 1)
            ->where('customers.data.0.name', 'ნინო ბერიძე'));
    }
});

it('flags customers who refused 2 or more deliveries and can filter them', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, function () use ($shop) {
        Customer::factory()->risky(1)->create(['shop_id' => $shop->id, 'name' => 'ა ერთხელ']);
        Customer::factory()->risky(2)->create(['shop_id' => $shop->id, 'name' => 'ბ ორჯერ']);
    });

    $this->actingAs($owner)->get('/customers')->assertInertia(fn (Assert $page) => $page
        ->has('customers.data', 2)
        ->where('customers.data.0.isRisky', false)
        ->where('customers.data.1.isRisky', true)
        ->where('customers.data.1.refusedCount', 2));

    $this->actingAs($owner)->get('/customers?risky=1')->assertInertia(fn (Assert $page) => $page
        ->has('customers.data', 1)
        ->where('customers.data.0.name', 'ბ ორჯერ'));
});

it('shows the customer profile and hides money from staff', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $customer = inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id, 'phone' => '+995555111222']));

    $this->actingAs($owner)->get("/customers/{$customer->id}")->assertInertia(fn (Assert $page) => $page
        ->component('Customers/Show')
        ->where('customer.phone', '+995 555 11 12 22')
        ->where('customer.totalSpent', 0)
        ->where('canDelete', true)
        ->has('orders', 0));

    $this->actingAs($staff)->get("/customers/{$customer->id}")->assertInertia(fn (Assert $page) => $page
        ->where('customer.totalSpent', null)
        ->where('canDelete', false));
});

it('edits a customer and lets only the owner delete', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $customer = inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id]));

    $this->actingAs($staff)->put("/customers/{$customer->id}", ['name' => 'ახალი სახელი', 'phone' => '555 00 00 01'])
        ->assertRedirect("/customers/{$customer->id}");
    expect($customer->fresh()->name)->toBe('ახალი სახელი');

    $this->actingAs($staff)->delete("/customers/{$customer->id}")->assertForbidden();
    $this->actingAs($owner)->delete("/customers/{$customer->id}")->assertRedirect('/customers');

    expect(inShop($shop, fn () => Customer::count()))->toBe(0);
});

it('lists customers a page at a time with the total for "Load more"', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => Customer::factory()->count(25)->create(['shop_id' => $shop->id]));

    $this->actingAs($owner)->get('/customers')->assertInertia(fn (Assert $page) => $page
        ->has('customers.data', 20)
        ->where('total', 25));

    $this->actingAs($owner)->get('/customers?page=2')->assertInertia(fn (Assert $page) => $page
        ->has('customers.data', 5));
});

it('lists buyers from every channel, latest activity first, and filters by channel', function () {
    [$owner, $shop] = ownerWithShop();

    inShop($shop, function () use ($shop) {
        Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'aaa_insta', 'instagram_handle' => 'aaa_insta', 'source_channel' => null, 'last_contacted_at' => now()->subDays(5)]);
        Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'ნინო', 'instagram_handle' => null, 'source_channel' => OrderChannel::Whatsapp, 'last_contacted_at' => now()->subDay()]);
        Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'ელენე', 'instagram_handle' => null, 'source_channel' => null, 'last_contacted_at' => now()->subDays(9)]);
    });

    $this->actingAs($owner)->get('/customers')->assertInertia(fn (Assert $page) => $page
        ->where('customers.data.0.name', 'ნინო')
        ->where('customers.data.0.channel', 'whatsapp')
        ->where('customers.data.1.channel', 'instagram')
        ->where('allCount', 3)
        ->has('channels', 3));

    $this->actingAs($owner)->get('/customers?channel=manual')->assertInertia(fn (Assert $page) => $page
        ->has('customers.data', 1)
        ->where('customers.data.0.name', 'ელენე'));

    $this->actingAs($owner)->get('/customers?sort=name')->assertInertia(fn (Assert $page) => $page
        ->where('customers.data.0.name', 'aaa_insta'));
});
