<?php

namespace App\Services\Website;

use GdImage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Product photos for shop websites at the sizes a page draws them, as WebP. Owners upload phone photos of several
 * megabytes; a card on a phone needs a few dozen kilobytes. Each size is made once, on its first request, and kept.
 */
class ProductPhotos
{
    /** The widths a page may ask for (its srcset): phone cards, desktop cards, the product page and link previews. */
    public const WIDTHS = [400, 800, 1200];

    private const DIRECTORY = 'storefront-photos';

    private const QUALITY = 78;

    /**
     * The stored path of the photo at a width, made now if it is not there yet; null when the photo cannot be read.
     */
    public function resized(string $path, int $width): ?string
    {
        $disk = $this->disk();
        $target = self::target($path, $width);

        if ($disk->exists($target)) {
            return $target;
        }

        try {
            $bytes = $disk->get($path);
            $image = $bytes !== null ? @imagecreatefromstring($bytes) : false;

            if (! $image instanceof GdImage) {
                return null;
            }

            $image = $this->upright($image, $bytes);
            $resized = imagesx($image) > $width ? imagescale($image, $width, (int) round(imagesy($image) * $width / imagesx($image)), IMG_BICUBIC) : $image;

            if (! $resized instanceof GdImage) {
                return null;
            }

            imagepalettetotruecolor($resized);
            imagealphablending($resized, false);
            imagesavealpha($resized, true);

            ob_start();
            imagewebp($resized, null, self::QUALITY);
            $webp = (string) ob_get_clean();

            if ($webp === '') {
                return null;
            }

            $disk->put($target, $webp, ['visibility' => 'private']);

            return $target;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Makes every size of a photo ahead of time, so no buyer waits for one to be made.
     */
    public function prepare(string $path): void
    {
        foreach (self::WIDTHS as $width) {
            $this->resized($path, $width);
        }
    }

    /**
     * Removes the sizes made of a photo (it was replaced or its product deleted).
     */
    public function forget(string $path): void
    {
        $this->disk()->delete(array_map(fn (int $width): string => self::target($path, $width), self::WIDTHS));
    }

    private static function target(string $path, int $width): string
    {
        return self::DIRECTORY.'/'.md5($path).'-'.$width.'.webp';
    }

    /**
     * Phone photos are often stored sideways with a note saying which way is up; GD ignores the note, so turn them here.
     */
    private function upright(GdImage $image, string $bytes): GdImage
    {
        if (! function_exists('exif_read_data') || ! str_starts_with($bytes, "\xFF\xD8")) {
            return $image;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => 270,
            8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);

        return $rotated instanceof GdImage ? $rotated : $image;
    }

    private function disk(): Filesystem
    {
        return Storage::disk(config('filesystems.default'));
    }
}
