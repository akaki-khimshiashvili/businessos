<?php

namespace App\Services\Shopify;

use App\Models\Product;
use App\Models\ProductPhoto;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\ShopifyStore;
use App\Services\Catalog\ProductCategories;
use App\Services\Catalog\ProductPhotoMatcher;
use App\Services\Catalog\ShopTypeDetector;
use App\Services\Website\ProductPhotos;
use App\Support\Money;
use App\Support\Redactor;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Brings every product of a connected Shopify store into the catalog: variants (size / color), stock, prices, cost,
 * description and photos.
 *
 * - A Shopify product finds its local product by the stored Shopify id, else by SKU, else by name; later runs update it.
 * - Local products and variants are never deleted.
 * - Photos are only fetched for products that have none yet, so photos the owner chose here are kept.
 * - A product that fails is counted and logged; the rest of the store is still imported.
 * - Products on sale in Shopify beyond the plan's product limit are saved hidden here only (see ProductLimit).
 *
 * Runs with the store's shop as the current shop.
 */
class ShopifyProductImporter
{
    private const SIZE_OPTIONS = ['size', 'sizes', 'ზომა', 'размер', 'talla', 'taille', 'größe'];

    private const COLOR_OPTIONS = ['color', 'colour', 'ფერი', 'цвет', 'couleur', 'farbe'];

    private const MAX_PHOTO_BYTES = 10 * 1024 * 1024;

    private const PHOTO_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** The fields of a product that the import reads (shared by the full import, the poll and the webhooks). */
    public const PRODUCT_FIELDS = <<<'GRAPHQL'
        id
        handle
        title
        descriptionHtml
        productType
        status
        options { name position }
        media(first: 10) { nodes { ... on MediaImage { image { url } } } }
        variants(first: 100) {
            nodes {
                id
                sku
                price
                inventoryQuantity
                selectedOptions { name value }
                inventoryItem { id tracked unitCost { amount } }
            }
        }
        GRAPHQL;

    public function __construct(
        private ShopifyClient $shopify,
        private CurrentShop $currentShop,
        private ShopTypeDetector $shopType,
        private ProductCategories $categories,
        private ProductPhotoMatcher $photoMatcher,
        private ProductPhotos $productPhotos,
    ) {}

    /**
     * @return array{created: int, updated: int, failed: int, photos: int, hidden: int}
     *
     * @throws ShopifyApiException
     */
    public function run(ShopifyStore $store): array
    {
        $shop = Shop::query()->findOrFail($store->shop_id);

        return ShopifySync::receiving(fn (): array => $this->currentShop->runAs($shop, function () use ($store, $shop): array {
            $summary = ['created' => 0, 'updated' => 0, 'failed' => 0, 'photos' => 0, 'hidden' => 0];
            $cursor = null;
            $done = 0;
            $store->forceFill(['import_total' => $this->productCount($store), 'import_done' => 0])->save();
            $this->shopify->locateStockLocation($store);

            $query = 'query ($cursor: String) { products(first: 50, after: $cursor) { pageInfo { hasNextPage endCursor } nodes { '.self::PRODUCT_FIELDS.' } } }';

            do {
                $page = (array) ($this->shopify->graphql($store, $query, ['cursor' => $cursor])['products'] ?? []);

                foreach ((array) ($page['nodes'] ?? []) as $node) {
                    try {
                        $result = $this->importProduct((array) $node, $shop, $store->currencyMismatch());
                        $summary[$result['created'] ? 'created' : 'updated']++;
                        $summary['photos'] += $result['photos'];
                        $summary['hidden'] += (int) $result['hidden'];
                    } catch (Throwable $exception) {
                        $summary['failed']++;
                        Log::warning('Shopify product import failed', ['store' => $store->domain, 'product' => $node['id'] ?? null, 'error' => Redactor::scrub($exception->getMessage())]);
                    }

                    $store->forceFill(['import_done' => ++$done])->save();
                }

                $hasNext = (bool) ($page['pageInfo']['hasNextPage'] ?? false);
                $cursor = $page['pageInfo']['endCursor'] ?? null;
            } while ($hasNext && $cursor !== null);

            $this->shopType->refresh($shop);

            return $summary;
        }));
    }

