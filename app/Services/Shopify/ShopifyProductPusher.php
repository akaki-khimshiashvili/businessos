<?php

namespace App\Services\Shopify;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\ShopifyStore;
use App\Services\Catalog\ProductCategories;
use App\Support\Redactor;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Sends a product made or edited here to the connected Shopify store: title (English name when there is one),
 * description, type, status, prices, SKU, cost, sizes / colors with their stock, and the main photo.
 *
 * - A product without a Shopify id is created there (one call, with its variants and stock), and the ids Shopify
 *   gives are kept on the product and its variants.
 * - A linked product is updated; variants added here are added there. Variants removed here are NOT removed in
 *   Shopify (a variant there may have sales history), and nothing is ever deleted in Shopify.
 * - Stock after the first send travels as changes (see ShopifyStockPusher), never from here.
 * - A photo that fails to upload is logged and does not fail the product.
 *
 * Runs with the shop as the current shop, in "receiving" mode (what Shopify answers is written without echoing).
 */
class ShopifyProductPusher
{
    private const SIZE_OPTION = 'Size';

    private const COLOR_OPTION = 'Color';

    private const DEFAULT_VALUE = 'Default';

    private const PHOTO_TYPES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

    private const RETURNED_VARIANTS = 'variants(first: 100) { nodes { id selectedOptions { name value } inventoryItem { id } } }';

    public function __construct(
        private ShopifyClient $shopify,
        private ShopifyProductImporter $importer,
        private ProductCategories $categories,
        private CurrentShop $currentShop,
    ) {}

    /**
     * @throws ShopifyApiException
     */
    public function push(ShopifyStore $store, Product $product): void
    {
        $shop = Shop::query()->findOrFail($store->shop_id);

        // One send per product at a time: a second one waits and then sees the Shopify id the first saved, so a
        // product is never created twice in Shopify.
        Cache::lock("shopify-product-push-{$product->id}", 300)->block(120, fn () => ShopifySync::receiving(fn () => $this->currentShop->runAs($shop, function () use ($store, $product, $shop): void {
            $product = Product::query()->with('variants')->find($product->id);

            if ($product === null) {
                return;
            }

            if (blank($store->location_id)) {
                $this->shopify->locateStockLocation($store);
            }

            if ($product->shopify_id === null) {
                $this->create($store, $product, $shop);
            } else {
                $this->update($store, $product, $shop);
            }
        })));
    }

    /**
     * A product deleted here is hidden in Shopify (status DRAFT), never deleted there.
     *
     * @throws ShopifyApiException
     */
    public function archive(ShopifyStore $store, string $gid): void
    {
        $this->mutate($store, <<<'GRAPHQL'
            mutation ($product: ProductUpdateInput!) {
                productUpdate(product: $product) { product { id } userErrors { field message } }
            }
            GRAPHQL, ['product' => ['id' => $gid, 'status' => 'DRAFT']], 'productUpdate');
    }

