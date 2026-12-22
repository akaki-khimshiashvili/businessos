<?php

use App\Enums\StaffPermission;
use App\Models\Customer;
use App\Models\Invite;
use App\Models\Order;
use App\Models\Post;
use App\Models\Product;
use App\Models\Scopes\ShopScope;
use App\Models\ShopAdvice;
use App\Models\ShopMember;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The owner chooses, per staff member, what they may see and do: a switch for each part of the shop and the website.
| New staff get what staff could always do; money, deleting, sales, ads and the website wait for the owner.
*/

beforeEach(fn () => Mail::fake());

function membershipOf(User $user): ShopMember
{
    return $user->memberships()->sole();
}

it('gives new staff the everyday switches and keeps money, deleting, sales, ads and the website off', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);

    expect(membershipOf($staff)->permissionMap())->toBe([
        'orders' => true,
        'chats' => true,
        'products' => true,
        'customers' => true,
        'posts' => true,
        'sales' => false,
        'ads' => false,
        'money' => false,
        'delete' => false,
        'website' => false,
        'manage_doctors' => true,
        'own_visits' => false,
        'hand_over' => false,
        'own_money' => false,
    ]);

    $this->actingAs($staff)->get('/orders')->assertInertia(fn (Assert $page) => $page
        ->where('can.orders', true)
        ->where('can.money', false)
        ->where('can.viewFinancials', false)
        ->where('can.website', false));
});

it('shows the owner every switch, with what it allows, and each person’s access', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffWith($shop, ['money' => true]);

    $this->actingAs($owner)->get('/team')->assertInertia(fn (Assert $page) => $page
        ->component('Team/Index')
        ->has('permissionList', count(StaffPermission::cases()) - 5)
        ->where('permissionList.0', [
            'key' => 'orders',
            'label' => 'Orders',
            'description' => 'See, take and update orders: statuses, couriers and delivery details.',
            'area' => 'shop',
            'default' => true,
        ])
        ->where('permissionList.8.area', 'website')
        ->where('members.0.permissions.money', true)
        ->where('members.0.permissions.delete', true)
        ->where('members.1.name', $staff->name)
        ->where('members.1.permissions.money', true)
        ->where('members.1.permissions.website', false));
});

it('lets the owner switch a staff member’s access on and off', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $member = membershipOf($staff);

    $this->actingAs($owner)->put("/team/members/{$member->id}/permissions", ['permissions' => [
        ...StaffPermission::defaults(),
        'orders' => false,
        'money' => true,
        'website' => true,
    ]])->assertRedirect()->assertSessionHasNoErrors();

    $member->refresh();
    expect($member->allows(StaffPermission::Orders))->toBeFalse()
        ->and($member->allows(StaffPermission::Money))->toBeTrue()
        ->and($member->allows(StaffPermission::Website))->toBeTrue()
        ->and($member->allows(StaffPermission::Chats))->toBeTrue();
});

it('refuses switches it does not know, and anything that is not on or off', function () {
    [$owner, $shop] = ownerWithShop();
    $member = membershipOf(staffOf($shop));

    $this->actingAs($owner)->put("/team/members/{$member->id}/permissions", ['permissions' => ['settings' => true]])
        ->assertSessionHasErrors('permissions');
    $this->actingAs($owner)->put("/team/members/{$member->id}/permissions", ['permissions' => ['money' => 'maybe']])
        ->assertSessionHasErrors('permissions.money');

    expect($member->fresh()->permissions)->toBeNull();
});

it('does not let staff change anyone’s access, nor the owner their own or another shop’s staff', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $colleague = membershipOf(staffOf($shop));
    $allOn = array_map(fn (): bool => true, StaffPermission::defaults());

    $this->actingAs($staff)->put("/team/members/{$colleague->id}/permissions", ['permissions' => $allOn])->assertForbidden();
    $this->actingAs($staff)->put('/team/members/'.membershipOf($staff)->id.'/permissions', ['permissions' => $allOn])->assertForbidden();
    $this->actingAs($owner)->put('/team/members/'.membershipOf($owner)->id.'/permissions', ['permissions' => $allOn])->assertForbidden();

    [, $otherShop] = ownerWithShop();
    $stranger = membershipOf(staffOf($otherShop));
    $this->actingAs($owner)->put("/team/members/{$stranger->id}/permissions", ['permissions' => $allOn])->assertForbidden();

    expect($colleague->fresh()->permissions)->toBeNull()->and($stranger->fresh()->permissions)->toBeNull();
});

