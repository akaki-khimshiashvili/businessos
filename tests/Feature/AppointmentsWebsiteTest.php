<?php

use App\Enums\AppointmentKind;
use App\Enums\WebsiteTemplate;
use App\Models\Doctor;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Models\User;
use App\Services\Website\ClinicSiteBundle;
use Carbon\CarbonImmutable;

/*
| An appointments business (barbershop, salon, studio...) publishes the clinic's four booking designs, in everyday
| words: services by category, a team instead of doctors, a kind-aware tagline, and no medical vocabulary.
*/

/**
 * A barbershop with a haircut, a beard trim and one barber.
 *
 * @return array{0: User, 1: Shop}
 */
function barbershopSite(AppointmentKind $kind = AppointmentKind::Barbershop): array
{
    test()->travelTo(CarbonImmutable::parse('2026-12-14 08:00', 'Asia/Tbilisi'));

    $shop = Shop::factory()->create([
        'name' => 'Sharp Barbers',
        'business_type' => 'appointments',
        'country' => 'US',
        'phone' => '+995322000000',
        'address' => 'Rustaveli 1',
        'booking_slug' => 'sharp',
        'booking_page_enabled' => true,
        'settings' => ['appointment_kind' => $kind->value, 'booking' => [
            'hours' => array_map(fn (int $day): array => ['weekday' => $day, 'start' => '10:00', 'end' => '18:00'], range(1, 6)),
        ]],
    ]);
    $owner = User::factory()->owner($shop)->create();
    $haircut = clinicService($shop, 30, ['name' => 'Haircut', 'price' => 2500, 'category' => 'Hair']);
    $beard = clinicService($shop, 20, ['name' => 'Beard trim', 'price' => 1500, 'category' => 'Beard']);
    clinicDoctor($shop, [$haircut, $beard], ['name' => 'Nika', 'specialty' => 'Master barber']);

    return [$owner, $shop->refresh()];
}

/**
 * What a visitor reads and what is announced to them: the text, plus the words kept in attributes. Style, script and
 * class names are not words.
 */
function visibleWords(string $html): string
{
    $body = preg_replace('#<(style|script)\b.*?</\1>#si', ' ', $html) ?? '';
    preg_match_all('/\b(?:data-t-[a-z]+|placeholder|aria-label|content|alt|title)="([^"]*)"/i', $body, $attributes);
    // The booking sheet's lines: the keys are the clinic's English, the values are what the visitor reads.
    $sheet = preg_match('/\bdata-i18n="([^"]*)"/', $body, $found) === 1 ? array_values((array) json_decode(html_entity_decode($found[1], ENT_QUOTES), true)) : [];

    return html_entity_decode(strip_tags($body).' '.implode(' ', $attributes[1]).' '.implode(' ', $sheet), ENT_QUOTES);
}

it('writes an appointments site with services, a team and the kind\'s tagline in every design and no medical words', function (WebsiteTemplate $design) {
    [, $shop] = barbershopSite();
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'template' => $design, 'subdomain' => 'sharp-barbers', 'settings' => []]);

    $html = app(ClinicSiteBundle::class)->page($website, live: false);
    $words = visibleWords($html);

    expect($words)->toContain('Haircut', 'Beard trim', 'Hair', 'Beard', 'Our team', 'Nika', 'Master barber')
        ->toContain(AppointmentKind::Barbershop->tagline())
        ->and($html)->toContain(route('book.show', 'sharp'))
        ->and(preg_match('/\b(doctors?|patients?|clinics?|health)\b/i', $words))->toBe(0);
})->with(WebsiteTemplate::clinicOptions());

it('uses the owner\'s own tagline over the kind\'s', function () {
    [, $shop] = barbershopSite(AppointmentKind::Tattoo);
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'template' => WebsiteTemplate::Clinic, 'subdomain' => 'ink', 'settings' => ['words' => ['tagline' => 'Ink that lasts']]]);

    $words = visibleWords(app(ClinicSiteBundle::class)->page($website, live: false));

    expect($words)->toContain('Ink that lasts')->not->toContain(AppointmentKind::Tattoo->tagline());

    $website->update(['settings' => []]);

    expect(visibleWords(app(ClinicSiteBundle::class)->page($website->refresh(), live: false)))->toContain(AppointmentKind::Tattoo->tagline());
});

it('leaves out the team section when nobody takes bookings yet', function () {
    [, $shop] = barbershopSite();
    inShop($shop, fn () => Doctor::query()->delete());
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'template' => WebsiteTemplate::Clinic, 'subdomain' => 'sharp-barbers', 'settings' => []]);

    $html = app(ClinicSiteBundle::class)->page($website, live: false);

    expect($html)->not->toContain('id="doctors"')->and(visibleWords($html))->not->toContain('Our team');
});

it('keeps the clinic site\'s wording', function () {
    [, $shop] = bookingClinic();
    $shop->update(['country' => 'US', 'name' => 'Smile', 'booking_slug' => 'smile', 'booking_page_enabled' => true]);
    clinicDoctor($shop, [clinicService($shop, 30, ['name' => 'Check-up'])], ['name' => 'Dr Giorgi']);
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'template' => WebsiteTemplate::Clinic, 'subdomain' => 'smile']);

    $words = visibleWords(app(ClinicSiteBundle::class)->page($website, live: false));

    expect($words)->toContain('Our doctors', 'Choose a doctor', 'Please call the clinic')->not->toContain('Our team');
});

it('shows free services as free, long ones in hours, the owner\'s order and closed days', function () {
    [, $shop] = barbershopSite();
    $service = clinicService($shop, 30, ['name' => 'Zeta trial', 'price' => 0, 'category' => 'Hair']);
    $long = clinicService($shop, 90, ['name' => 'Alpha long', 'price' => 5000, 'category' => 'Hair']);
    Doctor::withoutGlobalScopes()->where('shop_id', $shop->id)->first()->services()->syncWithoutDetaching([$service->id, $long->id]);
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'subdomain' => 'sharp-order', 'settings' => []]);

    $html = app(ClinicSiteBundle::class)->page($website->refresh(), live: false);

    expect($html)->toContain('Free', '1 h 30 min')->not->toContain('>$0<')->not->toContain('>0 ₾<')
        ->and(strpos($html, 'Haircut'))->toBeLessThan(strpos($html, 'Zeta trial'))
        ->and(strpos($html, 'Zeta trial'))->toBeLessThan(strpos($html, 'Alpha long'))
        ->and(visibleWords($html))->toContain('Sunday', 'Closed');
});

it('leaves out the Book buttons while the booking page is switched off', function () {
    [, $shop] = barbershopSite();
    $website = ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'subdomain' => 'sharp-off', 'settings' => []]);

    $on = app(ClinicSiteBundle::class)->page($website, live: false);
    $shop->update(['booking_page_enabled' => false]);
    $off = app(ClinicSiteBundle::class)->page($website->refresh(), live: false);

    expect($on)->toContain('data-service=')->not->toContain('class="no-book"')
        ->and($off)->toContain('class="no-book"')->not->toContain('data-service=')->not->toContain('data-doctor=');
});
