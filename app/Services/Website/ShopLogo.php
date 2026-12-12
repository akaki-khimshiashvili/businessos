<?php

namespace App\Services\Website;

use GdImage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The shop's logo on its website. The upload is made to behave: its empty margins are cut off (so it lines up with
 * the edge of the page), it is made small enough for the bar, and its transparency is kept. The page draws it at a
 * fixed height, so no shape of logo can make the bar taller.
 */
class ShopLogo
{
    public const FOLDER = 'website-logo';

    /** The most it is kept at: four times the height the bar draws it at, for sharp screens. */
    private const MAX_WIDTH = 640;

    private const MAX_HEIGHT = 160;

    /** Larger than this each way is refused before it is opened (it would take too much memory). */
    private const MAX_SOURCE = 8000;

    public function __construct(private ProductPhotos $photos) {}

    public static function path(int $shopId, string $id): string
    {
        return self::FOLDER."/{$shopId}/{$id}.webp";
    }

    /**
     * @return string the new logo's id
     *
     * @throws RuntimeException when the file is not a picture GD can read
     */
    public function store(int $shopId, string $bytes): string
    {
        $size = @getimagesizefromstring($bytes);
        $source = $size !== false && max($size[0], $size[1]) <= self::MAX_SOURCE ? @imagecreatefromstring($bytes) : false;

        if (! $source instanceof GdImage) {
            throw new RuntimeException('This file is not a picture that can be a logo.');
        }

        imagepalettetotruecolor($source);
        $source = $this->photos->upright($source, $bytes);

        // Made smaller first, so looking for the margins stays quick.
        $image = $this->fit($source, self::MAX_WIDTH * 2, self::MAX_HEIGHT * 4);
        $image = $this->fit($this->trim($image), self::MAX_WIDTH, self::MAX_HEIGHT);

        ob_start();
        imagewebp($image, null, 92);
        $webp = (string) ob_get_clean();

        $id = Str::uuid()->toString();
        $this->disk()->put(self::path($shopId, $id), $webp, ['visibility' => 'private']);

        return $id;
    }

    /**
     * A logo as the website keeps it, only if it was really made for this shop.
     *
     * @return array{id: string, tone: string|null}|null
     */
    public function clean(int $shopId, mixed $logo): ?array
    {
        $id = is_array($logo) ? ($logo['id'] ?? null) : null;

        if (! is_string($id) || ! Str::isUuid($id) || ! $this->disk()->exists(self::path($shopId, $id))) {
            return null;
        }

        return ['id' => $id, 'tone' => $this->tone((string) $this->disk()->get(self::path($shopId, $id)))];
    }

    /**
     * "dark" or "light" for a logo on a clear background that would vanish on a page of its own tone (the page then
     * puts a backing under it there); null when it reads on both.
     */
    public function tone(string $bytes): ?string
    {
        $image = @imagecreatefromstring($bytes);

        if (! $image instanceof GdImage) {
            return null;
        }

        [$clear, $seen, $light] = [0, 0, 0.0];

        for ($y = 0; $y < imagesy($image); $y += 2) {
            for ($x = 0; $x < imagesx($image); $x += 2) {
                $color = imagecolorat($image, $x, $y);

                if ((($color >> 24) & 0x7F) > 64) {
                    $clear++;

                    continue;
                }

                $seen++;
                $light += (0.2126 * (($color >> 16) & 0xFF) + 0.7152 * (($color >> 8) & 0xFF) + 0.0722 * ($color & 0xFF)) / 255;
            }
        }

        // A picture with its own background carries it onto any page.
        if ($seen === 0 || $clear < ($clear + $seen) * 0.05) {
            return null;
        }

        return match (true) {
            $light / $seen < 0.35 => 'dark',
            $light / $seen > 0.8 => 'light',
            default => null,
        };
    }

    /**
     * @param  list<string>  $ids
     */
    public function forget(int $shopId, array $ids): void
    {
        foreach ($ids as $id) {
            if (Str::isUuid($id)) {
                $this->photos->forget(self::path($shopId, $id));
                $this->disk()->delete(self::path($shopId, $id));
            }
        }
    }

    /**
     * Cuts off the margins that hold nothing: clear ones, or ones all in the color of the corner.
     */
    private function trim(GdImage $image): GdImage
    {
        $corner = imagecolorat($image, 0, 0);
        $clearCorner = (($corner >> 24) & 0x7F) > 100;
        [$left, $top, $right, $bottom] = [imagesx($image), imagesy($image), -1, -1];

        for ($y = 0; $y < imagesy($image); $y++) {
            for ($x = 0; $x < imagesx($image); $x++) {
                $color = imagecolorat($image, $x, $y);
                $blank = (($color >> 24) & 0x7F) > 115 || (! $clearCorner
                    && abs((($color >> 16) & 0xFF) - (($corner >> 16) & 0xFF)) < 12
                    && abs((($color >> 8) & 0xFF) - (($corner >> 8) & 0xFF)) < 12
                    && abs(($color & 0xFF) - ($corner & 0xFF)) < 12);

                if (! $blank) {
                    [$left, $top, $right, $bottom] = [min($left, $x), min($top, $y), max($right, $x), max($bottom, $y)];
                }
            }
        }

        // One flat color all over: nothing to cut.
        if ($right < 0) {
            return $image;
        }

        return $this->copy($image, $left, $top, $right - $left + 1, $bottom - $top + 1, $right - $left + 1, $bottom - $top + 1);
    }

    private function fit(GdImage $image, int $width, int $height): GdImage
    {
        $scale = min(1, $width / imagesx($image), $height / imagesy($image));

        return $this->copy($image, 0, 0, imagesx($image), imagesy($image), max(1, (int) round(imagesx($image) * $scale)), max(1, (int) round(imagesy($image) * $scale)));
    }

    /**
     * A part of a picture at a size, with its transparency.
     */
    private function copy(GdImage $image, int $x, int $y, int $width, int $height, int $toWidth, int $toHeight): GdImage
    {
        $target = imagecreatetruecolor($toWidth, $toHeight);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagecopyresampled($target, $image, 0, 0, $x, $y, $toWidth, $toHeight, $width, $height);

        return $target;
    }

    private function disk(): Filesystem
    {
        return Storage::disk(config('filesystems.default'));
    }
}