it('gives invited staff the access chosen when inviting', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/team/invites', [
        'channel' => 'email',
        'email' => 'luka@example.com',
        'permissions' => [...StaffPermission::defaults(), 'chats' => false, 'sales' => true],
    ])->assertSessionHasNoErrors();

    $invite = Invite::withoutGlobalScope(ShopScope::class)->sole();
    expect($invite->permissions)->toMatchArray(['chats' => false, 'sales' => true, 'orders' => true]);

    auth()->logout();
    $invite->forceFill(['token_hash' => hash('sha256', 'tok-access')])->save();
    $this->post('/invite/tok-access', [
        'name' => 'Luka',
        'email' => 'luka@example.com',
        'phone' => '577 12 34 56',
        'password' => 'Staff-Pass-2026',
        'password_confirmation' => 'Staff-Pass-2026',
        'terms' => '1',
    ])->assertRedirect();

    $member = membershipOf(User::where('email', 'luka@example.com')->sole());
    expect($member->allows(StaffPermission::Chats))->toBeFalse()
        ->and($member->allows(StaffPermission::Sales))->toBeTrue()
        ->and($member->allows(StaffPermission::Orders))->toBeTrue();
});

it('keeps staff out of orders when switched off, and starts them where they may work', function () {
    [, $shop] = ownerWithShop();
    $staff = staffWith($shop, ['orders' => false]);
    $order = inShop($shop, fn () => Order::factory()->create(['shop_id' => $shop->id]));

    $this->actingAs($staff)->get('/orders')->assertRedirect(route('inbox.index'));
    $this->actingAs($staff)->get('/')->assertRedirect(route('inbox.index'));
    $this->actingAs($staff)->get("/orders/{$order->id}")->assertForbidden();
    $this->actingAs($staff)->get('/orders/new')->assertForbidden();

    $nothing = staffWith($shop, ['orders' => false, 'chats' => false]);
    $this->actingAs($nothing)->get('/orders')->assertRedirect(route('products.index'));
    $this->actingAs($nothing)->get('/inbox')->assertForbidden();
});

it('keeps product changes to staff with products access, while everyone still sees the products', function () {
    [, $shop] = ownerWithShop();
    $staff = staffWith($shop, ['products' => false]);
    $product = inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id]));

    $this->actingAs($staff)->get('/products')->assertOk();
    $this->actingAs($staff)->get("/products/{$product->id}/edit")->assertForbidden();
    $this->actingAs($staff)->get('/products/create')->assertForbidden();
});

it('lets staff delete only with the deleting switch on', function () {
    [, $shop] = ownerWithShop();
    $customer = inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id]));
    $post = inShop($shop, fn () => Post::factory()->create(['shop_id' => $shop->id]));

    $this->actingAs(staffOf($shop))->delete("/customers/{$customer->id}")->assertForbidden();
    $this->actingAs(staffOf($shop))->delete("/posts/{$post->id}")->assertForbidden();

    $deleter = staffWith($shop, ['delete' => true]);
    $this->actingAs($deleter)->delete("/customers/{$customer->id}")->assertRedirect();
    $this->actingAs($deleter)->delete("/posts/{$post->id}")->assertRedirect();

    expect(inShop($shop, fn () => Customer::find($customer->id)))->toBeNull();
});

it('shows money only to staff the owner allowed', function () {
    [, $shop] = ownerWithShop();

    $this->actingAs(staffOf($shop))->get('/money')->assertForbidden();
    $this->actingAs(staffWith($shop, ['money' => true]))->get('/money')->assertOk();
});

