<?php

use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Service;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Models\User;

it('makes the demo barbershop and can run again without doubling anything', function () {
    $this->artisan('demo:appointments', ['--password' => 'secret-pass-1'])->assertSuccessful();
    $this->artisan('demo:appointments')->assertSuccessful();

    $shop = Shop::query()->where('name', 'Sharp Barbers')->sole();

    expect($shop->business_type->value)->toBe('appointments')
        ->and($shop->appointmentKind()->value)->toBe('barbershop')
        ->and($shop->booking_page_enabled)->toBeTrue()
        ->and($shop->booking_slug)->not->toBeNull()
        ->and(User::query()->where('email', 'barber@businessos.test')->count())->toBe(1)
        ->and(inShop($shop, fn () => Doctor::query()->count()))->toBe(3)
        ->and(inShop($shop, fn () => Service::query()->count()))->toBe(count($shop->appointmentKind()->exampleServices()))
        ->and(inShop($shop, fn () => Appointment::query()->count()))->toBeGreaterThan(5)
        ->and(inShop($shop, fn () => ShopWebsite::query()->count()))->toBe(1);
});

it('makes a demo of another kind and refuses an unknown one', function () {
    $this->artisan('demo:appointments', ['--kind' => 'tattoo', '--password' => 'secret-pass-1'])->assertSuccessful();
    $this->artisan('demo:appointments', ['--kind' => 'nonsense'])->assertFailed();

    expect(Shop::query()->get()->contains(fn (Shop $shop): bool => $shop->appointmentKind()->value === 'tattoo'))->toBeTrue();
});
