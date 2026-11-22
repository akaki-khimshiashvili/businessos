<?php

use App\Enums\ShopRole;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RecurringExpense;
use App\Models\Shop;
use App\Models\User;
use App\Notifications\ExpenseDueNotification;
use App\Notifications\NewChatNotification;
use App\Notifications\ShopNotification;
use App\Notifications\StockAlertNotification;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

const PRICE_CHAT = "ნინო: გამარჯობა, რა ღირს შავი კაბა?\nნინო: ფასი მაინტერესებს";

/**
 * @return array{ProductVariant, Product}
 */
function variantWithStock(Shop $shop, int $stock, array $productAttributes = []): array
{
    return inShop($shop, function () use ($shop, $stock, $productAttributes) {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი კაბა', ...$productAttributes]);
        $variant = ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'size' => 'M', 'color' => 'შავი', 'stock_qty' => $stock]);

        return [$variant, $product];
    });
}

it('tells the rest of the team about a new chat, but not the person who pasted it', function () {
    Notification::fake();
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);

    $this->actingAs($staff)->post('/inbox', ['channel' => 'instagram', 'transcript' => PRICE_CHAT])->assertRedirect();

    Notification::assertSentTo($owner, NewChatNotification::class, fn (NewChatNotification $notification, array $channels) => $channels === ['database', 'broadcast']
        && $notification->shopId === $shop->id
        && $notification->toArray($owner)['intent'] === 'price');
    Notification::assertNotSentTo($staff, NewChatNotification::class);
});

it('shows the bell with new chats, worded for the reader and limited to the current shop', function () {
    [$owner, $shop] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    $otherShop->addMember($owner, ShopRole::Staff);
    $staff = staffOf($shop);

    $this->actingAs($staff)->post('/inbox', ['channel' => 'instagram', 'transcript' => PRICE_CHAT]);
    $owner->notify(new ExpenseDueNotification(inShop($otherShop, fn () => RecurringExpense::factory()->create(['shop_id' => $otherShop->id, 'next_due_on' => today()]))));

    $this->actingAs($owner)->get('/inbox')->assertInertia(fn (Assert $page) => $page
        ->where('notifications.unread', 1)
        ->has('notifications.items', 1)
        ->where('notifications.items.0.kind', 'chat')
        ->where('notifications.items.0.intent', 'price')
        ->where('notifications.items.0.title', 'New chat from ნინო')
        ->where('notifications.items.0.read', false));
});

it('makes the bell a live prop on the person\'s private channel', function () {
    [$owner] = ownerWithShop();

    $page = $this->actingAs($owner)->get('/inbox')->viewData('page');

    expect(json_encode($page))
        ->toContain(ShopNotification::BROADCAST_NAME)
        ->toContain('App.Models.User.'.$owner->id);
});

it('warns once when an item runs low and once when it sells out', function () {
    Notification::fake();
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    [$variant] = variantWithStock($shop, 10);

    inShop($shop, function () use ($variant) {
        $variant->update(['stock_qty' => 3]);  // crosses the low line
        $variant->update(['stock_qty' => 2]);  // already low: no repeat
        $variant->update(['stock_qty' => 0]);  // sold out
        $variant->update(['stock_qty' => 5]);  // restocked: nothing to warn about
    });

    foreach ([$owner, $staff] as $member) {
        Notification::assertSentToTimes($member, StockAlertNotification::class, 2);
    }

    Notification::assertSentTo($owner, StockAlertNotification::class, fn (StockAlertNotification $notification) => $notification->level === StockAlertNotification::LOW);
    Notification::assertSentTo($owner, StockAlertNotification::class, fn (StockAlertNotification $notification) => $notification->level === StockAlertNotification::OUT);
});

it('does not warn about stock of hidden products', function () {
    Notification::fake();
    [, $shop] = ownerWithShop();
    [$variant] = variantWithStock($shop, 10, ['is_active' => false]);

    inShop($shop, fn () => $variant->update(['stock_qty' => 0]));

    Notification::assertNothingSent();
});