    /**
     * @throws ShopifyApiException
     */
    private function create(ShopifyStore $store, Product $product, Shop $shop): void
    {
        $variants = $this->variantsToSend($product);
        $hasSize = $variants->contains(fn (ProductVariant $variant): bool => filled($variant->size));
        $hasColor = $variants->contains(fn (ProductVariant $variant): bool => filled($variant->color));

        $input = [...$this->productFields($product, $shop)];
        $options = [];

        if ($hasSize) {
            $options[] = ['name' => self::SIZE_OPTION, 'values' => $variants->map(fn (ProductVariant $variant): string => $variant->size ?: self::DEFAULT_VALUE)->unique()->map(fn (string $name): array => ['name' => $name])->values()->all()];
        }

        if ($hasColor) {
            $options[] = ['name' => self::COLOR_OPTION, 'values' => $variants->map(fn (ProductVariant $variant): string => $variant->color ?: self::DEFAULT_VALUE)->unique()->map(fn (string $name): array => ['name' => $name])->values()->all()];
        }

        if ($options === []) {
            $options[] = ['name' => 'Title', 'values' => [['name' => 'Default Title']]];
        }

        $input['productOptions'] = $options;
        $input['variants'] = $variants->map(function (ProductVariant $variant) use ($product, $hasSize, $hasColor, $store): array {
            $optionValues = [];

            if ($hasSize) {
                $optionValues[] = ['optionName' => self::SIZE_OPTION, 'name' => $variant->size ?: self::DEFAULT_VALUE];
            }

            if ($hasColor) {
                $optionValues[] = ['optionName' => self::COLOR_OPTION, 'name' => $variant->color ?: self::DEFAULT_VALUE];
            }

            if ($optionValues === []) {
                $optionValues[] = ['optionName' => 'Title', 'name' => 'Default Title'];
            }

            $row = [
                'optionValues' => $optionValues,
                ...$this->priceField($store, $product),
                'inventoryItem' => ['tracked' => true, ...($product->cost_price > 0 && ! $store->currencyMismatch() ? ['cost' => $this->decimal($product->cost_price)] : [])],
            ];

            if (filled($product->sku)) {
                $row['sku'] = $product->sku;
            }

            if (filled($store->location_id)) {
                $row['inventoryQuantities'] = [['locationId' => $store->location_id, 'name' => 'available', 'quantity' => max(0, $variant->stock_qty)]];
            }

            return $row;
        })->values()->all();

        $data = $this->mutate($store, <<<'GRAPHQL'
            mutation ($input: ProductSetInput!) {
                productSet(synchronous: true, input: $input) {
                    product { id handle variants(first: 100) { nodes { id selectedOptions { name value } inventoryItem { id } } } }
                    userErrors { field message }
                }
            }
            GRAPHQL, ['input' => $input], 'productSet');

        $remote = (array) ($data['productSet']['product'] ?? []);

        if (! is_string($remote['id'] ?? null)) {
            throw new ShopifyApiException('Shopify did not return the new product.', 422);
        }

        Product::query()->whereKey($product->id)->update(['shopify_id' => $remote['id'], 'shopify_handle' => is_string($remote['handle'] ?? null) ? $remote['handle'] : null]);
        $this->linkVariants($variants, (array) ($remote['variants']['nodes'] ?? []), $hasSize ? self::SIZE_OPTION : null, $hasColor ? self::COLOR_OPTION : null);

        $paths = array_values(array_filter([$product->image_path, ...$product->photos()->pluck('path')->all()]));
        $this->sendPhotos($store, $product, $remote['id'], $paths);
    }

    /**
     * @throws ShopifyApiException
     */
    private function update(ShopifyStore $store, Product $product, Shop $shop): void
    {
        $gid = (string) $product->shopify_id;

        $this->mutate($store, <<<'GRAPHQL'
            mutation ($product: ProductUpdateInput!) {
                productUpdate(product: $product) { product { id } userErrors { field message } }
            }
            GRAPHQL, ['product' => ['id' => $gid, ...$this->productFields($product, $shop)]], 'productUpdate');

        $current = (array) ($this->shopify->graphql($store, 'query ($id: ID!) { product(id: $id) { id options { name position } } }', ['id' => $gid])['product'] ?? []);

        if ($current === []) {
            Log::info('Shopify product to update is gone', ['store' => $store->domain, 'product' => $gid]);

            return;
        }

        $linked = $product->variants->filter(fn (ProductVariant $variant): bool => filled($variant->shopify_id));

        if ($linked->isNotEmpty()) {
            $this->mutate($store, <<<'GRAPHQL'
                mutation ($productId: ID!, $variants: [ProductVariantsBulkInput!]!) {
                    productVariantsBulkUpdate(productId: $productId, variants: $variants) { userErrors { field message } }
                }
                GRAPHQL, ['productId' => $gid, 'variants' => $linked->map(fn (ProductVariant $variant): array => [
                'id' => $variant->shopify_id,
                ...$this->priceField($store, $product),
                'inventoryItem' => [
                    ...(filled($product->sku) ? ['sku' => $product->sku] : []),
                    ...($product->cost_price > 0 && ! $store->currencyMismatch() ? ['cost' => $this->decimal($product->cost_price)] : []),
                ],
            ])->values()->all()], 'productVariantsBulkUpdate');
        }

        $unlinked = $this->variantsToSend($product)->filter(fn (ProductVariant $variant): bool => blank($variant->shopify_id))->values();

        if ($unlinked->isNotEmpty()) {
            $this->createVariants($store, $product, $gid, $unlinked, (array) ($current['options'] ?? []));
        }

        $this->sendPhotos($store, $product, $gid, $product->image_path !== null && $product->image_path !== $product->shopify_image_path ? [$product->image_path] : []);
    }

