<?php

use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\OnwayAccount;
use App\Models\Shop;
use App\Services\Onway\OnwayClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
| Onway's courier fee is always paid by the shop owner: cash on delivery is billed by invoice, never to the buyer.
*/

function invoiceAccount(Shop $shop, ?bool $invoice): OnwayAccount
{
    return inShop($shop, fn () => OnwayAccount::factory()->create(['shop_id' => $shop->id, 'username' => 'nino-shop', 'api_key' => 'secret-key-123', 'invoice_enabled' => $invoice]));
}

it('bills a cash on delivery order to the shop by invoice and asks the buyer only for the order total', function () {
    Http::fake(['onway.ge/*' => Http::response(['tracking' => 'OW1'])]);
    [$owner, $shop] = ownerWithShop();
    invoiceAccount($shop, true);
    $order = onwayOrder($shop);

    $this->actingAs($owner)->post("/orders/{$order->id}/onway", ['weight' => '1']);

    Http::assertSent(fn (Request $request): bool => $request['payment'] === 3
        && $request['payer'] === 3
        && $request['order_price'] === '96.00'
        && $request['receiver_shipprice_pay'] === 0);
});

it('sends a cash on delivery order when invoicing was never checked', function () {
    Http::fake(['onway.ge/*' => Http::response(['tracking' => 'OW1'])]);
    [$owner, $shop] = ownerWithShop();
    invoiceAccount($shop, null);
    $order = onwayOrder($shop);

    $this->actingAs($owner)->post("/orders/{$order->id}/onway", ['weight' => '1'])->assertSessionHas('inertia.flash_data.success');

    Http::assertSent(fn (Request $request): bool => $request['payment'] === 3 && $request['payer'] === 3);
});

it('refuses a cash on delivery order when the account has no invoice billing', function () {
    Http::fake();
    [$owner, $shop] = ownerWithShop();
    invoiceAccount($shop, false);
    $order = onwayOrder($shop);

    $this->actingAs($owner)->post("/orders/{$order->id}/onway", ['weight' => '1'])
        ->assertSessionHasErrors(['onway' => __('Onway.ge needs invoice billing for cash on delivery orders. Ask Onway to enable invoice payment for your account, then test the connection again.')]);

    Http::assertNothingSent();
    expect(inShop($shop, fn () => $order->fresh()->tracking_number))->toBeNull();
});

it('sends a paid order with the sender paying, or by invoice when the account has it', function (?bool $invoice, int $expected) {
    Http::fake(['onway.ge/*' => Http::response(['tracking' => 'OW1'])]);
    [$owner, $shop] = ownerWithShop();
    invoiceAccount($shop, $invoice);
    $order = onwayOrder($shop, ['payment_type' => PaymentType::BankTransfer, 'payment_status' => PaymentStatus::Paid]);

    $this->actingAs($owner)->post("/orders/{$order->id}/onway", ['weight' => '1']);

    Http::assertSent(fn (Request $request): bool => $request['payment'] === $expected
        && $request['payer'] === $expected
        && $request['receiver_shipprice_pay'] === 0
        && ! array_key_exists('order_price', $request->data()));
})->with([[null, 1], [false, 1], [true, 3]]);

it('reads Onway’s invoice answer defensively', function (mixed $answer, ?bool $expected) {
    Http::fake(['onway.ge/*' => Http::response($answer)]);
    [, $shop] = ownerWithShop();
    $account = invoiceAccount($shop, null);

    expect(OnwayClient::for($account)->invoiceEnabled())->toBe($expected);
})->with([
    'invoice flag' => [['invoice' => 1], true],
    'enabled string' => [['enabled' => '1'], true],
    'success true' => [['success' => true], true],
    'inside data' => [['data' => ['invoice' => true]], true],
    'bare true' => ['true', true],
    'bare 1' => ['1', true],
    'explicit zero' => [['invoice' => 0], false],
    'zero string' => [['invoice' => '0'], false],
    'bare false' => ['false', false],
    'unknown shape' => [['hello' => 'world'], null],
    'unknown status text' => [['status' => 'ok'], null],
]);

it('treats a failing invoice check as not known', function () {
    Http::fake(['onway.ge/*' => Http::response('boom', 500)]);
    [, $shop] = ownerWithShop();

    expect(OnwayClient::for(invoiceAccount($shop, null))->invoiceEnabled())->toBeNull();
});

it('stores the invoice answer when the connection is tested', function (array $answer, ?bool $expected) {
    Http::fake([
        'onway.ge/index.php?route=api/order/getuserinvoice' => Http::response($answer),
        'onway.ge/*' => Http::response(['cod' => 1]),
    ]);
    [$owner, $shop] = ownerWithShop();
    invoiceAccount($shop, null);

    $this->actingAs($owner)->post('/settings/delivery/test')->assertSessionHas('inertia.flash_data.success');

    expect(inShop($shop, fn () => OnwayAccount::query()->first()->invoice_enabled))->toBe($expected);
})->with([[['invoice' => 1], true], [['invoice' => 0], false], [['what' => 'ever'], null]]);
