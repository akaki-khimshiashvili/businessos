<?php

use App\Enums\PaymentType;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\ProductVariant;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The owner chooses how buyers can pay (the AI assistant offers exactly these), and an order made from a chat
| starts with the way the buyer chose.
*/

it('saves how the shop accepts payment, kept in the order shown', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/shop', [
        'name' => $shop->name,
        'payment_methods' => ['prepaid_link', 'cod', 'bank_transfer'],
        'payment_details' => 'TBC: GE00TB0000000000000000',
        'payment_link' => 'https://pay.example.ge/ninos',
    ])->assertSessionHasNoErrors();

    $shop->refresh();
    expect($shop->paymentMethods())->toBe([PaymentType::Cod, PaymentType::PrepaidLink, PaymentType::BankTransfer])
        ->and($shop->paymentLink())->toBe('https://pay.example.ge/ninos');

    $this->get('/settings/shop')->assertInertia(fn (Assert $page) => $page
        ->where('details.paymentMethods', ['cod', 'prepaid_link', 'bank_transfer'])
        ->where('details.paymentLink', 'https://pay.example.ge/ninos'));
});

it('needs bank details to accept bank transfers, at least one way to pay, and a real https link', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'payment_methods' => ['bank_transfer'], 'payment_details' => ''])
        ->assertSessionHasErrors('payment_details');
    $this->put('/settings/shop', ['name' => $shop->name, 'payment_methods' => []])->assertSessionHasErrors('payment_methods');
    $this->put('/settings/shop', ['name' => $shop->name, 'payment_methods' => ['bitcoin']])->assertSessionHasErrors('payment_methods.0');
    $this->put('/settings/shop', ['name' => $shop->name, 'payment_methods' => ['prepaid_link'], 'payment_link' => 'javascript:alert(1)'])->assertSessionHasErrors('payment_link');
});

it('leaves the payment choice alone when a form does not send it, and has sensible defaults', function () {
    [$owner, $shop] = ownerWithShop();
    expect($shop->paymentMethods())->toBe([PaymentType::Cod]);

    $shop->update(['settings' => ['payment_details' => 'TBC: GE00TB0000000000000000']]);
    expect($shop->fresh()->paymentMethods())->toBe([PaymentType::BankTransfer, PaymentType::Cod]);

    $shop->update(['settings' => [...$shop->settings, 'payment_methods' => ['cash']]]);
    $this->actingAs($owner)->put('/settings/shop', ['name' => 'ახალი სახელი', 'payment_details' => 'TBC: GE00TB0000000000000000'])->assertSessionHasNoErrors();

    expect($shop->fresh()->paymentMethods())->toBe([PaymentType::Cash]);
});

it('starts an order made from a chat with the way the buyer chose to pay', function () {
    [$owner, $shop] = ownerWithShop();
    $chat = inShop($shop, function () use ($shop) {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი საღამოს კაბა', 'sell_price' => 12000]);
        ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'size' => 'M', 'color' => null, 'stock_qty' => 3]);

        return ChatConversation::factory()->create(['shop_id' => $shop->id, 'extracted' => [
            'phone' => '+995592159966', 'city' => 'თბილისი', 'address' => 'ჭავჭავაძის 1',
            'items' => [['productId' => $product->id, 'name' => $product->name, 'size' => 'M', 'color' => null, 'quantity' => 1]],
            'payment' => 'bank_transfer', 'source' => 'assistant',
        ]]);
    });

    $this->actingAs($owner)->get('/orders/new?chat='.$chat->id)->assertInertia(fn (Assert $page) => $page
        ->where('draft.paymentType', 'bank_transfer')
        ->where('draft.items.0.name', 'შავი საღამოს კაბა'));
});

it('starts a pickup order from a chat without a courier, delivery fee or address', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['delivery_fee' => 600]]);
    $chat = inShop($shop, fn () => ChatConversation::factory()->create(['shop_id' => $shop->id, 'extracted' => [
        'phone' => '+995592159966', 'city' => 'თბილისი', 'address' => 'ჭავჭავაძის 1', 'items' => [],
        'delivery' => 'pickup', 'payment' => 'cash', 'source' => 'assistant',
    ]]));

    $this->actingAs($owner)->get('/orders/new?chat='.$chat->id)->assertInertia(fn (Assert $page) => $page
        ->where('draft.paymentType', 'cash')
        ->where('draft.deliveryFee', '0')
        ->where('draft.courier', null)
        ->where('draft.address', '')
        ->where('draft.note', 'The buyer collects it in person.'));
});

it('saves whether the shop takes returns, with its conditions, and keeps them when a form leaves them out', function () {
    [$owner, $shop] = ownerWithShop();
    expect($shop->acceptsReturns())->toBeTrue()->and($shop->returnPolicy())->toBeNull();

    $this->actingAs($owner)->put('/settings/shop', ['name' => $shop->name, 'accepts_returns' => false, 'return_policy' => '  ნივთი კურიერთანვე შეამოწმეთ. '])
        ->assertSessionHasNoErrors();

    expect($shop->fresh())->acceptsReturns()->toBeFalse()->returnPolicy()->toBe('ნივთი კურიერთანვე შეამოწმეთ.');
    $this->get('/settings/shop')->assertInertia(fn (Assert $page) => $page
        ->where('details.acceptsReturns', false)
        ->where('details.returnPolicy', 'ნივთი კურიერთანვე შეამოწმეთ.'));

    $this->put('/settings/shop', ['name' => $shop->name])->assertSessionHasNoErrors();
    expect($shop->fresh()->acceptsReturns())->toBeFalse();

    $this->put('/settings/shop', ['name' => $shop->name, 'accepts_returns' => true, 'return_policy' => ''])->assertSessionHasNoErrors();
    expect($shop->fresh())->acceptsReturns()->toBeTrue()->returnPolicy()->toBeNull();
    $this->put('/settings/shop', ['name' => $shop->name, 'accepts_returns' => true, 'return_policy' => str_repeat('a', 601)])->assertSessionHasErrors('return_policy');
});
