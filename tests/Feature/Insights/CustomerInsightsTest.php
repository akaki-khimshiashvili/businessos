<?php

use App\Enums\CustomerSegment;
use App\Enums\CustomerStage;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Carbon::setTestNow('2026-12-03 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * A buyer with orders on the given days (a day may carry its status after a pipe: "2026-11-01|cancelled").
 *
 * @param  list<string>  $days
 */
function buyerWithOrders(Shop $shop, string $name, array $days, int $amount = 10000, ?string $city = null): Customer
{
    return inShop($shop, function () use ($shop, $name, $days, $amount, $city) {
        $customer = Customer::factory()->create(['shop_id' => $shop->id, 'name' => $name, 'city' => $city]);

        foreach ($days as $day) {
            [$date, $status] = array_pad(explode('|', $day), 2, 'delivered');
            Order::factory()->create([
                'shop_id' => $shop->id, 'customer_id' => $customer->id, 'status' => OrderStatus::from($status),
                'subtotal' => $amount, 'total' => $amount + 600, 'city' => $city, 'created_at' => Carbon::parse($date),
            ]);
        }

        return $customer;
    });
}

it('puts buyers into groups by how often and how recently they ordered', function () {
    [, $shop] = ownerWithShop();
    buyerWithOrders($shop, 'New', ['2026-11-20']);
    buyerWithOrders($shop, 'Returning', ['2026-08-01', '2026-11-25']);
    buyerWithOrders($shop, 'Loyal', ['2026-09-01', '2026-10-01', '2026-11-30']);
    buyerWithOrders($shop, 'Slipping', ['2026-09-20']);
    buyerWithOrders($shop, 'Lost', ['2026-05-01', '2026-06-01']);
    buyerWithOrders($shop, 'Only cancelled', ['2026-11-30|cancelled']);

    $names = fn (CustomerSegment $segment) => inShop($shop, fn () => Customer::query()->inSegment($segment)->pluck('name')->all());

    expect($names(CustomerSegment::New))->toBe(['New'])
        ->and($names(CustomerSegment::Returning))->toBe(['Returning'])
        ->and($names(CustomerSegment::Loyal))->toBe(['Loyal'])
        ->and($names(CustomerSegment::Slipping))->toBe(['Slipping'])
        ->and($names(CustomerSegment::Lost))->toBe(['Lost'])
        ->and(CustomerSegment::of(1, 10))->toBe(CustomerSegment::New)
        ->and(CustomerSegment::of(0, null))->toBeNull();
});

it('summarises buyers, groups, top buyers and cities for the period', function () {
    [$owner, $shop] = ownerWithShop();
    $regular = buyerWithOrders($shop, 'Regular', ['2026-06-01', '2026-11-10', '2026-11-28'], amount: 20000, city: 'ბათუმი');
    buyerWithOrders($shop, 'First', ['2026-11-15'], amount: 5000, city: 'თბილისი');
    buyerWithOrders($shop, 'Away', ['2026-09-15']);
    inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id, 'stage' => CustomerStage::Lead]));

    $this->actingAs($owner)->get('/customers/analytics')->assertInertia(fn (Assert $page) => $page
        ->component('Customers/Analytics')
        ->where('customers.summary.buyers', 2)
        ->where('customers.summary.newBuyers', 1)
        ->where('customers.summary.returningBuyers', 1)
        ->where('customers.summary.repeatRate', round(1 / 3 * 100, 1))
        ->where('customers.summary.spentPerBuyer', intdiv(40000 + 5000, 2))
        ->where('customers.summary.potential', 1)
        ->where('customers.segments.0', ['segment' => 'new', 'count' => 1])
        ->where('customers.segments.2', ['segment' => 'loyal', 'count' => 1])
        ->where('customers.segments.3', ['segment' => 'slipping', 'count' => 1])
        ->where('customers.topBuyers.0.id', $regular->id)
        ->where('customers.topBuyers.0.spent', 40000)
        ->where('customers.cities.0', ['city' => 'ბათუმი', 'buyers' => 1])
        ->has('customers.months', 6)
        ->where('customers.months.5.key', '2026-12')
        ->where('customers.months.5.new', 0)
        ->where('customers.months.4.new', 1)
        ->where('customers.months.4.returning', 1));
});

it('hides what buyers spent from staff', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    buyerWithOrders($shop, 'Regular', ['2026-11-10']);

    $this->actingAs($staff)->get('/customers/analytics')->assertInertia(fn (Assert $page) => $page
        ->where('customers.summary.buyers', 1)
        ->where('customers.summary.spentPerBuyer', null)
        ->where('customers.topBuyers.0.spent', null));
});

it('filters the customer list by group', function () {
    [$owner, $shop] = ownerWithShop();
    buyerWithOrders($shop, 'Away', ['2026-09-15']);
    buyerWithOrders($shop, 'Recent', ['2026-11-30']);

    $this->actingAs($owner)->get('/customers?segment=slipping')->assertInertia(fn (Assert $page) => $page
        ->where('filters.segment', 'slipping')
        ->where('total', 1)
        ->where('customers.data.0.name', 'Away'));

    $this->actingAs($owner)->get('/customers?segment=nonsense')->assertInertia(fn (Assert $page) => $page
        ->where('filters.segment', null)
        ->where('total', 2));
});

it('shows a buyer their habits and every item they bought', function () {
    [$owner, $shop] = ownerWithShop();
    $customer = buyerWithOrders($shop, 'Nino', ['2026-10-01', '2026-10-31', '2026-11-30|returned'], amount: 8000);

    inShop($shop, function () use ($shop, $customer) {
        $product = Product::factory()->create(['shop_id' => $shop->id, 'name' => 'Dress', 'category' => 'Dresses']);
        $variant = ProductVariant::factory()->create(['shop_id' => $shop->id, 'product_id' => $product->id, 'size' => 'S']);

        foreach ($customer->orders()->orderBy('created_at')->get() as $order) {
            OrderItem::factory()->create(['shop_id' => $shop->id, 'order_id' => $order->id, 'variant_id' => $variant->id, 'product_name' => 'Dress', 'variant_label' => 'S', 'qty' => 2, 'unit_price' => 4000]);
        }
    });

    $this->actingAs($owner)->get("/customers/{$customer->id}")->assertInertia(fn (Assert $page) => $page
        ->component('Customers/Show')
        ->where('profile.segment', 'returning')
        ->where('profile.orders', 2)
        ->where('profile.spent', 16000)
        ->where('profile.averageOrder', 8000)
        ->where('profile.daysSinceLast', 33)
        ->where('profile.averageGapDays', 30)
        ->where('profile.units', 4)
        ->where('profile.returnedOrders', 1)
        ->where('profile.favouriteCategory', 'Dresses')
        ->where('profile.usualSize', 'S')
        ->has('profile.items', 3)
        ->where('profile.items.0.status', 'returned')
        ->where('profile.items.0.name', 'Dress'));

    $this->actingAs(staffOf($shop))->get("/customers/{$customer->id}")->assertInertia(fn (Assert $page) => $page
        ->where('profile.spent', null)
        ->where('profile.averageOrder', null));
});