    /**
     * Adds the variants made here after the product was sent, using the option names the product has in Shopify now.
     *
     * @param  Collection<int, ProductVariant>  $variants
     * @param  array<int, array<string, mixed>>  $options
     *
     * @throws ShopifyApiException
     */
    private function createVariants(ShopifyStore $store, Product $product, string $gid, Collection $variants, array $options): void
    {
        [$sizeOption, $colorOption] = $this->importer->optionRoles($options);

        if ($sizeOption === null && $colorOption === null) {
            Log::info('Shopify product has no size or color option for the new variants', ['store' => $store->domain, 'product' => $gid]);

            return;
        }

        $rows = $variants->map(function (ProductVariant $variant) use ($product, $store, $sizeOption, $colorOption): array {
            $optionValues = [];

            if ($sizeOption !== null) {
                $optionValues[] = ['optionName' => $sizeOption, 'name' => $variant->size ?: self::DEFAULT_VALUE];
            }

            if ($colorOption !== null) {
                $optionValues[] = ['optionName' => $colorOption, 'name' => $variant->color ?: self::DEFAULT_VALUE];
            }

            return [
                'optionValues' => $optionValues,
                ...$this->priceField($store, $product),
                'inventoryItem' => [
                    'tracked' => true,
                    ...(filled($product->sku) ? ['sku' => $product->sku] : []),
                    ...($product->cost_price > 0 && ! $store->currencyMismatch() ? ['cost' => $this->decimal($product->cost_price)] : []),
                ],
                ...(filled($store->location_id) ? ['inventoryQuantities' => [['locationId' => $store->location_id, 'availableQuantity' => max(0, $variant->stock_qty)]]] : []),
            ];
        })->values()->all();

        $data = $this->mutate($store, <<<'GRAPHQL'
            mutation ($productId: ID!, $variants: [ProductVariantsBulkInput!]!) {
                productVariantsBulkCreate(productId: $productId, variants: $variants) {
                    productVariants { id selectedOptions { name value } inventoryItem { id } }
                    userErrors { field message }
                }
            }
            GRAPHQL, ['productId' => $gid, 'variants' => $rows], 'productVariantsBulkCreate');

        $this->linkVariants($variants, (array) ($data['productVariantsBulkCreate']['productVariants'] ?? []), $sizeOption, $colorOption);
    }

    /**
     * Which local variants to send: the product's own, or (when it has no sizes or colors) just one.
     *
     * @return Collection<int, ProductVariant>
     */
    private function variantsToSend(Product $product): Collection
    {
        $variants = $product->variants->values();
        $hasOptions = $variants->contains(fn (ProductVariant $variant): bool => filled($variant->size) || filled($variant->color));

        if ($variants->isEmpty()) {
            $variant = new ProductVariant(['stock_qty' => 0]);

            return collect([$variant]);
        }

        return $hasOptions ? $variants : $variants->take(1);
    }

