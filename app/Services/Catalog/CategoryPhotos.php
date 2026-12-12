<?php

namespace App\Services\Catalog;

use App\Models\Shop;
use App\Services\Website\HeroPhotos;
use App\Services\Website\ProductPhotos;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The photo a category shows on the website. Nothing kept means automatic: the photo of its best-selling item. The owner
 * can instead point at one product's photo (it follows that product) or upload one of their own.
 */
class CategoryPhotos
{
    public const FOLDER = 'category-photos';

    public function __construct(private HeroPhotos $images, private ProductPhotos $sizes) {}

    public static function path(int $shopId, string $id): string
    {
        return self::FOLDER."/{$shopId}/{$id}.jpg";
    }

    /**
     * The categories with a photo the owner chose.
     *
     * @return array<string, array{product: int}|array{file: string}> category name => choice
     */
    public function chosen(Shop $shop): array
    {
        $photos = $shop->settings['category_photos'] ?? [];

        return array_filter(is_array($photos) ? $photos : [], fn (mixed $choice): bool => is_array($choice)
            && (is_int($choice['product'] ?? null) || is_string($choice['file'] ?? null)));
    }

    /**
     * Keeps an uploaded photo (the whole picture, upright and no wider than the website needs) and returns its id.
     *
     * @throws RuntimeException when the file is not a photo GD can read
     */
    public function store(int $shopId, string $bytes): string
    {
        $id = Str::uuid()->toString();
        $jpeg = $this->images->cut($bytes, ['x' => 0, 'y' => 0, 'width' => 1, 'height' => 1]);
        Storage::disk(config('filesystems.default'))->put(self::path($shopId, $id), $jpeg, ['visibility' => 'private']);

        return $id;
    }

    /**
     * Sets a category's photo (null: automatic again), removing an uploaded file nothing shows any more.
     *
     * @param  array{product: int}|array{file: string}|null  $choice
     */
    public function choose(Shop $shop, string $name, ?array $choice): void
    {
        $photos = $this->chosen($shop);
        $previous = $photos[$name] ?? null;

        if ($choice === null) {
            unset($photos[$name]);
        } else {
            $photos[$name] = $choice;
        }

        $this->save($shop, $photos);

        if (isset($previous['file']) && $previous['file'] !== ($choice['file'] ?? null)) {
            $this->forget($shop->id, $previous['file']);
        }
    }

    /**
     * A renamed category takes its photo along; merged into one that has its own, that one stays.
     */
    public function rename(Shop $shop, string $from, string $to): void
    {
        $photos = $this->chosen($shop);

        if (! isset($photos[$from])) {
            return;
        }

        if (isset($photos[$to])) {
            $this->choose($shop, $from, null);

            return;
        }

        $photos[$to] = $photos[$from];
        unset($photos[$from]);
        $this->save($shop, $photos);
    }

    /**
     * @param  array<string, array{product: int}|array{file: string}>  $photos
     */
    private function save(Shop $shop, array $photos): void
    {
        $shop->update(['settings' => [...($shop->settings ?? []), 'category_photos' => $photos]]);
    }

    private function forget(int $shopId, string $id): void
    {
        $path = self::path($shopId, $id);
        $this->sizes->forget($path);
        Storage::disk(config('filesystems.default'))->delete($path);
    }
}
