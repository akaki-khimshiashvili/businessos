<?php

namespace App\Services\Catalog;

use App\Enums\ImportStatus;
use App\Models\Product;
use App\Models\ProductImport;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Rules\NoMarkup;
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

    /** Ready option values of the shop, so "black" and "BLACK" in the file become one color. */
    private ?OptionLists $options = null;

    /** @var array<string, Product> */
    private array $products = [];

    /** @var array<string, string> Product name of each group value (a handle), for rows that leave the name blank */
    private array $groupNames = [];

    /** @var array<int, true> */
    private array $createdIds = [];

    /** @var array<int, true> */
    private array $updatedIds = [];

    /** @var array<int, true> Saved hidden because the plan's product limit was full */
    private array $hiddenIds = [];

    public function __construct(private SpreadsheetReader $reader, private ShopTypeDetector $shopType, private ProductCategories $categories, private ImportAiAnalyzer $ai) {}

    public function run(ProductImport $import): void
    {
        $this->products = $this->createdIds = $this->updatedIds = $this->hiddenIds = $this->groupNames = [];
        $owner = Shop::query()->find($import->shop_id);
        $this->options = $owner !== null ? new OptionLists($owner) : null;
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
                if ($rowNumber <= ($import->header_row ?: 1)) {
                    continue; // the header, and a title above it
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
            $this->sortNewProducts($shop->fresh() ?? $shop);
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
        $group = $value('group');

        // Shopify-style files name the product on its first row only; the group (handle) ties the other rows to it.
        if ($group !== null) {
            $name === null ? $name = $this->groupNames[$group] ?? null : $this->groupNames[$group] = $name;
        }

        if ($name === null) {
            return 'Product name is empty.';
        }

        // A line of dashes, a section title or "last updated by…" has a name and nothing else, in a file that has prices.
        if ($this->isHeadingRow($cells, $mapping, $name)) {
            return null;
        }

        // A "Total" line at the foot of a stock list is not a product.
        if (preg_match('/^(total|sum|subtotal|grand total|ჯამი|სულ|итого|всего)[\s:.]*$/iu', $name) === 1) {
            return null;
        }

        // Names, categories and options are plain text: a cell with tags or code is skipped and reported.
        foreach (['name', 'category', 'size', 'color'] as $field) {
            $text = $field === 'name' ? $name : $value($field);

            if ($text !== null && ! NoMarkup::isPlain(preg_replace('/\s+/u', ' ', $text) ?? $text)) {
                return 'A name or category contains code or markup.';
            }
        }

        $sellPrice = $this->price($value('sell_price'));
        $costPrice = $this->price($value('cost_price'));

        if ($sellPrice === false || $costPrice === false) {
            return 'Price is not a number.';
        }

        $stockText = $value('stock');
        $stock = null;

        if ($stockText !== null) {
            $stock = $this->stock($stockText);

            if ($stock === false) {
                return 'Stock is not a whole number.';
            }
        }

        $category = $value('category') !== null ? mb_substr($value('category'), 0, 60) : null;
        $description = isset($mapping['description']) && trim((string) ($cells[$mapping['description']] ?? '')) !== '' ? mb_substr(trim($cells[$mapping['description']]), 0, 3000) : null;
        $sku = $value('sku') !== null ? mb_substr($value('sku'), 0, 64) : null;
        // Shopify writes "Default Title" for a product with a single variant.
        $option = fn (string $field, int $max): ?string => $value($field) !== null && mb_strtolower($value($field)) !== 'default title' ? mb_substr($value($field), 0, $max) : null;
        $size = $this->canonical(0, $option('size', 32));
        $color = $this->canonical(1, $option('color', 48));

        DB::transaction(function () use ($name, $sku, $size, $color, $stock, $sellPrice, $costPrice, $category, $description): void {
            $product = $this->findOrCreateProduct(mb_substr($name, 0, 160), $sku, $sellPrice, $costPrice, $category, $description);

            $variant = $product->variants->first(fn (ProductVariant $variant): bool => $this->options?->matches($variant, $size, $color) ?? $variant->matches($size, $color));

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

    private function findOrCreateProduct(string $name, ?string $sku, ?int $sellPrice, ?int $costPrice, ?string $category, ?string $description): Product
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
                    // The file's own category first; else a keyword match, and after the import the AI sorts what is left.
                    'category' => $category ?? ($type !== null ? $this->categories->guess($name, $type) : null),
                    'description' => $description,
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

        // An existing product keeps its own words; the file only fills what it has none of.
        foreach (['category' => $category, 'description' => $description] as $field => $text) {
            if ($text !== null && blank($product->{$field})) {
                $changes[$field] = $text;
            }
        }

        if ($changes !== []) {
            $product->fill($changes);

            if ($product->isDirty()) {
                $product->save();
            }
        }

        return $product;
    }

    /**
     * Products this import created that no category fits by keyword get one from the AI (reusing the shop's own categories).
     */
    private function sortNewProducts(Shop $shop): void
    {
        if ($this->createdIds === [] || ! $this->ai->available()) {
            return;
        }

        $this->tidyWrittenCategories($shop);

        $products = Product::query()
            ->whereIn('id', array_keys($this->createdIds))
            ->where(fn ($query) => $query->whereNull('category')->orWhere('category', ''))
            ->get(['id', 'name', 'category']);

        if ($products->isEmpty()) {
            return;
        }

        $known = Product::query()->whereNotNull('category')->where('category', '!=', '')->distinct()->limit(60)->pluck('category')->all();
        $sorted = $this->ai->categorize($shop, $products->pluck('name')->all(), $known);

        foreach ($products as $product) {
            if (isset($sorted[$product->name])) {
                $product->forceFill(['category' => $sorted[$product->name]])->saveQuietly();
            }
        }
    }

    /**
     * A row that carries a name and no other value (no price, stock, size, color or code) while the file has a price column:
     * a section title ("--- Cakes ---"), a note or a footer, not a product.
     *
     * @param  list<string>  $cells
     * @param  array<string, int|null>  $mapping
     */
    private function isHeadingRow(array $cells, array $mapping, string $name): bool
    {
        if (preg_match('/^[-=*_#~\s]{2,}.*[-=*_#~\s]{2,}$/u', $name) === 1) {
            return true;
        }

        if (! isset($mapping['sell_price'])) {
            return false;
        }

        foreach (['sku', 'size', 'color', 'stock', 'sell_price', 'cost_price'] as $field) {
            if (isset($mapping[$field]) && trim((string) ($cells[$mapping[$field]] ?? '')) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * The categories the file wrote itself are made consistent: one name for "shirts" and "Shirts ", in the shop's language.
     */
    private function tidyWrittenCategories(Shop $shop): void
    {
        $written = Product::query()->whereIn('id', array_keys($this->createdIds))->whereNotNull('category')->where('category', '!=', '')->distinct()->pluck('category')->all();
        $olderCategories = Product::query()->whereNotIn('id', array_keys($this->createdIds))->whereNotNull('category')->where('category', '!=', '')->distinct()->limit(60)->pluck('category')->all();
        $clean = $this->ai->tidyCategories($shop, $written, $olderCategories);

        foreach ($clean as $from => $to) {
            if ($from !== $to) {
                Product::query()->whereIn('id', array_keys($this->createdIds))->where('category', $from)->update(['category' => $to]);
            }
        }
    }

    /**
     * "5", "5 pcs", "2 ც", "12.0" count as numbers; "out of stock", "none", "არ არის" as nothing left; null when it is neither.
     *
     * @return int|false Pieces, or false when unreadable.
     */
    private function stock(string $text): int|false
    {
        $normalized = str_replace([' ', ','], ['', '.'], $text);

        if (is_numeric($normalized)) {
            return (float) $normalized < 0 ? false : min((int) floor((float) $normalized), 1_000_000);
        }

        if (preg_match('/^(\d+(?:[.,]\d+)?)\s*(pcs?|pieces?|units?|ც|ცალი|шт|штук)\.?$/iu', trim($text), $match) === 1) {
            return min((int) floor((float) str_replace(',', '.', $match[1])), 1_000_000);
        }

        if (preg_match('/^(out( of stock)?|none|no|sold( out)?|n\/a|-|—|არ არის|ამოიწურა|გაყიდულია|нет|нету|закончился)$/iu', trim($text)) === 1) {
            return 0;
        }

        return false;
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

    private function canonical(int $option, ?string $value): ?string
    {
        return $this->options !== null ? $this->options->canonical($option, $value) : $value;
    }
}
