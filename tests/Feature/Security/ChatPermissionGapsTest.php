<?php

use App\Models\ChatConversation;
use App\Models\Customer;
use App\Notifications\NewChatNotification;
use App\Services\Notifications\NotificationPresenter;
use App\Support\Net\PublicUrlGuard;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Regression tests for the 2026-12-31 audit: chat contents and the blacklist stay behind the permissions the owner set.
*/

function permGapChatFor(Customer $customer, string $buyerText): ChatConversation
{
    return ChatConversation::factory()->create([
        'shop_id' => $customer->shop_id,
        'customer_id' => $customer->id,
        'messages' => [['author' => 'Nino', 'fromShop' => false, 'text' => $buyerText, 'at' => now()->toIso8601String()]],
    ]);
}

it('does not notify a staff member without the Chats permission about a buyer message', function () {
    [, $shop] = ownerWithShop();
    $withChats = staffWith($shop, ['chats' => true]);
    $withoutChats = staffWith($shop, ['chats' => false]);

    Notification::fake();

    $conversation = permGapChatFor(Customer::factory()->create(['shop_id' => $shop->id]), 'hello');
    foreach ([$withChats, $withoutChats] as $member) {
        $member->notify(new NewChatNotification($conversation, 'preview'));
    }

    Notification::assertSentTo($withChats, NewChatNotification::class);
    Notification::assertNotSentTo($withoutChats, NewChatNotification::class);
});

it('hides stored chat notifications from the bell of a staff member without the Chats permission', function () {
    [, $shop] = ownerWithShop();
    $staff = staffWith($shop, ['chats' => false]);
    $conversation = permGapChatFor(Customer::factory()->create(['shop_id' => $shop->id]), 'hello');

    // A chat notification that is already stored (e.g. permission was revoked afterwards).
    $staff->notifications()->create([
        'id' => (string) Str::uuid(),
        'type' => NewChatNotification::class,
        'data' => ['kind' => 'chat', 'conversationId' => $conversation->id, 'buyerName' => 'Nino', 'intent' => 'info', 'preview' => 'SECRET'],
        'shop_id' => $shop->id,
    ]);

    $feed = app(NotificationPresenter::class)->feed($staff->refresh(), $shop);

    expect($feed['items'])->toBe([]);
    expect($feed['unread'])->toBe(0);
});

it('does not show chat previews on the customer page to staff without the Chats permission', function () {
    [, $shop] = ownerWithShop();
    $staff = staffWith($shop, ['customers' => true, 'chats' => false]);
    $customer = Customer::factory()->create(['shop_id' => $shop->id]);
    permGapChatFor($customer, 'SECRET-BUYER-MESSAGE');

    $response = $this->actingAs($staff)->get("/customers/{$customer->id}?only[]=chats&chats=1", ['X-Inertia' => true, 'X-Inertia-Version' => '1']);

    expect($response->getContent())->not->toContain('SECRET-BUYER-MESSAGE');
});

it('opens the new-order form blank for staff who may take orders but not read chats', function () {
    [, $shop] = ownerWithShop();
    $staff = staffWith($shop, ['orders' => true, 'chats' => false]);
    $customer = Customer::factory()->create(['shop_id' => $shop->id]);
    $chat = permGapChatFor($customer, 'my address is 11 Secret St');

    $this->actingAs($staff)->get("/orders/new?chat={$chat->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('fromChat', null));
});

it('keeps a customer on the blacklist when a Chats-only staffer unblocks the chat', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffWith($shop, ['chats' => true, 'customers' => false]);

    $customer = Customer::factory()->create(['shop_id' => $shop->id]);
    app(CurrentShop::class)->set($shop, $owner->memberships()->where('shop_id', $shop->id)->sole());
    $customer->blacklist($owner, 'abusive');
    app(CurrentShop::class)->clear();

    $chat = ChatConversation::factory()->create(['shop_id' => $shop->id, 'customer_id' => $customer->id, 'ai_blocked_at' => now()]);

    $this->actingAs($staff)->delete("/inbox/{$chat->id}/block")->assertRedirect();

    expect($customer->fresh()->isBlacklisted())->toBeTrue();
});

it('pins a non-ASCII hostname to its ASCII form so the resolved host matches what was checked', function () {
    $guard = new PublicUrlGuard(fn (string $host): array => ['93.184.216.34']);

    // Full-width "a" (U+FF41) folds to ASCII "a" under IDNA/UTS-46. The guard must hand back the
    // ASCII form, so the host it vetted is the exact host libcurl will later resolve (no re-resolve gap).
    $normalized = $guard->normalize("http://\u{FF41}pp.example/");
    expect($normalized)->not->toBeNull();
    expect($normalized)->toBe('http://app.example/');
    // No raw non-ASCII bytes survive into the pinned URL.
    expect(preg_match('/[^\x00-\x7F]/', (string) $normalized))->toBe(0);
});

it('still refuses a non-ASCII hostname that folds to a name resolving to a private address', function () {
    // After IDNA folding the host resolves to a loopback address, which must be rejected.
    $guard = new PublicUrlGuard(fn (string $host): array => ['127.0.0.1']);

    expect($guard->normalize("http://\u{FF41}pp.example/"))->toBeNull();
});
