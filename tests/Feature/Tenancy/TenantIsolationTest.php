<?php

use App\Exceptions\MissingShopContext;
use App\Models\Invite;
use App\Models\Scopes\ShopScope;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A user of shop A must never read or change shop B's data.
 * Invites are the first shop-owned table; every later table uses the same BelongsToShop scope.
 */

it('fails closed when no shop is set', function () {
    expect(fn () => Invite::query()->get())->toThrow(MissingShopContext::class);
    expect(fn () => Invite::factory()->create(['shop_id' => null]))->toThrow(MissingShopContext::class);
});

it('scopes queries to the current shop', function () {
    [$ownerA, $shopA] = ownerWithShop();
    [$ownerB, $shopB] = ownerWithShop();
    inShop($shopA, fn () => Invite::factory()->count(2)->create(['shop_id' => $shopA->id, 'invited_by' => $ownerA->id]));
    inShop($shopB, fn () => Invite::factory()->count(3)->create(['shop_id' => $shopB->id, 'invited_by' => $ownerB->id]));

    expect(inShop($shopA, fn () => Invite::count()))->toBe(2)
        ->and(inShop($shopB, fn () => Invite::count()))->toBe(3)
        ->and(Invite::withoutGlobalScope(ShopScope::class)->count())->toBe(5);
});

it('stamps new rows with the current shop', function () {
    [$owner, $shop] = ownerWithShop();

    $invite = inShop($shop, fn () => Invite::factory()->create(['shop_id' => null, 'invited_by' => $owner->id]));

    expect($invite->shop_id)->toBe($shop->id);
});

it('refuses to write a row into another shop', function () {
    [$ownerA, $shopA] = ownerWithShop();
    [, $shopB] = ownerWithShop();

    expect(fn () => inShop($shopA, fn () => Invite::factory()->create(['shop_id' => $shopB->id, 'invited_by' => $ownerA->id])))
        ->toThrow(MissingShopContext::class);
});

it('does not let shop A list shop B invites', function () {
    [$ownerA, $shopA] = ownerWithShop();
    [$ownerB, $shopB] = ownerWithShop();
    inShop($shopB, fn () => Invite::factory()->create(['shop_id' => $shopB->id, 'invited_by' => $ownerB->id, 'email' => 'secret@b.ge']));

    $this->actingAs($ownerA)->get('/team')->assertOk()->assertInertia(fn (Assert $page) => $page->has('invites', 0));
});

it('does not let shop A cancel shop B invites', function () {
    [$ownerA] = ownerWithShop();
    [$ownerB, $shopB] = ownerWithShop();
    $inviteB = inShop($shopB, fn () => Invite::factory()->create(['shop_id' => $shopB->id, 'invited_by' => $ownerB->id]));
    app(CurrentShop::class)->clear();

    $this->actingAs($ownerA)->delete("/team/invites/{$inviteB->id}")->assertNotFound();

    expect(Invite::withoutGlobalScope(ShopScope::class)->find($inviteB->id)->revoked_at)->toBeNull();
});

it('does not let shop A remove shop B members', function () {
    [$ownerA] = ownerWithShop();
    [, $shopB] = ownerWithShop();
    $staffB = staffOf($shopB);

    $this->actingAs($ownerA)->delete('/team/members/'.$staffB->memberships()->sole()->id)->assertForbidden();

    expect($staffB->memberships()->count())->toBe(1);
});

it('does not let shop A edit shop B settings, even with a forged session shop id', function () {
    [$ownerA, $shopA] = ownerWithShop();
    [, $shopB] = ownerWithShop(['name' => 'B owner']);

    $this->actingAs($ownerA)
        ->withSession(['current_shop_id' => $shopB->id])
        ->put('/settings/shop', ['name' => 'Hacked'])
        ->assertRedirect();

    expect($shopB->fresh()->name)->not->toBe('Hacked')
        ->and($shopA->fresh()->name)->toBe('Hacked');
});

it('ignores a forged session shop id and falls back to a shop the user belongs to', function () {
    [$ownerA, $shopA] = ownerWithShop();
    [, $shopB] = ownerWithShop();

    $this->actingAs($ownerA)
        ->withSession(['current_shop_id' => $shopB->id])
        ->get('/orders')
        ->assertInertia(fn (Assert $page) => $page->where('shop.id', $shopA->id));
});

it('sends users without any shop to the no-shop page', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/orders')->assertRedirect(route('no-shop'));
    $this->actingAs($user)->get('/no-shop')->assertOk()->assertInertia(fn (Assert $page) => $page->component('NoShop'));
});