    /**
     * Keeps the ids Shopify gave (variant and its stock record) on the local variants, matched by size and color.
     *
     * @param  Collection<int, ProductVariant>  $local
     * @param  array<int, array<string, mixed>>  $remote
     */
    private function linkVariants(Collection $local, array $remote, ?string $sizeOption, ?string $colorOption): void
    {
        $taken = [];

        foreach ($remote as $node) {
            $selected = [];

            foreach ((array) ($node['selectedOptions'] ?? []) as $option) {
                $selected[(string) ($option['name'] ?? '')] = (string) ($option['value'] ?? '');
            }

            $match = $local->first(function (ProductVariant $variant) use ($selected, $sizeOption, $colorOption, $taken): bool {
                if ($variant->id === null || isset($taken[$variant->id])) {
                    return false;
                }

                if ($sizeOption === null && $colorOption === null) {
                    return true;
                }

                return ($sizeOption === null || mb_strtolower($variant->size ?: self::DEFAULT_VALUE) === mb_strtolower($selected[$sizeOption] ?? ''))
                    && ($colorOption === null || mb_strtolower($variant->color ?: self::DEFAULT_VALUE) === mb_strtolower($selected[$colorOption] ?? ''));
            });

            if ($match === null || ! is_string($node['id'] ?? null)) {
                continue;
            }

            $taken[$match->id] = true;
            ProductVariant::query()->whereKey($match->id)->update([
                'shopify_id' => $node['id'],
                'shopify_inventory_item_id' => is_string($node['inventoryItem']['id'] ?? null) ? $node['inventoryItem']['id'] : null,
                'shopify_pending_delta' => 0,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function productFields(Product $product, Shop $shop): array
    {
        $type = $product->category;

        if (filled($type)) {
            $type = $this->categories->englishNames($shop, [$type])[$type] ?? $type;
        }

        return [
            'title' => filled($product->name_en) ? $product->name_en : $product->name,
            'descriptionHtml' => preg_replace('/\R/u', '<br>', e((string) $product->description)),
            'productType' => (string) $type,
            // Hidden only by the plan's product limit: Shopify keeps selling it as it was.
            ...($product->hidden_by_limit ? [] : ['status' => $product->is_active ? 'ACTIVE' : 'DRAFT']),
        ];
    }

    /**
     * The variant's price for Shopify; nothing when the Shopify store sells in another currency (its prices stay as they are).
     *
     * @return array<string, string>
     */
    private function priceField(ShopifyStore $store, Product $product): array
    {
        return $store->currencyMismatch() ? [] : ['price' => $this->decimal($product->sell_price)];
    }

    private function decimal(int $tetri): string
    {
        return number_format($tetri / 100, 2, '.', '');
    }

    /**
     * Runs a mutation and fails when Shopify reports user errors.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     *
     * @throws ShopifyApiException
     */
    private function mutate(ShopifyStore $store, string $query, array $variables, string $field): array
    {
        $data = $this->shopify->graphql($store, $query, $variables);
        $errors = $data[$field]['userErrors'] ?? [];

        if ($errors !== []) {
            throw new ShopifyApiException("Shopify did not accept {$field}: ".mb_strimwidth((string) ($errors[0]['message'] ?? json_encode($errors)), 0, 200, '…'), 422);
        }

        return $data;
    }

    /**
     * Uploads photos through Shopify's staged upload and attaches them to the product. Photo trouble is only logged.
     *
     * @param  list<string>  $paths
     */
    private function sendPhotos(ShopifyStore $store, Product $product, string $gid, array $paths): void
    {
        if ($paths === []) {
            return;
        }

        try {
            $disk = Storage::disk(config('filesystems.default'));
            $media = [];

            foreach ($paths as $path) {
                $resourceUrl = $this->stageUpload($store, $path, $disk->get($path));

                if ($resourceUrl !== null) {
                    $media[] = ['originalSource' => $resourceUrl, 'mediaContentType' => 'IMAGE', 'alt' => (string) $product->name];
                }
            }

            if ($media === []) {
                return;
            }

            $this->mutate($store, <<<'GRAPHQL'
                mutation ($product: ProductUpdateInput!, $media: [CreateMediaInput!]) {
                    productUpdate(product: $product, media: $media) { product { id } userErrors { field message } }
                }
                GRAPHQL, ['product' => ['id' => $gid], 'media' => $media], 'productUpdate');

            if ($product->image_path !== null) {
                Product::query()->whereKey($product->id)->update(['shopify_image_path' => $product->image_path]);
            }
        } catch (Throwable $exception) {
            if ($exception instanceof ShopifyApiException && $exception->isUnauthorized()) {
                throw $exception;
            }

            Log::warning('Shopify photo not sent', ['store' => $store->domain, 'product' => $product->id, 'error' => Redactor::scrub($exception->getMessage())]);
        }
    }

    /**
     * Gives Shopify the file and returns the address it can be attached from; null when the file could not be sent.
     *
     * @throws ShopifyApiException
     */
    private function stageUpload(ShopifyStore $store, string $path, ?string $bytes): ?string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = self::PHOTO_TYPES[$extension] ?? null;

        if ($bytes === null || $bytes === '' || $mime === null) {
            return null;
        }

        $filename = basename($path);
        $data = $this->mutate($store, <<<'GRAPHQL'
            mutation ($input: [StagedUploadInput!]!) {
                stagedUploadsCreate(input: $input) {
                    stagedTargets { url resourceUrl parameters { name value } }
                    userErrors { field message }
                }
            }
            GRAPHQL, ['input' => [['resource' => 'IMAGE', 'filename' => $filename, 'mimeType' => $mime, 'httpMethod' => 'POST']]], 'stagedUploadsCreate');

        $target = (array) ($data['stagedUploadsCreate']['stagedTargets'][0] ?? []);

        if (! is_string($target['url'] ?? null) || ! is_string($target['resourceUrl'] ?? null)) {
            return null;
        }

        try {
            $request = Http::timeout(60);

            foreach ((array) ($target['parameters'] ?? []) as $parameter) {
                $request = $request->attach((string) $parameter['name'], (string) $parameter['value']);
            }

            $response = $request->attach('file', $bytes, $filename)->post($target['url']);
        } catch (ConnectionException $exception) {
            throw new ShopifyApiException('The photo could not be sent to Shopify.', 0, $exception);
        }

        return $response->successful() ? $target['resourceUrl'] : null;
    }
}