it('opens ads, sales and the website editor only with their switches on', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);

    $this->actingAs($staff)->get('/marketing/ads')->assertForbidden();
    $this->actingAs($staff)->get('/sales/new')->assertForbidden();
    $this->actingAs($staff)->get('/website/studio')->assertForbidden();

    $trusted = staffWith($shop, ['ads' => true, 'sales' => true, 'website' => true]);
    $this->actingAs($trusted)->get('/marketing/ads')->assertOk();
    $this->actingAs($trusted)->get('/sales/new')->assertOk();
    // No website yet: the editor starts by choosing its address.
    $this->actingAs($trusted)->get('/website/studio')->assertRedirect(route('website.address'));
    $this->actingAs($trusted)->get('/website/address')->assertOk();
    $this->actingAs($staff)->get('/website/address')->assertForbidden();
});

it('sends staff without posts to the first marketing tab they may open', function () {
    [, $shop] = ownerWithShop();

    $this->actingAs(staffWith($shop, ['posts' => false]))->get('/marketing')->assertRedirect(route('sales.index'));
    $this->actingAs(staffWith($shop, ['posts' => false]))->get('/posts')->assertForbidden();
    $this->actingAs(staffOf($shop))->get('/marketing')->assertRedirect(route('posts.index'));
});

it('hides the open-chats badge from staff without chats', function () {
    [, $shop] = ownerWithShop();

    $this->actingAs(staffWith($shop, ['chats' => false]))->get('/products')->assertInertia(fn (Assert $page) => $page
        ->where('openChats', null)
        ->where('can.chats', false));
});

it('keeps cost prices, margins and profit from staff without money access, everywhere', function () {
    [, $shop] = ownerWithShop();
    $staff = staffWith($shop, ['ads' => true]);
    $product = inShop($shop, fn () => Product::factory()->withVariants(['M'])->create(['shop_id' => $shop->id, 'cost_price' => 3000, 'sell_price' => 5000]));
    $order = inShop($shop, fn () => Order::factory()->create(['shop_id' => $shop->id]));
    inShop($shop, fn () => ShopAdvice::query()->create([
        'shop_id' => $shop->id, 'items' => [], 'summary' => 'Dresses earn 40% margin.', 'source' => 'ai', 'locale' => 'en',
        'generated_at' => now(), 'ai_month' => now()->format('Y-m'), 'ai_used' => 1,
    ]));

    $this->actingAs($staff)->get('/products')->assertInertia(fn (Assert $page) => $page->where('products.data.0.costPrice', null));
    $this->actingAs($staff)->get("/products/{$product->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->where('showCost', false)
        ->where('product.costPrice', null));
    $this->actingAs($staff)->get("/orders/{$order->id}")->assertInertia(fn (Assert $page) => $page->where('order.profit', null));
    $this->actingAs($staff)->get('/products/analytics')->assertInertia(fn (Assert $page) => $page
        ->where('products.summary.profit', null)
        ->where('products.margins', null));
    $this->actingAs($staff)->get('/money')->assertForbidden();
    $this->actingAs($staff)->get('/money/export')->assertForbidden();

    // The AI ads advice is written from margins and profit: hidden, and it cannot be asked for.
    $this->actingAs($staff)->get('/marketing/ads')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('ads.advice', null)
        ->where('ads.adviceHidden', true));
    $this->actingAs($staff)->post('/marketing/advice')->assertForbidden();

    $this->actingAs($staff)->get('/orders')->assertInertia(fn (Assert $page) => $page->where('can.viewFinancials', false)->where('can.money', false));
});

it('shows cost prices, margins, profit and the ads advice to staff the owner gave money access', function () {
    [, $shop] = ownerWithShop();
    $staff = staffWith($shop, ['money' => true, 'ads' => true]);
    $product = inShop($shop, fn () => Product::factory()->withVariants(['M'])->create(['shop_id' => $shop->id, 'cost_price' => 3000]));
    inShop($shop, fn () => ShopAdvice::query()->create([
        'shop_id' => $shop->id, 'items' => [], 'summary' => 'Dresses earn 40% margin.', 'source' => 'ai', 'locale' => 'en',
        'generated_at' => now(), 'ai_month' => now()->format('Y-m'), 'ai_used' => 1,
    ]));

    $this->actingAs($staff)->get("/products/{$product->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->where('showCost', true)
        ->where('product.costPrice', '30'));
    $this->actingAs($staff)->get('/marketing/ads')->assertInertia(fn (Assert $page) => $page
        ->where('ads.adviceHidden', false)
        ->where('ads.advice.summary', 'Dresses earn 40% margin.'));
});
