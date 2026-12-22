<?php

use App\Models\Shop;
use App\Support\Terms;
use Tests\TestCase;

uses(TestCase::class);

function termsShop(string $state): Shop
{
    return Shop::factory()->{$state}()->make();
}

it('swaps the clinic words for everyday ones in English, keeping the capital letter', function () {
    $terms = Terms::forShop(termsShop('appointments'));

    expect($terms->apply('The doctor will see the patient. Doctors and clinics. Patients wait at the Clinic.'))
        ->toBe('The specialist will see the client. Specialists and businesses. Clients wait at the Business.');
});

it('swaps the Georgian stems so the endings stay right', function () {
    $terms = Terms::forShop(termsShop('appointments'));

    expect($terms->apply('ექიმი და პაციენტები კლინიკაში'))->toBe('სპეციალისტი და კლიენტები ბიზნესში');
});

it('leaves a clinic, a shop and no shop untouched', function () {
    $text = 'The doctor sees the patient at the clinic. ექიმი';

    expect(Terms::forShop(termsShop('clinic'))->apply($text))->toBe($text)
        ->and(Terms::forShop(termsShop('responder'))->apply($text))->toBe($text)
        ->and(Terms::forShop(null)->apply($text))->toBe($text)
        ->and(Terms::forShop(termsShop('appointments'))->isActive())->toBeTrue();
});

it('keeps :placeholders and the shop name intact when it translates', function () {
    $terms = Terms::forShop(termsShop('appointments'));

    expect($terms->t('Your visit at :clinic is confirmed', ['clinic' => 'Clinic X']))->toBe('Your visit at Clinic X is confirmed')
        ->and($terms->apply('Hello :patient, :doctor'))->toBe('Hello :patient, :doctor');
});
