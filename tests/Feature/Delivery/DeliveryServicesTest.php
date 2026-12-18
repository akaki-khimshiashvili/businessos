<?php

use App\Enums\Courier;
use App\Models\OnwayAccount;
use App\Models\Order;
use App\Models\User;
use App\Services\Delivery\DeliveryException;
use App\Services\Delivery\DeliveryService;
use App\Services\Delivery\DeliveryServices;
use App\Services\Delivery\OnwayDelivery;
use App\Services\Delivery\OwnDelivery;
use App\Services\Onway\OnwayCities;
use Illuminate\Support\Facades\Http;

/*
| The delivery services registry, Onway's city list, and the generic "follow the chosen service's own way" hook.
*/

/**
 * A second delivery service that is not Onway, to prove the generic hook (it borrows Courier::Other).
 */
class FakeDelivery implements DeliveryService
{
    /** @var list<array<string, mixed>> */
    public array $sent = [];

    public function __construct(private bool $fails = false) {}

    public function courier(): Courier
    {
        return Courier::Other;
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function sendsOnCreate(): bool
    {
        return true;
    }

    public function normalizeInput(array $input): array
    {
        return $input;
    }

    public function createRules(): array
    {
        return ['delivery.other.parcel_code' => ['required', 'string', 'max:8'], 'city' => ['required']];
    }

    public function createMessages(): array
    {
        return ['delivery.other.parcel_code.required' => 'Parcel code please.'];
    }

    public function orderOverrides(array $input): array
    {
        return ['note' => 'code '.$input['parcel_code']];
    }

    public function formOptions(): array
    {
        return ['hello' => 'world'];
    }

    public function send(Order $order, User $actor, array $input): Order
    {
        if ($this->fails) {
            throw new DeliveryException('No couriers today.');
        }

        $this->sent[] = $input;
        $order->update(['courier' => Courier::Other, 'tracking_number' => 'FAKE-1']);

        return $order;
    }

    public function cancel(Order $order, User $actor): Order
    {
        return $order;
    }
}

function fakeServiceOrder(array $overrides = []): array
{
    return array_replace([
        'customer' => ['name' => 'ნინო', 'phone' => '', 'instagram_handle' => ''],
        'channel' => 'instagram',
        'items' => [['variant_id' => null, 'name' => 'x', 'qty' => 1, 'unit_price' => '10']],
        'payment_type' => 'cod',
        'courier' => 'other',
        'city' => 'Tbilisi',
        'delivery' => ['other' => ['parcel_code' => 'ABC']],
    ], $overrides);
}

it('finds the service of each courier', function () {
    $services = app(DeliveryServices::class);

    expect($services->for(Courier::Manual))->toBeInstanceOf(OwnDelivery::class)
        ->and($services->for(Courier::Onway))->toBeInstanceOf(OnwayDelivery::class)
        ->and($services->for(Courier::Trackings))->toBeNull();
});

it('offers own delivery always and Onway only when it is connected and complete', function () {
    [, $shop] = ownerWithShop();

    $couriers = fn () => inShop($shop, fn () => array_map(fn (DeliveryService $service): string => $service->courier()->value, app(DeliveryServices::class)->available()));

    expect($couriers())->toBe(['manual']);

    inShop($shop, fn () => OnwayAccount::factory()->create(['shop_id' => $shop->id, 'pickup_city_id' => null]));
    expect($couriers())->toBe(['manual']);

    inShop($shop, fn () => OnwayAccount::query()->update(['pickup_city_id' => 1]));
    expect($couriers())->toBe(['manual', 'onway']);
});

it('matches a typed city to one of Onway’s destinations', function (string $typed, ?int $id) {
    expect(OnwayCities::matchByName($typed)['id'] ?? null)->toBe($id);
})->with([
    'exact' => ['ბათუმი', 2],
    'exact, other case and spaces' => ['  ბათუმი ', 2],
    'the exact name wins over its districts' => ['თბილისი', 1],
    'a district by its own name' => ['წყნეთი', 9],
    'the full district name' => ['თბილისი > კოჯორი', 5],
    'unknown' => ['Atlantis', null],
    'empty' => ['', null],
]);

it('finds a destination by id', function () {
    expect(OnwayCities::find(2)['name'])->toBe('ბათუმი')->and(OnwayCities::find(999999))->toBeNull()->and(OnwayCities::all())->toHaveCount(1598);
});

it('sends Onway the city ids from the form, and refuses an id that is not on Onway’s list', function () {
    Http::fake(['onway.ge/*' => Http::response(['tracking' => 'OW1'])]);
    [$owner, $shop] = ownerWithShop();
    inShop($shop, fn () => OnwayAccount::factory()->create(['shop_id' => $shop->id, 'pickup_city_id' => 4]));
    $payload = onwayCreatePayload(['delivery' => ['onway' => ['city_id' => 9, 'weight' => '1', 'brittle' => false]]]);

    $this->actingAs($owner)->post('/orders', $payload)->assertSessionHasNoErrors();

    Http::assertSent(fn ($request): bool => $request['to_city_id'] === 9 && $request['from_city_id'] === 4);
    // The order carries the Onway name of the city, so the rest of the app keeps working.
    expect(inShop($shop, fn () => Order::query()->sole()->city))->toBe('თბილისი > წყნეთი');

    $this->post('/orders', onwayCreatePayload(['delivery' => ['onway' => ['city_id' => 999999, 'weight' => '1']]]))->assertSessionHasErrors('delivery.onway.city_id');
    $this->post('/orders', onwayCreatePayload(['delivery' => ['onway' => ['weight' => '1']]]))->assertSessionHasErrors('delivery.onway.city_id');
    expect(inShop($shop, fn () => Order::query()->count()))->toBe(1);
});

it('creates an order with own delivery as before, without calling anyone', function () {
    Http::fake();
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/orders', onwayCreatePayload(['courier' => 'manual', 'delivery' => null]))->assertSessionHasNoErrors();

    expect(inShop($shop, fn () => Order::query()->sole()->courier))->toBe(Courier::Manual);
    Http::assertNothingSent();
});

it('follows any registered service’s own rules and sends the order to it', function () {
    $fake = new FakeDelivery;
    app()->instance(DeliveryServices::class, new DeliveryServices([new OwnDelivery, $fake]));
    Http::fake();
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/orders', fakeServiceOrder(['delivery' => ['other' => ['parcel_code' => '']]]))
        ->assertSessionHasErrors(['delivery.other.parcel_code' => 'Parcel code please.']);
    expect(inShop($shop, fn () => Order::count()))->toBe(0);

    $response = $this->post('/orders', fakeServiceOrder());

    $order = inShop($shop, fn () => Order::query()->sole());
    $response->assertRedirect("/orders/{$order->id}")->assertSessionHas('inertia.flash_data.success');
    expect($fake->sent)->toBe([['parcel_code' => 'ABC']])
        ->and($order->tracking_number)->toBe('FAKE-1')
        ->and($order->note)->toBe('code ABC');
    Http::assertNothingSent();
});

it('keeps the order when a registered service refuses it', function () {
    app()->instance(DeliveryServices::class, new DeliveryServices([new OwnDelivery, new FakeDelivery(fails: true)]));
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/orders', fakeServiceOrder())
        ->assertSessionHas('inertia.flash_data.error', fn (string $message): bool => str_contains($message, 'No couriers today.'));

    $order = inShop($shop, fn () => Order::query()->sole());
    expect($order->courier)->toBeNull()->and($order->tracking_number)->toBeNull();
});

it('lists a registered service on the order form with its options', function () {
    app()->instance(DeliveryServices::class, new DeliveryServices([new OwnDelivery, new FakeDelivery]));
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get('/orders/new')->assertInertia(fn ($page) => $page
        ->where('deliveryServices.1.courier', 'other')
        ->where('deliveryServices.1.options.hello', 'world'));
});