    /**
     * Brings one product of the store into the catalog (from the poll or a webhook). Returns whether it is new here.
     *
     * @param  array<string, mixed>  $node
     */
    public function importNode(ShopifyStore $store, array $node): bool
    {
        $shop = Shop::query()->findOrFail($store->shop_id);

        return ShopifySync::receiving(fn (): bool => $this->currentShop->runAs($shop, fn (): bool => $this->importProduct($node, $shop, $store->currencyMismatch())['created']));
    }

    /**
     * One product of the store in the shape the import reads; null when it no longer exists in Shopify.
     *
     * @return array<string, mixed>|null
     *
     * @throws ShopifyApiException
     */
    public function fetchProduct(ShopifyStore $store, string $gid): ?array
    {
        $node = $this->shopify->graphql($store, 'query ($id: ID!) { product(id: $id) { '.self::PRODUCT_FIELDS.' } }', ['id' => $gid])['product'] ?? null;

        return is_array($node) ? $node : null;
    }

    /**
     * A product deleted in Shopify stops being sold here (hidden, unlinked from Shopify); nothing is deleted.
     */
    public function markRemoved(ShopifyStore $store, string $gid): void
    {
        $shop = Shop::query()->findOrFail($store->shop_id);

        ShopifySync::receiving(fn () => $this->currentShop->runAs($shop, function () use ($gid): void {
            $product = Product::query()->where('shopify_id', $gid)->first();

            if ($product === null) {
                return;
            }

            $product->forceFill(['is_active' => false, 'hidden_by_limit' => false, 'shopify_id' => null])->save();
            ProductVariant::query()->where('product_id', $product->id)->update(['shopify_id' => null, 'shopify_inventory_item_id' => null, 'shopify_pending_delta' => 0]);
        }));
    }

