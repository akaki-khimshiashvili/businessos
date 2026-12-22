<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\ProductPhoto;
use App\Models\ProductVariant;
use App\Services\Website\ProductPhotos;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Saves a product together with its variants in one transaction, and manages its private image.
 * Every change to the catalog lets the shop re-detect what it sells.
 */
class ProductService
{
    public function __construct(private ShopTypeDetector $shopType, private ProductPhotoMatcher $photos, private ProductCategories $categories) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array{id: int|null, size: string|null, color: string|null, stock_qty: int}>  $variants
     */
    public function save(Product $product, array $attributes, array $variants, ?UploadedFile $image = null, bool $removeImage = false): Product
    {
        $oldImage = $product->image_path;

        DB::transaction(function () use ($product, $attributes, $variants, $image, $removeImage): void {
            $product->fill($attributes);

            // A new product without a category gets one from its name, so the website can shelve it right away.
            if (! $product->exists && blank($product->category)) {
                $type = app(CurrentShop::class)->get()?->type();
                $product->category = $type !== null ? $this->categories->guess($product->name, $type) : null;
            }

            if ($image !== null) {
                $product->image_path = $image->storeAs(
                    'products/'.($product->shop_id ?? app(CurrentShop::class)->id()),
                    Str::uuid()->toString().'.'.$image->extension(),
                    ['disk' => config('filesystems.default'), 'visibility' => 'private'],
                ) ?: null;
            } elseif ($removeImage) {
                $product->image_path = null;
            }

            $product->save();
            $this->syncVariants($product, $variants);
        });

        if ($oldImage !== null && $oldImage !== $product->image_path) {
            Storage::disk(config('filesystems.default'))->delete($oldImage);
            app(ProductPhotos::class)->forget($oldImage);
        }

        // A new or removed photo: refresh its fingerprint, so buyers' photos of it can be recognised.
        if ($oldImage !== $product->image_path) {
            $this->photos->remember($product);

            // The website's sizes of the new photo, made after the answer is sent: the first buyer gets them at once.
            if ($product->image_path !== null) {
                $path = $product->image_path;
                defer(fn () => app(ProductPhotos::class)->prepare($path));
            }
        }

        $this->shopType->refresh($product->shop);

        return $product;
    }

    /**
     * Adds photos after the main one and removes the ones asked for (ids of this product's photos only).
     *
     * @param  list<UploadedFile>  $uploads
     * @param  list<int>  $removeIds
     */
    public function syncPhotos(Product $product, array $uploads, array $removeIds = []): void
    {
        $removed = $product->photos()->whereIn('id', $removeIds)->get();

        foreach ($removed as $photo) {
            $photo->delete();
            $this->forgetFile($photo->path);
        }

        $position = (int) $product->photos()->max('position');
        $count = $product->photos()->count();

        foreach ($uploads as $upload) {
            if ($count >= ProductPhoto::MAX) {
                break;
            }

            $path = $upload->storeAs(
                'products/'.$product->shop_id,
                Str::uuid()->toString().'.'.$upload->extension(),
                ['disk' => config('filesystems.default'), 'visibility' => 'private'],
            );

            if ($path === false) {
                continue;
            }

            $product->photos()->create(['shop_id' => $product->shop_id, 'path' => $path, 'position' => ++$position]);
            $count++;
            defer(fn () => app(ProductPhotos::class)->prepare($path));
        }
    }

    public function delete(Product $product): void
    {
        $files = [$product->image_path, ...$product->photos()->pluck('path')->all()];
        $shop = $product->shop;
        $product->delete();
        $this->shopType->refresh($shop);

        foreach (array_filter($files) as $file) {
            $this->forgetFile($file);
        }
    }

    /** The width of the small copy the app's lists draw. */
    public const THUMB_WIDTH = 400;

    /**
     * Short-lived signed link to one of the product's extra photos, or to its small copy.
     */
    public static function photoUrl(ProductPhoto $photo, bool $thumb = false): string
    {
        return URL::temporarySignedRoute('products.photo', self::linkExpiry(), array_filter([
            'product' => $photo->product_id,
            'photo' => $photo->id,
            'w' => $thumb ? self::THUMB_WIDTH : null,
        ]));
    }

    private function forgetFile(string $path): void
    {
        Storage::disk(config('filesystems.default'))->delete($path);
        app(ProductPhotos::class)->forget($path);
    }

    /**
     * Short-lived signed link to the private image.
     */
    public static function imageUrl(Product $product, bool $download = false, bool $thumb = false): ?string
    {
        if ($product->image_path === null) {
            return null;
        }

        return URL::temporarySignedRoute('products.image', self::linkExpiry(), array_filter([
            'product' => $product->id,
            'v' => substr(md5($product->image_path), 0, 8),
            // Saved as a file (post kit) instead of shown.
            'download' => $download ? 1 : null,
            'w' => $thumb ? self::THUMB_WIDTH : null,
        ]));
    }

    /**
     * A small copy of the image, for lists and pickers.
     */
    public static function thumbUrl(Product $product): ?string
    {
        return self::imageUrl($product, thumb: true);
    }

    /**
     * The same for a whole hour, so a link stays the same between page views and the browser keeps the picture; it works
     * for one to two hours more.
     */
    private static function linkExpiry(): CarbonInterface
    {
        return now()->startOfHour()->addHours(2);
    }

    /**
     * Keep variants that are still listed (matched by id), create new ones, delete the rest.
     *
     * @param  list<array{id: int|null, size: string|null, color: string|null, stock_qty: int}>  $variants
     */
    private function syncVariants(Product $product, array $variants): void
    {
        $existing = $product->variants()->get()->keyBy('id');
        $keep = [];

        foreach ($variants as $data) {
            $variant = $data['id'] !== null ? $existing->get($data['id']) : null;
            $fields = ['size' => $data['size'], 'color' => $data['color'], 'stock_qty' => $data['stock_qty']];

            if ($variant instanceof ProductVariant) {
                $variant->update($fields);
            } else {
                $variant = $product->variants()->create($fields);
            }

            $keep[] = $variant->id;
        }

        $product->variants()->whereNotIn('id', $keep)->delete();
    }
}
