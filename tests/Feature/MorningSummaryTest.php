<?php

use App\Enums\OrderStatus;
use App\Models\ChatConversation;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Notifications\MorningSummaryNotification;
use App\Services\Notifications\NotificationPresenter;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Each owner's day at a glance in the bell at the hour they pick (9:00 until then) and on Shop details, never by email. Staff do not get it (it has sales and payments).
*/

beforeEach(fn () => $this->travelTo(Carbon::parse('2026-12-03 09:10:00', 'Asia/Tbilisi')));

it('sends the owner the day at a glance, most urgent first', function () {
    Notification::fake();
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);

    inShop($shop, function () use ($shop): void {
        Order::factory()->create(['shop_id' => $shop->id, 'status' => OrderStatus::New, 'total' => 12000, 'created_at' => now()->subDay()->setTime(14, 0)]);
        Order::factory()->count(2)->create(['shop_id' => $shop->id, 'status' => OrderStatus::Confirmed, 'created_at' => now()->subDays(3)]);
        ChatConversation::factory()->create(['shop_id' => $shop->id]);
        $product = Product::factory()->create(['shop_id' => $shop->id]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'stock_qty' => 0]);
    });

    $this->artisan('shops:morning-summary')->assertSuccessful();

    Notification::assertNotSentTo($staff, MorningSummaryNotification::class);
    Notification::assertSentTo($owner, MorningSummaryNotification::class, function (MorningSummaryNotification $notification) use ($owner): bool {
        $data = $notification->toArray($owner);
        $lines = MorningSummaryNotification::lines($data);
        $item = app(NotificationPresenter::class)->present('n1', $data, null, Carbon::now());

        return $data['chatsWaiting'] === 1 && $data['toConfirm'] === 1 && $data['toSend'] === 2 && $data['soldOut'] === 1
            && $lines[0] === '1 chat is waiting for your answer'
            && in_array('2 orders to hand to the courier', $lines, true)
            && str_contains(end($lines), 'Yesterday: 1 order')
            && $item['title'] === 'Your day at '.$data['shopName']
            && in_array('1 new order to confirm', $lines, true)
            && $notification->via($owner) === ['database', 'broadcast'];
    });
});

it('skips shops with nothing to tell and owners who turned it off', function () {
    Notification::fake();
    [$quietOwner] = ownerWithShop();
    [$optedOut, $busyShop] = ownerWithShop();
    $busyShop->update(['settings' => ['morning_summary' => false]]);
    inShop($busyShop, fn () => Order::factory()->create(['shop_id' => $busyShop->id, 'status' => OrderStatus::New]));

    $this->artisan('shops:morning-summary')->assertSuccessful();

    Notification::assertNotSentTo([$quietOwner, $optedOut], MorningSummaryNotification::class);
    Notification::assertNothingSentTo(new AnonymousNotifiable);
});

it('lets the owner turn the morning summary off and on from Shop details', function () {
    [$owner, $shop] = ownerWithShop();
    expect($shop->wantsMorningSummary())->toBeTrue();

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'morning_summary' => false])->assertSessionHasNoErrors();
    expect($shop->fresh()->wantsMorningSummary())->toBeFalse();

    $this->put('/settings/shop', ['name' => $shop->name])->assertSessionHasNoErrors();
    expect($shop->fresh()->wantsMorningSummary())->toBeFalse();

    $this->put('/settings/shop', ['name' => $shop->name, 'morning_summary' => true])->assertSessionHasNoErrors();
    expect($shop->fresh()->wantsMorningSummary())->toBeTrue();
});

it('comes at the hour and with the parts the owner picked', function () {
    Notification::fake();
    [$owner, $shop] = ownerWithShop();
    inShop($shop, function () use ($shop): void {
        Order::factory()->create(['shop_id' => $shop->id, 'status' => OrderStatus::New, 'created_at' => now()->subDay()->setTime(14, 0)]);
        ChatConversation::factory()->create(['shop_id' => $shop->id]);
    });

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'morning_summary_hour' => 7, 'morning_summary_topics' => ['chats']])->assertSessionHasNoErrors();

    $this->artisan('shops:morning-summary')->assertSuccessful();
    Notification::assertNothingSent();

    $this->travelTo(Carbon::parse('2026-12-04 07:10:00', 'Asia/Tbilisi'));
    $this->artisan('shops:morning-summary')->assertSuccessful();
    Notification::assertSentTo($owner, MorningSummaryNotification::class, fn (MorningSummaryNotification $notification): bool => MorningSummaryNotification::lines($notification->toArray($owner)) === ['1 chat is waiting for your answer']);

    $this->put('/settings/shop', ['name' => $shop->name])->assertSessionHasNoErrors();
    expect($shop->fresh()->morningSummaryHour())->toBe(7)->and($shop->fresh()->morningSummaryTopics())->toBe(['chats']);
});

it('refuses an hour outside the morning, unknown parts and an empty choice', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'morning_summary_hour' => 20, 'morning_summary_topics' => ['weather']])->assertSessionHasErrors(['morning_summary_hour', 'morning_summary_topics.0']);
    $this->put('/settings/shop', ['name' => $shop->name, 'morning_summary_topics' => []])->assertSessionHasErrors('morning_summary_topics');
});

it('shows the summary as it stands now on Shop details, with links', function () {
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => Order::factory()->create(['shop_id' => $shop->id, 'status' => OrderStatus::New]));

    $this->actingAs($owner)->get('/settings/shop')->assertInertia(fn (Assert $page) => $page
        ->where('details.morningSummaryHour', 9)
        ->where('summaryRows.0', ['topic' => 'orders', 'text' => '1 new order to confirm', 'url' => route('orders.index', ['status' => 'new'])])
        ->where('summaryRows.1.topic', 'yesterday'));

    $this->get(route('orders.index', ['status' => 'new']))->assertOk();
    $this->get(route('products.index', ['stock' => 'out']))->assertOk();
});
