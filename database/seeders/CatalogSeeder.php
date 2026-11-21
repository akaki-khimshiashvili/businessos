<?php

namespace Database\Seeders;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Shop;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Database\Seeder;

/**
 * Demo catalog for the demo shop: 20 products with sizes/colors and 50 customers (a few who refuse deliveries).
 * Safe to run again: it does nothing when the shop already has products.
 */
class CatalogSeeder extends Seeder
{
    /**
     * name, sku, cost GEL, sell GEL, sizes, colors
     *
     * @var list<array{0: string, 1: string, 2: int, 3: int, 4: list<string|null>, 5: list<string|null>}>
     */
    private const PRODUCTS = [
        ['საზაფხულო კაბა ყვავილებით', 'DR-101', 28, 69, ['S', 'M', 'L'], ['თეთრი', 'ვარდისფერი']],
        ['შავი საღამოს კაბა', 'DR-102', 45, 119, ['S', 'M', 'L'], [null]],
        ['ბამბის მაისური', 'TS-201', 9, 25, ['S', 'M', 'L', 'XL'], ['შავი', 'თეთრი', 'ნაცრისფერი']],
        ['ოვერსაიზ ჰუდი', 'HD-301', 32, 79, ['M', 'L', 'XL'], ['შავი', 'ბეჟი']],
        ['მაღალწელიანი ჯინსი', 'JN-401', 35, 89, ['26', '28', '30', '32'], ['ლურჯი']],
        ['ტყავის ქურთუკი', 'JK-501', 120, 289, ['S', 'M', 'L'], ['შავი']],
        ['ტრენჩი', 'JK-502', 85, 199, ['S', 'M', 'L'], ['ბეჟი']],
        ['ტრიკოტაჟის სვიტერი', 'SW-601', 30, 75, ['S', 'M', 'L'], ['კრემისფერი', 'მწვანე']],
        ['პლისირებული ქვედაბოლო', 'SK-701', 22, 59, ['S', 'M'], ['შავი', 'ზეთისხილისფერი']],
        ['თეთრი პერანგი', 'SH-801', 20, 55, ['S', 'M', 'L'], [null]],
        ['სპორტული კომპლექტი', 'SP-901', 40, 99, ['S', 'M', 'L', 'XL'], ['ნაცრისფერი', 'შავი']],
        ['ტყავის ჩანთა', 'BG-111', 55, 139, [null], ['შავი', 'ყავისფერი']],
        ['ზურგჩანთა', 'BG-112', 30, 69, [null], ['შავი']],
        ['კეტები', 'SN-121', 60, 149, ['37', '38', '39', '40'], ['თეთრი']],
        ['ზამთრის ჩექმა', 'BT-131', 90, 219, ['37', '38', '39'], ['შავი']],
        ['აბრეშუმის შარფი', 'AC-141', 12, 35, [null], ['წითელი', 'ლურჯი']],
        ['ვერცხლის საყურე', 'JW-151', 15, 45, [null], [null]],
        ['მზის სათვალე', 'AC-142', 18, 49, [null], ['შავი']],
        ['ბავშვის კომბინეზონი', 'KD-161', 25, 59, ['80', '86', '92'], ['ყვითელი']],
        ['პიჟამის კომპლექტი', 'PJ-171', 24, 65, ['S', 'M', 'L'], ['ვარდისფერი']],
    ];

    public function run(Shop $shop): void
    {
        app(CurrentShop::class)->runAs($shop, function (): void {
            if (Product::query()->exists()) {
                return;
            }

            foreach (self::PRODUCTS as $index => [$name, $sku, $cost, $sell, $sizes, $colors]) {
                $product = Product::create([
                    'name' => $name,
                    'sku' => $sku,
                    'cost_price' => $cost * 100,
                    'sell_price' => $sell * 100,
                    'is_active' => $index !== 19,
                ]);

                foreach ($sizes as $size) {
                    foreach ($colors as $color) {
                        $product->variants()->create([
                            'size' => $size,
                            'color' => $color,
                            'stock_qty' => fake()->randomElement([0, 1, 2, 3, 5, 8, 10, 12, 15]),
                        ]);
                    }
                }
            }

            Customer::factory()->count(44)->create(['shop_id' => app(CurrentShop::class)->id()]);
            Customer::factory()->count(4)->risky(2)->create(['shop_id' => app(CurrentShop::class)->id()]);
            Customer::factory()->count(2)->risky(4)->create(['shop_id' => app(CurrentShop::class)->id()]);
        });
    }
}
