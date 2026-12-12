<?php

namespace App\Services\Website;

use App\Enums\ChannelProvider;
use App\Enums\OrderStatus;
use App\Enums\PaymentType;
use App\Models\ChannelConnection;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductPhoto;
use App\Models\ProductVariant;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\ShopifyStore;
use App\Models\ShopWebsite;
use App\Services\Catalog\CategoryPhotos;
use App\Services\Catalog\ProductCategories;
use App\Services\Catalog\ProductService;
use App\Services\Catalog\PromotionPricer;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * What a shop's website shows, as one JSON document: the shop, how buyers reach it, and its active products with
 * today's prices (sales included), categories and which sizes and colors are available.
 *
 * Public on purpose, so it holds only what a buyer may see: no cost prices, no exact stock counts, no hidden products.
 */
class StorefrontCatalog
{
    public function __construct(private CurrentShop $currentShop, private PromotionPricer $pricer, private ProductCategories $categories, private CategoryPhotos $categoryPhotos) {}

    /**
     * @return array<string, mixed>
     */
    public function build(ShopWebsite $website, ?Shop $shop = null, bool $preview = false): array
    {
        $shop ??= Shop::query()->findOrFail($website->shop_id);

        return $this->currentShop->runAs($shop, fn (): array => $this->document($website, $shop, $preview));
    }

    /**
     * The address of a product's page on the shop's store: the link buyers copy into a chat. A product linked to the
     * shop's Shopify store points to its Shopify page; otherwise to the BusinessOS website.
     */
    public static function productUrl(?ShopWebsite $website, Product $product): ?string
    {
        $shopify = filled($product->shopify_handle) ? ShopifyStore::withoutGlobalScope(ShopScope::class)->where('shop_id', $product->shop_id)->first() : null;

        if ($shopify !== null) {
            return $shopify->publicUrl().'/products/'.$product->shopify_handle;
        }

        return $website?->url === null ? null : rtrim($website->url, '/').'/p/'.$product->id.'-'.self::slug($product->name);
    }

