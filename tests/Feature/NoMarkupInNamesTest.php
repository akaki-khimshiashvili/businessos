<?php

use App\Models\Customer;
use App\Models\Doctor;
use App\Models\KnowledgeEntry;
use App\Models\Product;
use App\Models\Service;

const MARKUP_PAYLOAD = '<img src=x onerror=window.__x=1><script>window.__y=1</script>';

it('refuses markup in a service name or category but takes a Georgian name', function () {
    [$owner, $shop] = bookingClinic();
    $this->actingAs($owner);

    $this->post(route('services.store'), ['name' => MARKUP_PAYLOAD, 'duration_minutes' => 30])->assertSessionHasErrors('name');
    $this->post(route('services.store'), ['name' => 'Cleaning', 'category' => '<b>Dental</b>', 'duration_minutes' => 30])->assertSessionHasErrors('category');
    expect(inShop($shop, fn () => Service::query()->count()))->toBe(0);

    $this->post(route('services.store'), ['name' => 'კბილის გაწმენდა 💈', 'duration_minutes' => 30])->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => Service::query()->count()))->toBe(1);
});

it('says why in plain words', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->post(route('customers.store'), ['name' => '<b>x</b>'])
        ->assertSessionHasErrors(['name' => 'Please use plain text, without < > or code.']);
});

it('refuses markup in a specialist name and specialty', function () {
    [$owner, $shop] = bookingClinic();
    $this->actingAs($owner);

    $this->post(route('doctors.store'), ['name' => MARKUP_PAYLOAD, 'color' => 'green'])->assertSessionHasErrors('name');
    $this->post(route('doctors.store'), ['name' => 'Dr A', 'specialty' => '<i>x</i>', 'color' => 'green'])->assertSessionHasErrors('specialty');
    expect(inShop($shop, fn () => Doctor::query()->count()))->toBe(0);

    $this->post(route('doctors.store'), ['name' => 'დოქტორი ნინო', 'color' => 'green'])->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => Doctor::query()->count()))->toBe(1);
});

it('refuses markup in a client name, and keeps it as a note', function () {
    [$owner, $shop] = bookingClinic();
    $service = clinicService($shop);
    $doctor = clinicDoctor($shop, [$service]);
    $this->actingAs($owner);
    $visit = ['doctor_id' => $doctor->id, 'service_id' => $service->id, 'date' => '2026-12-15', 'time' => '11:00', 'patient_phone' => '555 12 34 56'];

    $this->post(route('appointments.store'), [...$visit, 'patient_name' => MARKUP_PAYLOAD])->assertSessionHasErrors('patient_name');

    $this->post(route('appointments.store'), [...$visit, 'patient_name' => 'ნინო ბერიძე', 'note' => MARKUP_PAYLOAD])->assertSessionHasNoErrors();
});

it('refuses markup in a customer name', function () {
    [$owner, $shop] = ownerWithShop();
    $this->actingAs($owner);

    $this->post(route('customers.store'), ['name' => MARKUP_PAYLOAD, 'phone' => '555 12 34 57'])->assertSessionHasErrors('name');
    expect(inShop($shop, fn () => Customer::query()->count()))->toBe(0);

    $this->post(route('customers.store'), ['name' => 'ნინო', 'phone' => '555 12 34 57'])->assertSessionHasNoErrors();
});

it('refuses markup in the shop name, city and address', function () {
    [$owner] = ownerWithShop();
    $this->actingAs($owner);
    $good = ['name' => 'Café & Co', 'city' => 'Tbilisi', 'address' => 'Tbilisi, 12/3'];

    $this->put(route('settings.shop.update'), [...$good, 'name' => MARKUP_PAYLOAD])->assertSessionHasErrors('name');
    $this->put(route('settings.shop.update'), [...$good, 'city' => '<b>x</b>'])->assertSessionHasErrors('city');
    $this->put(route('settings.shop.update'), [...$good, 'address' => "a\nb"])->assertSessionHasErrors('address');
    $this->put(route('settings.shop.update'), $good)->assertSessionHasNoErrors();
});

it('refuses markup in a product name, category and option', function () {
    [$owner, $shop] = ownerWithShop();
    $this->actingAs($owner);

    $this->post(route('products.store'), ['name' => MARKUP_PAYLOAD, 'sell_price' => '10', 'variants' => [['size' => '40', 'color' => '', 'stock_qty' => 1]]])->assertSessionHasErrors('name');
    $this->post(route('products.store'), ['name' => 'Shoes', 'category' => '<b>x</b>', 'sell_price' => '10', 'variants' => [['size' => '40', 'color' => '', 'stock_qty' => 1]]])->assertSessionHasErrors('category');
    $this->post(route('products.store'), ['name' => 'Shoes', 'sell_price' => '10', 'variants' => [['size' => '<i>', 'color' => '', 'stock_qty' => 1]]])->assertSessionHasErrors('variants.0.size');
    expect(inShop($shop, fn () => Product::query()->count()))->toBe(0);

    $this->post(route('products.store'), ['name' => 'ქუდი "Nino"', 'sell_price' => '10', 'variants' => [['size' => '40', 'color' => '', 'stock_qty' => 1]]])->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => Product::query()->count()))->toBe(1);
});

it('refuses markup in a knowledge title but allows it escaped in the answer', function () {
    [$owner, $shop] = bookingClinic();
    $this->actingAs($owner);

    $this->post(route('knowledge.store'), ['title' => MARKUP_PAYLOAD, 'body' => 'Open daily.'])->assertSessionHasErrors('title');
    expect(inShop($shop, fn () => KnowledgeEntry::query()->count()))->toBe(0);

    $this->post(route('knowledge.store'), ['title' => 'პარკინგი', 'body' => 'a < b'])->assertSessionHasNoErrors();
    expect(inShop($shop, fn () => KnowledgeEntry::query()->count()))->toBe(1);
});

it('refuses markup in a support subject', function () {
    [$owner] = ownerWithShop();
    $this->actingAs($owner);

    $this->post(route('support.store'), ['category' => 'question', 'subject' => MARKUP_PAYLOAD, 'body' => 'Hello'])->assertSessionHasErrors('subject');
});
