<?php

use App\Enums\ExpenseCategory;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Shop;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader;

beforeEach(function () {
    Carbon::setTestNow('2026-11-21 12:00:00');
    app()->setLocale('en');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * Every sheet of a downloaded workbook: sheet name => rows (header first).
 *
 * @return array<string, list<list<mixed>>>
 */
function workbookSheets(TestResponse $response): array
{
    $path = $response->baseResponse->getFile()->getPathname();
    $reader = new Reader;
    $reader->open($path);
    $sheets = [];

    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $sheets[$sheet->getName()][] = $row->toArray();
        }
    }

    $reader->close();

    return $sheets;
}

function exportableOrder(Shop $shop, int $number, OrderStatus $status, array $attributes = []): Order
{
    return inShop($shop, function () use ($shop, $number, $status, $attributes) {
        $order = Order::factory()->create([
            'shop_id' => $shop->id,
            'number' => $number,
            'status' => $status,
            'customer_id' => Customer::factory()->create(['shop_id' => $shop->id, 'name' => "Buyer {$number}"])->id,
            'subtotal' => 10000,
            'discount' => 0,
            'delivery_fee' => 600,
            'total' => 10600,
            ...$attributes,
        ]);
        OrderItem::factory()->create(['order_id' => $order->id, 'shop_id' => $shop->id, 'qty' => 2, 'unit_price' => 5000, 'unit_cost' => 2000, 'product_name' => 'Dress', 'variant_label' => 'M']);

        return $order;
    });
}

it('exports the filtered order list with cost and profit for the owner', function () {
    [$owner, $shop] = ownerWithShop(['locale' => 'en']);
    exportableOrder($shop, 1, OrderStatus::New);
    exportableOrder($shop, 2, OrderStatus::Confirmed);
    exportableOrder($shop, 3, OrderStatus::Cancelled);

    $response = $this->actingAs($owner)->get('/orders/export')->assertOk()->assertDownload();
    $rows = array_values(workbookSheets($response))[0];

    // Header + the two open orders (the default "active" tab), newest first.
    expect($rows)->toHaveCount(3)
        ->and($rows[0])->toContain('Profit')
        ->and(array_column(array_slice($rows, 1), 0))->toBe([2, 1])
        ->and($rows[1][8])->toBe('Dress (M) × 2')
        ->and($rows[1][13])->toEqual(106)
        ->and(end($rows[1]))->toEqual(60);

    $all = array_values(workbookSheets($this->get('/orders/export?status=all&q=%233')))[0];
    expect($all)->toHaveCount(2)->and($all[1][0])->toBe(3);
});

it('leaves cost and profit out of the staff export', function () {
    [, $shop] = ownerWithShop();
    exportableOrder($shop, 1, OrderStatus::New);

    $rows = array_values(workbookSheets($this->actingAs(staffOf($shop, ['locale' => 'en']))->get('/orders/export')->assertOk()))[0];

    expect($rows[0])->not->toContain('Profit')->not->toContain('Cost');
});

it('only exports the current shop’s orders', function () {
    [$owner, $shop] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    exportableOrder($shop, 1, OrderStatus::New);
    exportableOrder($otherShop, 99, OrderStatus::New);

    $rows = array_values(workbookSheets($this->actingAs($owner)->get('/orders/export?status=all')))[0];

    expect(array_column(array_slice($rows, 1), 0))->toBe([1]);
});

it('exports the money report for a period', function () {
    [$owner, $shop] = ownerWithShop(['locale' => 'en']);
    exportableOrder($shop, 1, OrderStatus::Delivered, ['delivered_at' => Carbon::parse('2026-11-10')]);
    exportableOrder($shop, 2, OrderStatus::Delivered, ['delivered_at' => Carbon::parse('2026-10-10')]);
    inShop($shop, fn () => Expense::factory()->create(['shop_id' => $shop->id, 'date' => '2026-11-05', 'amount' => 1500, 'category' => ExpenseCategory::Ads]));

    $response = $this->actingAs($owner)->get('/money/export?range=month')->assertOk()->assertDownload();
    $sheets = workbookSheets($response);

    expect(array_keys($sheets))->toBe(['Summary', 'Delivered orders', 'Returns', 'Expenses'])
        ->and($sheets['Summary'][2])->toEqual(['Revenue', 100])
        ->and($sheets['Summary'][7])->toEqual(['Profit', 45])
        ->and($sheets['Delivered orders'])->toHaveCount(2)
        ->and($sheets['Delivered orders'][1][5])->toEqual(60)
        ->and($sheets['Expenses'][1])->toEqual(['2026-11-05', 'Ads', 15, null]);
});

it('keeps the money report from staff', function () {
    [, $shop] = ownerWithShop();

    $this->actingAs(staffOf($shop))->get('/money/export')->assertForbidden();
});

it('keeps a buyer name that starts with "=" as text, never a spreadsheet formula', function () {
    [$owner, $shop] = ownerWithShop(['locale' => 'en']);
    $name = '=HYPERLINK("https://evil.example","Open")';
    exportableOrder($shop, 1, OrderStatus::New, [
        'customer_id' => inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id, 'name' => $name])->id),
    ]);

    $response = $this->actingAs($owner)->get('/orders/export')->assertOk();

    $zip = new ZipArchive;
    $zip->open($response->baseResponse->getFile()->getPathname());
    $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();

    expect($xml)->not->toContain('<f>')
        ->and(array_values(workbookSheets($response))[0][1])->toContain($name);
});