    /**
     * How many products the store has, for the progress bar; null when Shopify does not say.
     */
    private function productCount(ShopifyStore $store): ?int
    {
        try {
            $count = $this->shopify->graphql($store, '{ productsCount(limit: null) { count } }')['productsCount']['count'] ?? null;
        } catch (ShopifyApiException $exception) {
            if ($exception->isUnauthorized()) {
                throw $exception;
            }

            return null;
        }

        return is_numeric($count) ? (int) $count : null;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  bool  $skipPrices  The Shopify store sells in another currency than this shop: its prices and costs are not copied
     * @return array{created: bool, photos: int, hidden: bool}
     */
    private function importProduct(array $node, Shop $shop, bool $skipPrices = false): array
    {
        $gid = (string) $node['id'];
        $title = trim((string) ($node['title'] ?? ''));

        if ($title === '') {
            throw new \RuntimeException('The product has no title.');
        }

        $variants = array_values((array) ($node['variants']['nodes'] ?? []));
        $sku = $this->firstSku($variants);
        [$sizeOption, $colorOption] = $this->optionRoles((array) ($node['options'] ?? []));

        $existing = $this->findProduct($gid, $sku, $title);
        $matchedById = $existing !== null && $existing->shopify_id === $gid;

        // Photos are downloaded before the database work, so a slow image never holds a transaction open.
        $storedPaths = $existing === null || $existing->image_path === null ? $this->downloadPhotos($node, $shop) : [];

        try {
            $product = DB::transaction(function () use ($node, $gid, $title, $sku, $variants, $sizeOption, $colorOption, $existing, $matchedById, $storedPaths, $shop, $skipPrices): Product {
                $product = $existing ?? new Product(['is_active' => true, 'sell_price' => 0, 'cost_price' => 0]);

                $cheapest = $this->cheapestVariant($variants);
                $sellPrice = ! $skipPrices && $cheapest !== null ? Money::parse((string) $cheapest['price']) : null;
                $cost = ! $skipPrices && $cheapest !== null ? Money::parse((string) ($cheapest['inventoryItem']['unitCost']['amount'] ?? '')) : null;
                $description = $this->plainText((string) ($node['descriptionHtml'] ?? ''));

                // A product linked to Shopify keeps the Georgian name it was given: its English name is the Shopify title.
                // Only a new title in Shopify replaces the name (and it is translated again).
                if ($existing === null) {
                    $product->name = mb_substr($title, 0, 160);
                } elseif ($matchedById && mb_substr($title, 0, 160) !== (filled($existing->name_en) ? $existing->name_en : $existing->name)) {
                    $product->name = mb_substr($title, 0, 160);
                    $product->name_en = null;
                }

                if ($existing === null) {
                    $productType = trim((string) ($node['productType'] ?? ''));
                    $product->category = $productType !== '' ? mb_substr($productType, 0, 60) : $this->categories->guess($product->name, $shop->type());
                }

                if ($sku !== null && blank($product->sku)) {
                    $product->sku = mb_substr($sku, 0, 64);
                }

                if ($description !== '') {
                    $product->description = $description;
                }

                if ($sellPrice !== null) {
                    $product->sell_price = $sellPrice;
                }

                if ($cost !== null) {
                    $product->cost_price = $cost;
                }

                $product->is_active = ($node['status'] ?? 'ACTIVE') === 'ACTIVE';

                // Not on sale in Shopify either: it is not the plan's limit that hides it.
                if (! $product->is_active) {
                    $product->hidden_by_limit = false;
                }

                $product->shopify_id = $gid;
                $product->shopify_handle = filled($node['handle'] ?? null) ? mb_substr((string) $node['handle'], 0, 255) : $product->shopify_handle;

                if ($storedPaths !== []) {
                    $product->image_path = $storedPaths[0];
                }

                // The photo on this product is (or was taken from) the one in Shopify: editing the product must not send it again.
                if ($product->image_path !== null && $product->shopify_image_path === null && ($storedPaths !== [] || ($node['media']['nodes'] ?? []) !== [])) {
                    $product->shopify_image_path = $product->image_path;
                }

                $product->save();

                $this->syncVariants($product, $variants, $sizeOption, $colorOption);

                foreach (array_slice($storedPaths, 1, ProductPhoto::MAX) as $position => $path) {
                    $product->photos()->create(['shop_id' => $product->shop_id, 'path' => $path, 'position' => $position + 1]);
                }

                return $product;
            });
        } catch (Throwable $exception) {
            Storage::disk(config('filesystems.default'))->delete($storedPaths);

            throw $exception;
        }

        if ($storedPaths !== []) {
            $this->photoMatcher->remember($product);

            foreach ($storedPaths as $path) {
                $this->productPhotos->prepare($path);
            }
        }

        return ['created' => $existing === null, 'photos' => count($storedPaths), 'hidden' => (bool) $product->hidden_by_limit];
    }

    /**
     * @param  list<array<string, mixed>>  $variants
     */
    private function syncVariants(Product $product, array $variants, ?string $sizeOption, ?string $colorOption): void
    {
        $local = $product->variants()->get();
        $used = [];

        foreach ($variants as $variant) {
            $selected = [];

            foreach ((array) ($variant['selectedOptions'] ?? []) as $option) {
                $value = trim((string) ($option['value'] ?? ''));
                $selected[(string) ($option['name'] ?? '')] = $value === '' || $value === 'Default Title' ? null : $value;
            }

            $size = $sizeOption !== null && ($selected[$sizeOption] ?? null) !== null ? mb_substr($selected[$sizeOption], 0, 32) : null;
            $color = $colorOption !== null && ($selected[$colorOption] ?? null) !== null ? mb_substr($selected[$colorOption], 0, 48) : null;
            $gid = (string) $variant['id'];

            $match = $local->first(fn (ProductVariant $candidate): bool => ! isset($used[$candidate->id]) && $candidate->shopify_id === $gid)
                ?? $local->first(fn (ProductVariant $candidate): bool => ! isset($used[$candidate->id]) && $candidate->shopify_id === null && $candidate->matches($size, $color));

            $item = (array) ($variant['inventoryItem'] ?? []);
            $tracked = ($item['tracked'] ?? true) !== false;

            $attributes = [
                'shopify_id' => $gid,
                'shopify_inventory_item_id' => is_string($item['id'] ?? null) ? $item['id'] : null,
                'size' => $size,
                'color' => $color,
            ];

            // Stock here = Shopify's count + what was sold here and not sent yet. Untracked stock in Shopify says nothing.
            if ($tracked) {
                $attributes['stock_qty'] = ShopifySync::localStockFor((int) ($variant['inventoryQuantity'] ?? 0), (int) $match?->shopify_pending_delta);
            }

            if ($match === null) {
                $match = $product->variants()->create(['shop_id' => $product->shop_id, 'stock_qty' => 0, ...$attributes]);
                $local->push($match);
            } else {
                $match->update($attributes);
            }

            $used[$match->id] = true;
        }
    }

    /**
     * By Shopify id, else an unlinked product with the same SKU, else an unlinked one with the same name: a product
     * already linked to another Shopify product is never taken over (two Shopify products may share a title).
     */
    private function findProduct(string $gid, ?string $sku, string $title): ?Product
    {
        return Product::query()->where('shopify_id', $gid)->orderBy('id')->first()
            ?? ($sku !== null ? Product::query()->whereNull('shopify_id')->whereRaw('lower(sku) = ?', [mb_strtolower($sku)])->orderBy('id')->first() : null)
            ?? Product::query()->whereNull('shopify_id')->whereRaw('lower(name) = ?', [mb_strtolower($title)])->orderBy('id')->first();
    }

    /**
     * @param  list<array<string, mixed>>  $variants
     */
    private function firstSku(array $variants): ?string
    {
        foreach ($variants as $variant) {
            $sku = trim((string) ($variant['sku'] ?? ''));

            if ($sku !== '') {
                return $sku;
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $variants
     * @return array<string, mixed>|null
     */
    private function cheapestVariant(array $variants): ?array
    {
        $cheapest = null;
        $lowest = null;

        foreach ($variants as $variant) {
            $price = Money::parse((string) ($variant['price'] ?? ''));

            if ($price !== null && ($lowest === null || $price < $lowest)) {
                $lowest = $price;
                $cheapest = $variant;
            }
        }

        return $cheapest;
    }

    /**
     * Which of the product's options hold the size and which the color (by their names in Shopify).
     *
     * @param  array<int, array<string, mixed>>  $options
     * @return array{0: string|null, 1: string|null}
     */
    public function optionRoles(array $options): array
    {
        usort($options, fn (array $a, array $b): int => (int) ($a['position'] ?? 0) <=> (int) ($b['position'] ?? 0));
        $names = array_map(fn (array $option): string => (string) $option['name'], $options);

        if (count($names) === 1 && in_array(mb_strtolower($names[0]), ['title', 'default title'], true)) {
            return [null, null];
        }

        $size = $color = null;
        $others = [];

        foreach ($names as $name) {
            $lower = mb_strtolower($name);

            if ($size === null && in_array($lower, self::SIZE_OPTIONS, true)) {
                $size = $name;
            } elseif ($color === null && in_array($lower, self::COLOR_OPTIONS, true)) {
                $color = $name;
            } else {
                $others[] = $name;
            }
        }

        foreach ($others as $name) {
            if ($size === null) {
                $size = $name;
            } elseif ($color === null) {
                $color = $name;
            }
        }

        return [$size, $color];
    }

    /**
     * Downloads the product's photos (main one first) and returns where they were stored.
     *
     * @param  array<string, mixed>  $node
     * @return list<string>
     */
    private function downloadPhotos(array $node, Shop $shop): array
    {
        $urls = [];

        foreach ((array) ($node['media']['nodes'] ?? []) as $media) {
            $url = $media['image']['url'] ?? null;

            if (is_string($url) && $url !== '') {
                $urls[] = $url;
            }
        }

        $paths = [];

        foreach (array_slice($urls, 0, 1 + ProductPhoto::MAX) as $url) {
            try {
                $response = Http::timeout(20)->get($url);
                $type = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
                $body = $response->body();

                if (! $response->successful() || ! isset(self::PHOTO_TYPES[$type]) || $body === '' || strlen($body) > self::MAX_PHOTO_BYTES) {
                    Log::info('Shopify photo skipped', ['url' => $url, 'status' => $response->status(), 'type' => $type]);

                    continue;
                }

                $path = 'products/'.$shop->id.'/'.Str::uuid()->toString().'.'.self::PHOTO_TYPES[$type];

                if (Storage::disk(config('filesystems.default'))->put($path, $body, 'private')) {
                    $paths[] = $path;
                }
            } catch (Throwable $exception) {
                Log::info('Shopify photo skipped', ['url' => $url, 'error' => Redactor::scrub($exception->getMessage())]);
            }
        }

        return $paths;
    }

    private function plainText(string $html): string
    {
        $spaced = (string) preg_replace('#</(p|div|li|h[1-6]|tr)>|<br\s*/?>#i', ' ', $html);
        $text = html_entity_decode(strip_tags($spaced), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, 2000);
    }
}