    /**
     * @param  bool  $preview  For the owner's preview: photos through the signed-in links (the public ones only work once published)
     * @return array<string, mixed>
     */
    private function document(ShopWebsite $website, Shop $shop, bool $preview): array
    {
        $lowThreshold = (int) config('businessos.stock.low_threshold');
        [$firstOption, $secondOption] = $shop->optionLabels(config('app.locale'));
        $ranks = $this->bestsellerRanks();

        $products = Product::query()
            ->where('is_active', true)
            ->with('variants', 'photos')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Product $product): array => [...$this->product($website, $product, $lowThreshold, $preview), 'rank' => $ranks[$product->id] ?? null])
            // The preview keeps sold-out items, so switching "Show sold-out items" shows the difference at once.
            ->filter(fn (array $product): bool => $preview || $website->showsSoldOut() || $product['available'])
            ->values();

        // Shelves in the owner's order, then the order a buyer of this kind of shop expects; the rest biggest first.
        $categories = $this->categories->arrange($shop, $products->pluck('category')->filter()->countBy()->all());
        // English names for the website's English version (null: the name as it is).
        $english = $this->categories->englishNames($shop, array_column($categories, 'name'));
        // The photo the owner chose for a category (null: the site uses its best-selling item's).
        $chosen = $this->categoryPhotos->chosen($shop);
        $categories = array_map(fn (array $category): array => [
            ...$category,
            'nameEn' => $english[$category['name']] ?? null,
            ...$this->categoryPhoto($website, $chosen[$category['name']] ?? null, $products, $preview),
        ], $categories);
        $products = $products->map(fn (array $product): array => [...$product, 'categoryEn' => $product['category'] !== null ? ($english[$product['category']] ?? null) : null]);

        $deliveryFee = $shop->defaultDeliveryFee();

        return [
            'shop' => [
                'name' => $shop->name,
                'logo' => $this->logo($website, $preview),
                'tagline' => $website->tagline(),
                'about' => $website->about(),
                'city' => $shop->city,
                'type' => $shop->type()->value,
                // The prices' currency, and whether the shop is Georgian (other shops' sites open in English).
                'currency' => $shop->currency()->value,
                'isGeorgian' => $shop->isGeorgian(),
                'deliveryFee' => $deliveryFee,
                // Prices by city or district (tetri), the time windows buyers pick from and the last time for same-day delivery.
                'deliveryZones' => $shop->deliveryZones(),
                'deliverySlots' => $shop->deliverySlots(),
                'sameDayUntil' => $shop->sameDayUntil(),
                // The owner's answers to what buyers often ask.
                // The text is kept for sites published before the questions were listed one by one.
                'faq' => $shop->faq(),
                'faqItems' => $shop->faqItems(),
                // How buyers may pay, as the owner set it in Settings, with the platform's own names for each in both languages.
                'paymentMethods' => array_map(fn (PaymentType $type): string => $type->value, $shop->paymentMethods()),
                'paymentLabels' => collect($shop->paymentMethods())->mapWithKeys(fn (PaymentType $type): array => [
                    $type->value => ['ka' => __($type->label(), [], 'ka'), 'en' => __($type->label(), [], 'en')],
                ])->all(),
                'acceptsReturns' => $shop->acceptsReturns(),
                'returnPolicy' => $shop->returnPolicy(),
                'options' => [$firstOption, $secondOption],
                'showSoldOut' => $website->showsSoldOut(),
            ],
            'template' => $website->template->value,
            'look' => $website->look() ?: null,
            'heroPhotos' => array_map(fn (array $photo): array => self::heroPhoto($website, $photo, $preview), $website->heroPhotos()),
            'contacts' => $this->contacts($website, $shop),
            'categories' => $categories,
            'products' => $products->all(),
            'updatedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function product(ShopWebsite $website, Product $product, int $lowThreshold, bool $preview): array
    {
        $sale = $this->pricer->itemPromotion($product);
        $stock = $product->variants->sum('stock_qty');

        return [
            'id' => $product->id,
            'slug' => $product->id.'-'.self::slug($product->name),
            'name' => $product->name,
            'nameEn' => filled($product->name_en) ? $product->name_en : null,
            'description' => filled($product->description) ? $product->description : null,
            'category' => $product->category,
            'price' => $sale['price'] ?? $product->sell_price,
            'regularPrice' => $sale !== null ? $product->sell_price : null,
            'sale' => $sale['promotion']->name ?? null,
            ...$this->photo($website, $product, $preview),
            'gallery' => $product->photos->map(fn (ProductPhoto $photo): array => $this->extraPhoto($website, $photo, $preview))->all(),
            'sizes' => $product->variants->pluck('size')->filter()->unique()->values()->all(),
            'colors' => $product->variants->pluck('color')->filter()->unique()->values()->all(),
            'variants' => $product->variants->map(fn (ProductVariant $variant): array => [
                'size' => $variant->size,
                'color' => $variant->color,
                'available' => $variant->stock_qty > 0,
            ])->all(),
            'available' => $stock > 0,
            'fewLeft' => $stock > 0 && $stock <= $lowThreshold,
            'addedAt' => $product->created_at->toIso8601String(),
        ];
    }

    /**
     * @return array{image: string, tone: string|null}|null
     */
    private function logo(ShopWebsite $website, bool $preview): ?array
    {
        $logo = config('businessos.website.logo_upload') ? $website->logo() : null;

        if ($logo === null) {
            return null;
        }

        return [
            'image' => $preview
                ? URL::route('website.logo.image', ['logo' => $logo['id']])
                : URL::route('storefront.logo', ['subdomain' => $website->subdomain, 'logo' => $logo['id']]),
            'tone' => $logo['tone'],
        ];
    }

    /**
     * @param  array{product: int}|array{file: string}|null  $choice
     * @param  Collection<int, array<string, mixed>>  $products  what the site shows; a chosen product that is not among them falls back to automatic
     * @return array{image: string|null, srcset: string|null}
     */
    private function categoryPhoto(ShopWebsite $website, ?array $choice, Collection $products, bool $preview): array
    {
        if (isset($choice['file'])) {
            if ($preview) {
                return ['image' => URL::route('products.categories.photo', ['photo' => $choice['file']]), 'srcset' => null];
            }

            $url = fn (int $width): string => URL::route('storefront.category', ['subdomain' => $website->subdomain, 'photo' => $choice['file'], 'w' => $width]);

            return [
                'image' => $url(1200),
                'srcset' => implode(', ', array_map(fn (int $width): string => $url($width).' '.$width.'w', ProductPhotos::WIDTHS)),
            ];
        }

        $product = isset($choice['product']) ? $products->firstWhere('id', $choice['product']) : null;

        return ['image' => $product['image'] ?? null, 'srcset' => $product['srcset'] ?? null];
    }

    /**
     * The product's photo: a large one (product page, link previews) and the sizes cards pick from by screen width.
     * The owner's preview shows the uploaded photo through its signed link (the public ones work once published).
     *
     * @return array{image: string|null, srcset: string|null}
     */
    private function photo(ShopWebsite $website, Product $product, bool $preview): array
    {
        if ($product->image_path === null) {
            return ['image' => null, 'srcset' => null];
        }

        if ($preview) {
            return ['image' => ProductService::imageUrl($product), 'srcset' => null];
        }

        $url = fn (int $width): string => URL::route('storefront.image', [
            'subdomain' => $website->subdomain,
            'product' => $product->id,
            'v' => substr(md5($product->image_path), 0, 8),
            'w' => $width,
        ]);

        return [
            'image' => $url(1200),
            'srcset' => implode(', ', array_map(fn (int $width): string => $url($width).' '.$width.'w', ProductPhotos::WIDTHS)),
        ];
    }

    /**
     * One of the product's photos after the main one, the same way as the main one.
     *
     * @return array{image: string, srcset: string|null}
     */
    private function extraPhoto(ShopWebsite $website, ProductPhoto $photo, bool $preview): array
    {
        if ($preview) {
            return ['image' => ProductService::photoUrl($photo), 'srcset' => null];
        }

        $url = fn (int $width): string => URL::route('storefront.photo', [
            'subdomain' => $website->subdomain,
            'product' => $photo->product_id,
            'photo' => $photo->id,
            'v' => substr(md5($photo->path), 0, 8),
            'w' => $width,
        ]);

        return [
            'image' => $url(1200),
            'srcset' => implode(', ', array_map(fn (int $width): string => $url($width).' '.$width.'w', ProductPhotos::WIDTHS)),
        ];
    }

    /**
     * A photo the owner chose for the hero, with the product it links to (null: none). The owner's preview reads it
     * through the app (signed in); the published site through its public link.
     *
     * @param  array{id: string, product: int|null}  $photo
     * @return array{id: string, image: string, srcset: string|null, product: int|null}
     */
    public static function heroPhoto(ShopWebsite $website, array $photo, bool $preview): array
    {
        if ($preview) {
            return ['id' => $photo['id'], 'image' => URL::route('website.hero.image', ['photo' => $photo['id']]), 'srcset' => null, 'product' => $photo['product'] ?? null];
        }

        $url = fn (int $width): string => URL::route('storefront.hero', ['subdomain' => $website->subdomain, 'photo' => $photo['id'], 'w' => $width]);

        return [
            'id' => $photo['id'],
            'image' => $url(1200),
            'srcset' => implode(', ', array_map(fn (int $width): string => $url($width).' '.$width.'w', ProductPhotos::WIDTHS)),
            'product' => $photo['product'] ?? null,
        ];
    }

    /**
     * Bestsellers of the last four months as places (1 = sold the most), for the "Popular" order. Places only, never
     * how many were sold: the page is public.
     *
     * @return array<int, int> product id => place
     */
    private function bestsellerRanks(): array
    {
        $sold = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('product_variants', 'product_variants.id', '=', 'order_items.variant_id')
            ->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::Returned->value])
            ->where('orders.created_at', '>=', now()->subMonths(4))
            ->groupBy('product_variants.product_id')
            ->orderByRaw('sum(order_items.qty) desc')
            ->limit(200)
            ->pluck('product_variants.product_id');

        return $sold->values()->mapWithKeys(fn (mixed $productId, int $index): array => [(int) $productId => $index + 1])->all();
    }

    /**
     * Where the "Order on …" buttons lead: the shop's Instagram and Facebook Page (connected accounts) and WhatsApp
     * (the shop's phone), minus the ones the owner switched off.
     *
     * @return array{instagram: array{name: string, url: string}|null, messenger: array{name: string, url: string}|null, whatsapp: array{name: string, url: string, phone: string}|null}
     */
    private function contacts(ShopWebsite $website, Shop $shop): array
    {
        $connections = ChannelConnection::query()->where('is_demo', false)->get();
        $instagram = $connections->first(fn (ChannelConnection $connection): bool => $connection->provider === ChannelProvider::Instagram && filled($connection->username));
        $facebook = $connections->first(fn (ChannelConnection $connection): bool => $connection->provider === ChannelProvider::Facebook);
        $phone = preg_replace('/\D+/', '', (string) $shop->phone) ?: null;

        return [
            'instagram' => $instagram !== null && $website->offersContact('instagram')
                ? ['name' => '@'.$instagram->username, 'url' => 'https://ig.me/m/'.$instagram->username]
                : null,
            'messenger' => $facebook !== null && $website->offersContact('messenger')
                ? ['name' => $facebook->name, 'url' => 'https://m.me/'.$facebook->external_id]
                : null,
            'whatsapp' => $phone !== null && $website->offersContact('whatsapp')
                ? ['name' => '+'.$phone, 'url' => 'https://wa.me/'.$phone, 'phone' => '+'.$phone]
                : null,
        ];
    }

    /**
     * A Latin slug for the address (Georgian names are spelled out in Latin letters, so links stay readable).
     */
    public static function slug(string $text): string
    {
        return Str::slug(Transliterator::latin($text)) ?: 'item';
    }
}
