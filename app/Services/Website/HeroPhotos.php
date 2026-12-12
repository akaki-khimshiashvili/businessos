<?php

namespace App\Services\Website;

use App\Models\Product;
use GdImage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The photos at the top of the home page that the owner chose: one they uploaded or a product's photo, cut to the
 * part they framed (the shape of its place in the hero). Kept as files of their own, so a product photo changing
 * later never moves the hero.
 */
class HeroPhotos
{
    /** How many the hero shows at most. */
    public const MAX = 4;

    /** The widest a hero photo is kept; the page asks for smaller ones (ProductPhotos::WIDTHS). */
    private const MAX_WIDTH = 2000;

    private const QUALITY = 88;

    public function __construct(private ProductPhotos $photos) {}

    /**
     * Cuts the framed part out of a photo and keeps it.
     *
     * @param  array{x: float, y: float, width: float, height: float}  $crop  the framed part, as fractions of the upright photo
     * @return string the new photo's id
     *
     * @throws RuntimeException when the file is not a photo GD can read
     */
    public function store(int $shopId, string $bytes, array $crop): string
    {
        $jpeg = $this->cut($bytes, $crop);
        $id = Str::uuid()->toString();
        $this->disk()->put(self::path($shopId, $id), $jpeg, ['visibility' => 'private']);

        return $id;
    }

    /**
     * The framed part of a photo as an upright JPEG, no wider than pages need.
     *
     * @param  array{x: float, y: float, width: float, height: float}  $crop
     *
     * @throws RuntimeException when the file is not a photo GD can read
     */
    public function cut(string $bytes, array $crop): string
    {
        $source = @imagecreatefromstring($bytes);

        if (! $source instanceof GdImage) {
            throw new RuntimeException('This file is not a photo.');
        }

        $source = $this->photos->upright($source, $bytes);
        [$width, $height] = [imagesx($source), imagesy($source)];

        $x = (int) round(max(0, min(1, $crop['x'])) * $width);
        $y = (int) round(max(0, min(1, $crop['y'])) * $height);
        $cropWidth = max(1, min($width - $x, (int) round(max(0, min(1, $crop['width'])) * $width)));
        $cropHeight = max(1, min($height - $y, (int) round(max(0, min(1, $crop['height'])) * $height)));

        $scale = min(1, self::MAX_WIDTH / $cropWidth);
        $targetWidth = max(1, (int) round($cropWidth * $scale));
        $targetHeight = max(1, (int) round($cropHeight * $scale));

        $target = imagecreatetruecolor($targetWidth, $targetHeight);
        // Transparent PNGs get a white background instead of black.
        imagefill($target, 0, 0, (int) imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, $x, $y, $targetWidth, $targetHeight, $cropWidth, $cropHeight);

        ob_start();
        imagejpeg($target, null, self::QUALITY);

        return (string) ob_get_clean();
    }

    /**
     * The stored file of a hero photo.
     */
    public static function path(int $shopId, string $id): string
    {
        return "website-hero/{$shopId}/{$id}.jpg";
    }

    public function exists(int $shopId, string $id): bool
    {
        return Str::isUuid($id) && $this->disk()->exists(self::path($shopId, $id));
    }

    /**
     * Only the photos that were really made for this shop, each linked to one of its products or to none.
     *
     * @return list<array{id: string, product: int|null}>
     */
    public function clean(int $shopId, mixed $photos): array
    {
        $photos = collect(is_array($photos) ? $photos : [])
            ->filter(fn (mixed $photo): bool => is_array($photo) && is_string($photo['id'] ?? null) && $this->exists($shopId, $photo['id']))
            ->unique('id')
            ->take(self::MAX)
            ->values();
        $products = Product::query()->whereIn('id', $photos->pluck('product')->filter(fn (mixed $id): bool => is_numeric($id))->map(fn (mixed $id): int => (int) $id)->all())->pluck('id')->all();

        return $photos->map(fn (array $photo): array => [
            'id' => $photo['id'],
            'product' => is_numeric($photo['product'] ?? null) && in_array((int) $photo['product'], $products, true) ? (int) $photo['product'] : null,
        ])->all();
    }

    /**
     * Removes the photos no longer used (replaced, or the owner took them out).
     *
     * @param  list<string>  $ids
     */
    public function forget(int $shopId, array $ids): void
    {
        foreach ($ids as $id) {
            if (Str::isUuid($id)) {
                $path = self::path($shopId, $id);
                $this->photos->forget($path);
                $this->disk()->delete($path);
            }
        }
    }

    private function disk(): Filesystem
    {
        return Storage::disk(config('filesystems.default'));
    }
}
