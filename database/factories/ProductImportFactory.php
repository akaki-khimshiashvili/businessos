<?php

namespace Database\Factories;

use App\Enums\ImportStatus;
use App\Models\ProductImport;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ProductImport>
 */
class ProductImportFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'user_id' => null,
            'path' => 'imports/'.Str::uuid()->toString().'.csv',
            'original_name' => 'products.csv',
            'headers' => ['Name', 'Price'],
            'sample_rows' => [['კაბა', '45']],
            'mapping' => ['name' => 0, 'sell_price' => 1],
            'status' => ImportStatus::Uploaded,
            'total_rows' => 1,
        ];
    }
}