it('reminds owners, not staff, about payments due, once per payment', function () {
    Notification::fake();
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $expense = inShop($shop, fn () => RecurringExpense::factory()->create(['shop_id' => $shop->id, 'next_due_on' => today()]));
    inShop($shop, fn () => RecurringExpense::factory()->create(['shop_id' => $shop->id, 'next_due_on' => today()->addDays(3)]));

    $this->artisan('expenses:notify-due')->assertSuccessful();
    $this->artisan('expenses:notify-due')->assertSuccessful();

    Notification::assertSentToTimes($owner, ExpenseDueNotification::class, 1);
    Notification::assertNotSentTo($staff, ExpenseDueNotification::class);
    expect($expense->fresh()->due_notified_on->isToday())->toBeTrue();
});

it('opens a notification: marks it read and goes to what it is about', function () {
    [$owner, $shop] = ownerWithShop();
    $this->actingAs(staffOf($shop))->post('/inbox', ['channel' => 'instagram', 'transcript' => PRICE_CHAT]);

    /** @var DatabaseNotification $notification */
    $notification = $owner->notifications()->sole();
    $conversationId = $notification->data['conversationId'];

    $this->actingAs($owner)->get("/notifications/{$notification->id}")->assertRedirect("/inbox/{$conversationId}");

    expect($notification->fresh()->read_at)->not->toBeNull();
});

it('does not let anyone open someone else\'s notification', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $this->actingAs($staff)->post('/inbox', ['channel' => 'instagram', 'transcript' => PRICE_CHAT]);
    $notification = $owner->notifications()->sole();

    $this->actingAs($staff)->get("/notifications/{$notification->id}")->assertNotFound();
});

it('marks everything read in one go', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    $this->actingAs($staff)->post('/inbox', ['channel' => 'instagram', 'transcript' => PRICE_CHAT]);
    $this->actingAs($staff)->post('/inbox', ['channel' => 'whatsapp', 'transcript' => PRICE_CHAT]);

    $this->actingAs($owner)->from('/inbox')->post('/notifications/read-all')->assertRedirect('/inbox');

    expect($owner->unreadNotifications()->count())->toBe(0);
});

it('lets a demo chat arrive from the console and notifies the whole team', function () {
    Notification::fake();
    [$owner, $shop] = ownerWithShop();

    $this->artisan('inbox:simulate', ['shop' => $shop->id, '--sample' => 'size'])->assertSuccessful();

    Notification::assertSentTo($owner, NewChatNotification::class);
});

it('broadcasts the worded notification with its shop', function () {
    [$owner, $shop] = ownerWithShop();
    [$variant] = variantWithStock($shop, 1);
    $notification = new StockAlertNotification($variant, 'შავი კაბა', StockAlertNotification::OUT);
    $notification->id = 'test-id';

    /** @var User $owner */
    $payload = $notification->toBroadcast($owner)->data;

    expect($payload['shopId'])->toBe($shop->id)
        ->and($payload['item']['kind'])->toBe('stock')
        ->and($payload['item']['level'])->toBe('out')
        ->and($payload['item']['url'])->toEndWith("/products/{$variant->product_id}/edit");
});

it('survives the queue without a current shop, even when relations were loaded', function () {
    [$owner, $shop] = ownerWithShop();
    [$variant] = variantWithStock($shop, 1);
    $variant = inShop($shop, fn () => ProductVariant::with('product')->find($variant->id));
    $notification = new StockAlertNotification($variant, 'შავი კაბა', StockAlertNotification::OUT);

    // The queue worker has no shop selected: restoring must not query shop-owned models.
    app(CurrentShop::class)->clear();
    $restored = unserialize(serialize($notification));

    expect($restored->toArray($owner))->toMatchArray(['kind' => 'stock', 'productId' => $variant->product_id, 'quantity' => 1]);
});
