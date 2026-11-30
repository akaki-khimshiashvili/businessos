<?php

use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\StockRequest;
use App\Notifications\BackInStockNotification;
use App\Services\Notifications\NotificationPresenter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Buyers who ask for a sold-out size are noted; when it is back in stock, the team hears who to write to.
*/

/**
 * A dress with M sold out and L in stock.
 *
 * @return array{0: Product, 1: ProductVariant, 2: ProductVariant}
 */
function dressWithSoldOutM(Shop $shop): array
{
    return inShop($shop, function () use ($shop) {
        $dress = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი საღამოს კაბა']);
        $m = ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $dress->id, 'size' => 'M', 'color' => null, 'stock_qty' => 0]);
        $l = ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $dress->id, 'size' => 'L', 'color' => null, 'stock_qty' => 4]);

        return [$dress, $m, $l];
    });
}

/**
 * A chat whose order so far is this item and size.
 */
function chatWanting(Shop $shop, Product $product, ?string $size, ?string $color = null): ChatConversation
{
    return inShop($shop, fn () => ChatConversation::factory()->create([
        'shop_id' => $shop->id,
        'extracted' => ['phone' => null, 'city' => null, 'address' => null, 'items' => [['productId' => $product->id, 'name' => $product->name, 'size' => $size, 'color' => $color, 'quantity' => 1]]],
    ]));
}

it('notes buyers who want a sold-out size, once per chat, and not the sizes in stock', function () {
    [, $shop] = ownerWithShop();
    [$dress, $m] = dressWithSoldOutM($shop);

    $wantsM = chatWanting($shop, $dress, 'm');
    chatWanting($shop, $dress, 'L');
    // The same buyer's order is worked out again as they keep writing.
    $wantsM->update(['extracted' => [...$wantsM->extracted, 'phone' => '+995592159966']]);

    $requests = inShop($shop, fn () => StockRequest::all());
    expect($requests)->toHaveCount(1)
        ->and($requests[0])->product_variant_id->toBe($m->id)->chat_conversation_id->toBe($wantsM->id)->restocked_at->toBeNull();
});

it('does not guess the size when the buyer has not said which one of several', function () {
    [, $shop] = ownerWithShop();
    [$dress] = dressWithSoldOutM($shop);

    chatWanting($shop, $dress, null);

    expect(inShop($shop, fn () => StockRequest::count()))->toBe(0);
});

it('tells the team once when the size is back, with how many buyers asked', function () {
    Notification::fake();
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    [$dress, $m] = dressWithSoldOutM($shop);
    chatWanting($shop, $dress, 'M');
    chatWanting($shop, $dress, 'M');

    inShop($shop, fn () => $m->update(['stock_qty' => 5]));

    Notification::assertSentTo([$owner, $staff], BackInStockNotification::class, function (BackInStockNotification $notification) use ($owner): bool {
        $item = app(NotificationPresenter::class)->present('n1', $notification->toArray($owner), null, Carbon::now());

        return $item['title'] === 'შავი საღამოს კაბა (M) is back in stock'
            && $item['body'] === '2 buyers asked for it. Write to them now.'
            && str_ends_with($item['url'], '#waiting');
    });
    expect(inShop($shop, fn () => StockRequest::query()->whereNull('restocked_at')->count()))->toBe(0);

    // More stock later: nobody new is waiting, so no second alert.
    inShop($shop, fn () => $m->update(['stock_qty' => 0]));
    inShop($shop, fn () => $m->update(['stock_qty' => 3]));
    Notification::assertSentToTimes($owner, BackInStockNotification::class, 1);
});

it('lists the waiting buyers on the product page, and the team can take one off the list', function () {
    [$owner, $shop] = ownerWithShop();
    [$dress] = dressWithSoldOutM($shop);
    $chat = chatWanting($shop, $dress, 'M');
    $customer = inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'ნინო ბერიძე']));
    $chat->update(['customer_id' => $customer->id, 'extracted' => [...$chat->extracted, 'phone' => '+995592159966']]);
    $request = inShop($shop, fn () => StockRequest::sole());

    $this->actingAs($owner)->get("/products/{$dress->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->has('waiting', 1)
        ->where('waiting.0.buyer', 'ნინო ბერიძე')
        ->where('waiting.0.variant', 'M')
        ->where('waiting.0.back', false)
        ->where('waiting.0.chatUrl', route('inbox.show', $chat->id)));

    $this->delete("/stock-requests/{$request->id}")->assertRedirect();
    expect(inShop($shop, fn () => StockRequest::count()))->toBe(0);

    [$stranger] = ownerWithShop();
    $again = inShop($shop, fn () => StockRequest::factory()->create(['shop_id' => $shop->id, 'product_id' => $dress->id, 'product_variant_id' => $request->product_variant_id, 'chat_conversation_id' => $chat->id]));
    $this->actingAs($stranger)->delete("/stock-requests/{$again->id}")->assertNotFound();
});
