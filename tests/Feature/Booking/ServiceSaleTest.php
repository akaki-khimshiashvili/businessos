<?php

use App\Enums\WebsiteTemplate;
use App\Models\Appointment;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Models\User;
use App\Services\Assistant\AppointmentsPrompt;
use App\Services\Assistant\ClinicPrompt;
use App\Services\Website\ClinicSiteBundle;
use Inertia\Testing\AssertableInertia as Assert;

function saleInput(mixed $price, mixed $sale): array
{
    return ['name' => 'Check-up', 'price' => $price, 'sale_price' => $sale, 'duration_minutes' => 30];
}

it('lets the owner put a service on sale and end it again', function () {
    [$shop, $service] = publicClinic();
    $this->actingAs(User::factory()->owner($shop)->create());

    $this->put(route('services.update', $service), saleInput('50', '40'))->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $service->fresh()->currentPrice()))->toBe(4000);
    $this->get(route('services.index'))->assertInertia(fn (Assert $page) => $page->where('services.0.salePrice', 4000)->where('services.0.price', 5000));

    $this->put(route('services.update', $service), saleInput('50', ''))->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => $service->fresh()->sale_price))->toBeNull();
});

it('refuses a sale that is not below the price, or has no price', function (mixed $price, mixed $sale) {
    [$shop, $service] = publicClinic();

    $this->actingAs(User::factory()->owner($shop)->create())->put(route('services.update', $service), saleInput($price, $sale))->assertSessionHasErrors('sale_price');
})->with([['50', '50'], ['50', '60'], ['', '10'], ['50', 'cheap']]);

it('keeps the sale out of everyone else’s hands', function (string $who) {
    [$shop, $service, $doctor] = publicClinic();
    $this->actingAs($who === 'doctor' ? doctorUser($doctor) : staffOf($shop));

    $this->put(route('services.update', $service), saleInput('50', '1'))->assertForbidden();
})->with(['doctor', 'staff']);

it('shows the sale price for every doctor on the booking page and books at it', function () {
    [$shop, $service, $doctor] = publicClinic();
    $senior = clinicDoctor($shop, [$service]);
    inShop($shop, function () use ($service, $senior): void {
        $senior->services()->updateExistingPivot($service->id, ['price' => 9000]);
        $service->update(['sale_price' => 4000]);
    });

    $this->get('/book/smile')->assertInertia(fn (Assert $page) => $page
        ->where('services.0.price', 4000)->where('services.0.wasPrice', 5000)
        ->where('services.0.offers.0.price', 4000)->where('services.0.offers.0.wasPrice', 5000)
        ->where('services.0.offers.1.price', 4000)->where('services.0.offers.1.wasPrice', 9000));
    $this->postJson('/book/smile/appointments', bookingPayload($service, ['doctor_id' => $senior->id]))->assertCreated();

    expect(inShop($shop, fn () => Appointment::query()->sole()->price))->toBe(4000)
        ->and(inShop($shop, fn () => $doctor->priceFor($service->fresh())))->toBe(4000);
});

it('tells the assistant about the sale, and stops when it ends', function (string $business, string $prompt) {
    [$shop, $service] = publicClinic();
    $shop->update(['business_type' => $business, 'settings' => [...$shop->settings, ...($business === 'appointments' ? ['appointment_kind' => 'barbershop'] : [])]]);
    $shop = Shop::findOrFail($shop->id);
    inShop($shop, fn () => $service->update(['sale_price' => 4000]));

    $said = inShop($shop, fn (): string => app($prompt)->instructions($shop, true));
    expect($said)->toContain('40 ₾', 'ON SALE now (regular price 50 ₾)');

    inShop($shop, fn () => $service->update(['sale_price' => null]));
    expect(inShop($shop, fn (): string => app($prompt)->instructions($shop, true)))->not->toContain('ON SALE');
})->with([['clinic', ClinicPrompt::class], ['appointments', AppointmentsPrompt::class]]);

it('puts the sale on the website, on the next load and without publishing again', function () {
    [$shop, $service] = publicClinic();
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'template' => WebsiteTemplate::Clinic, 'subdomain' => 'smile-clinic']);
    $html = fn (): string => app(ClinicSiteBundle::class)->catalogHtml($website);

    expect($html())->toContain('50 ₾')->not->toContain('row-was');

    inShop($shop, fn () => $service->update(['sale_price' => 4000]));
    expect($html())->toContain('<s class="row-was">50 ₾</s>', '40 ₾', 'row-sale');

    inShop($shop, fn () => $service->update(['sale_price' => null, 'price' => 6000]));
    expect($html())->toContain('60 ₾')->not->toContain('row-was');
});
