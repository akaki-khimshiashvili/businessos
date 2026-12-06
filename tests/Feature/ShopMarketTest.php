<?php

use App\Enums\OrderStatus;
use App\Models\ChatConversation;
use App\Models\Order;
use App\Models\Shop;
use App\Notifications\MorningSummaryNotification;
use App\Services\Ads\ShopAdvisor;
use App\Support\Daytime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

/*
| Shops outside Georgia: country-aware advice, no Russian, the shop's own clock.
*/

function advisorPrompt(Shop $shop): string
{
    $method = new ReflectionMethod(ShopAdvisor::class, 'instructions');

    return $method->invoke(app(ShopAdvisor::class), 'English', $shop);
}

it('gives Georgian holidays and lari to Georgian shops only', function () {
    [, $georgian] = ownerWithShop();
    [, $american] = ownerWithShop();
    $american->update(['country' => 'US', 'currency' => 'USD']);

    expect(advisorPrompt($georgian->fresh()))->toContain('Tbilisoba', 'Mariamoba', 'GEL')
        ->and(advisorPrompt($american->fresh()))->toContain('United States', 'USD')
        ->not->toContain('Tbilisoba')
        ->not->toContain('Mariamoba')
        ->not->toContain('GEL');
});

it('answers Cyrillic buyers with English templates, never Russian', function () {
    [, $shop] = ownerWithShop();
    $chat = inShop($shop, fn () => ChatConversation::factory()->create(['shop_id' => $shop->id, 'language' => 'ka', 'messages' => [
        ['fromShop' => false, 'text' => 'Здравствуйте, сколько стоит?', 'at' => now()->toIso8601String()],
    ]]));

    expect($chat->buyerLocale())->toBe('en');
});

it('keeps English templates for a foreign shop and Georgian ones for Georgian text', function () {
    [, $shop] = ownerWithShop();
    $shop->update(['country' => 'US', 'currency' => 'USD']);
    $make = fn (string $text) => inShop($shop, fn () => ChatConversation::factory()->create(['shop_id' => $shop->id, 'language' => 'ka', 'messages' => [
        ['fromShop' => false, 'text' => $text, 'at' => now()->toIso8601String()],
    ]]));

    expect($make('gamarjoba')->buyerLocale())->toBe('en')
        ->and($make('გამარჯობა')->buyerLocale())->toBe('ka');
});

it('keeps quiet hours on the shop clock', function () {
    [, $shop] = ownerWithShop();
    $shop->update(['country' => 'US', 'currency' => 'USD', 'timezone' => 'America/New_York']);
    $shop = $shop->fresh();

    // 15:00 UTC is 10:00 in New York (December) and 19:00 in Tbilisi; 02:00 UTC is 21:00 / 06:00.
    expect(Daytime::contains(Carbon::parse('2026-12-03 15:00:00', 'UTC'), $shop))->toBeTrue()
        ->and(Daytime::contains(Carbon::parse('2026-12-03 02:00:00', 'UTC'), $shop))->toBeFalse()
        ->and(Daytime::contains(Carbon::parse('2026-12-03 07:00:00', 'UTC'), $shop))->toBeFalse()
        ->and(Daytime::contains(Carbon::parse('2026-12-03 07:00:00', 'UTC'), $shop->replicate()->forceFill(['timezone' => 'Asia/Tbilisi'])))->toBeTrue();
});

it('sends the morning summary to a shop in the hour its own clock says 9:00', function () {
    Notification::fake();
    [$georgianOwner, $georgian] = ownerWithShop();
    [$newYorkOwner, $newYork] = ownerWithShop();
    $newYork->update(['country' => 'US', 'currency' => 'USD', 'timezone' => 'America/New_York']);

    foreach ([$georgian, $newYork] as $shop) {
        inShop($shop, fn () => Order::factory()->create(['shop_id' => $shop->id, 'status' => OrderStatus::New]));
    }

    // 14:00 UTC: 9:00 in New York, 18:00 in Tbilisi.
    $this->travelTo(Carbon::parse('2026-12-03 14:10:00', 'UTC'));
    $this->artisan('shops:morning-summary')->assertSuccessful();

    Notification::assertSentTo($newYorkOwner, MorningSummaryNotification::class);
    Notification::assertNotSentTo($georgianOwner, MorningSummaryNotification::class);

    // The next hour reaches neither again.
    Notification::fake();
    $this->travelTo(Carbon::parse('2026-12-03 15:10:00', 'UTC'));
    $this->artisan('shops:morning-summary')->assertSuccessful();
    Notification::assertNothingSent();
});
