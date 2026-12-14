<?php

namespace App\Services\Catalog;

use App\Enums\ImportStatus;
use App\Models\Product;
use App\Models\ProductImport;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Turns mapped spreadsheet rows into products and variants. Must run with the import's shop as the current shop.
 *
 * - Rows are grouped into products by SKU, or by name when there is no SKU,
 *   so "T-shirt / M" and "T-shirt / L" become one product with two variants.
 * - Existing products are updated: prices from the file win, and the stock of a matching size/color is replaced.
 * - Bad rows are skipped and reported; they never stop the rest of the file.
 * - New products beyond the plan's product limit are saved hidden and counted (see ProductLimit).
 */
class ProductImporter
{
    private const MAX_REPORTED_ERRORS = 50;

    /** @var array<string, Product> */
    private array $products = [];

    /** @var array<int, true> */
    private array $createdIds = [];

    /** @var array<int, true> */
    private array $updatedIds = [];

    /** @var array<int, true> Saved hidden because the plan's product limit was full */
    private array $hiddenIds = [];

    public function __construct(private SpreadsheetReader $reader, private ShopTypeDetector $shopType, private ProductCategories $categories) {}

    public function run(ProductImport $import): void
    {
        $this->products = $this->createdIds = $this->updatedIds = $this->hiddenIds = [];
        $mapping = $import->mapping ?? [];
        $errors = [];
        $failed = 0;
        $total = 0;

        $import->forceFill(['status' => ImportStatus::Processing])->save();

        $disk = Storage::disk(config('filesystems.default'));
        $localCopy = tempnam(sys_get_temp_dir(), 'bos-import-');
        file_put_contents($localCopy, $disk->readStream($import->path));

        try {
            foreach ($this->reader->rows($localCopy, pathinfo($import->path, PATHINFO_EXTENSION)) as $rowNumber => $cells) {
                if ($rowNumber === 1) {
                    continue; // header
                }

                $total++;
                $error = $this->importRow($cells, $mapping);

                if ($error !== null) {
                    $failed++;

                    if (count($errors) < self::MAX_REPORTED_ERRORS) {
                        $errors[] = ['row' => $rowNumber, 'message' => $error];
                    }
                }
            }
        } finally {
            @unlink($localCopy);
        }

        $import->forceFill([
            'status' => ImportStatus::Finished,
            'total_rows' => $total,
            'created_count' => count($this->createdIds),
            'updated_count' => count(array_diff_key($this->updatedIds, $this->createdIds)),
            'failed_count' => $failed,
            'hidden_count' => count($this->hiddenIds),
            'errors' => $errors,
            'finished_at' => now(),
        ])->save();

        // A whole catalog just arrived: the best moment to work out what the shop sells.
        $shop = Shop::query()->find($import->shop_id);

        if ($shop !== null) {
            $this->shopType->refresh($shop);
        }

        $disk->delete($import->path);
    }

    /**
     * @param  list<string>  $cells
     * @param  array<string, int|null>  $mapping
     * @return string|null An error message for the row, or null when it was imported.
     */
    private function importRow(array $cells, array $mapping): ?string
    {
        $value = fn (string $field): ?string => isset($mapping[$field]) && ($cells[$mapping[$field]] ?? '') !== ''
            ? mb_substr(trim($cells[$mapping[$field]]), 0, 255)
            : null;

        $name = $value('name');

        if ($name === null) {
            return 'Product name is empty.';
        }

        $sellPrice = $this->price($value('sell_price'));
        $costPrice = $this->price($value('cost_price'));

        if ($sellPrice === false || $costPrice === false) {
            return 'Price is not a number.';
        }

        $stockText = $value('stock');
        $stock = null;

        if ($stockText !== null) {
            $normalized = str_replace([' ', ','], ['', '.'], $stockText);

            if (! is_numeric($normalized) || (float) $normalized < 0) {
                return 'Stock is not a whole number.';
            }

            $stock = min((int) floor((float) $normalized), 1_000_000);
        }

        $sku = $value('sku') !== null ? mb_substr($value('sku'), 0, 64) : null;
        $size = $value('size') !== null ? mb_substr($value('size'), 0, 32) : null;
        $color = $value('color') !== null ? mb_substr($value('color'), 0, 48) : null;

        DB::transaction(function () use ($name, $sku, $size, $color, $stock, $sellPrice, $costPrice): void {
            $product = $this->findOrCreateProduct(mb_substr($name, 0, 160), $sku, $sellPrice, $costPrice);

            $variant = $product->variants->first(fn (ProductVariant $variant): bool => $variant->matches($size, $color));

            if ($variant === null) {
                $variant = $product->variants()->create(['size' => $size, 'color' => $color, 'stock_qty' => $stock ?? 0]);
                $product->variants->push($variant);
            } elseif ($stock !== null && $variant->stock_qty !== $stock) {
                $variant->update(['stock_qty' => $stock]);
            }

            $this->updatedIds[$product->id] = true;
        });

        return null;
    }

    private function findOrCreateProduct(string $name, ?string $sku, ?int $sellPrice, ?int $costPrice): Product
    {
        $key = $sku !== null ? 'sku:'.mb_strtolower($sku) : 'name:'.mb_strtolower($name);

        if (! isset($this->products[$key])) {
            $query = Product::query()->with('variants');
            $existing = $sku !== null
                ? $query->whereRaw('lower(sku) = ?', [mb_strtolower($sku)])->first()
                : $query->whereRaw('lower(name) = ?', [mb_strtolower($name)])->orderBy('id')->first();

            if ($existing === null) {
                $type = app(CurrentShop::class)->get()?->type();
                $existing = Product::create([
                    'name' => $name,
                    'category' => $type !== null ? $this->categories->guess($name, $type) : null,
                    'sku' => $sku,
                    'sell_price' => $sellPrice ?? 0,
                    'cost_price' => $costPrice ?? 0,
                    'is_active' => true,
                ]);
                $existing->setRelation('variants', $existing->newCollection());
                $this->createdIds[$existing->id] = true;

                if ($existing->hidden_by_limit) {
                    $this->hiddenIds[$existing->id] = true;
                }
            }

            $this->products[$key] = $existing;
        }

        $product = $this->products[$key];
        $changes = array_filter(['sell_price' => $sellPrice, 'cost_price' => $costPrice], fn (?int $price): bool => $price !== null);

        if ($changes !== []) {
            $product->fill($changes);

            if ($product->isDirty()) {
                $product->save();
            }
        }

        return $product;
    }

    /**
     * @return int|false|null Tetri, false when unreadable, null when empty.
     */
    private function price(?string $text): int|false|null
    {
        if ($text === null) {
            return null;
        }

        return Money::parse($text) ?? false;
    }
}
