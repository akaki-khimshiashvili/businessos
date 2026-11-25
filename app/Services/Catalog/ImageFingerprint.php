<?php

namespace App\Services\Catalog;

use GdImage;

/**
 * A 64-bit "difference hash" of a picture: shrunk to 9×8 greyscale, each bit says whether a pixel is brighter than the
 * one to its right. It survives resizing, recompression and small edits, so a buyer forwarding (or saving and re-sending)
 * a product photo gives a nearly identical fingerprint. Photos taken of the real item will usually not match: that is fine,
 * the assistant then asks which item it is. Screenshots of a post are searched for the photo inside them.
 */
class ImageFingerprint
{
    /** Bits (of 64) that may differ for two pictures to count as the same photo. */
    public const MAX_DISTANCE = 10;

    /** How far (as a share of the width) each window moves down a screenshot. */
    private const SCREENSHOT_STEP = 0.04;

    /** A fingerprint with fewer bits set than this is a flat area, not a picture. */
    private const MIN_DETAIL_BITS = 6;

    /**
     * The fingerprint of a picture, as 16 hex characters; null when it is not a readable image.
     */
    public function of(string $bytes): ?string
    {
        $image = $this->load($bytes);

        return $image === null ? null : $this->hash($image, 0, 0, imagesx($image), imagesy($image));
    }

    /**
     * Fingerprints of a buyer's picture: the whole of it, its middle, and — for a tall phone screenshot — every full-width
     * square and 4:5 window down the screen, since the post's photo sits somewhere between the app's header and buttons.
     *
     * @return list<string>
     */
    public function variants(string $bytes): array
    {
        $image = $this->load($bytes);

        if ($image === null) {
            return [];
        }

        [$width, $height] = [imagesx($image), imagesy($image)];
        $hashes = [$this->hash($image, 0, 0, $width, $height)];

        foreach ([0.8, 0.6] as $share) {
            // A centred square: posts are mostly square photos in the middle of the screen.
            $side = (int) round(min($width, $height) * $share);
            $hashes[] = $this->hash($image, intdiv($width - $side, 2), intdiv($height - $side, 2), $side, $side);
        }

        if ($height > $width * 1.3) {
            $step = max(1, (int) round($width * self::SCREENSHOT_STEP));

            foreach ([1.0, 1.25] as $aspect) {
                $windowHeight = (int) round($width * $aspect);

                for ($top = 0; $top + $windowHeight <= $height; $top += $step) {
                    $hashes[] = $this->hash($image, 0, $top, $width, $windowHeight);
                }
            }
        }

        // A window over plain background (white or dark app chrome) says nothing about a product.
        $hashes = array_filter($hashes, fn (string $hash): bool => $this->setBits($hash) >= self::MIN_DETAIL_BITS);

        return array_values(array_unique($hashes));
    }

    /**
     * How many of the 64 bits differ.
     */
    public function distance(string $a, string $b): int
    {
        $bits = 0;

        foreach (str_split($a) as $index => $nibble) {
            $bits += substr_count(decbin(hexdec($nibble) ^ hexdec($b[$index] ?? '0')), '1');
        }

        return $bits;
    }

    private function setBits(string $hash): int
    {
        return $this->distance($hash, str_repeat('0', strlen($hash)));
    }

    private function load(string $bytes): ?GdImage
    {
        if ($bytes === '' || ! function_exists('imagecreatefromstring')) {
            return null;
        }

        $image = @imagecreatefromstring($bytes);

        return $image instanceof GdImage ? $image : null;
    }

    private function hash(GdImage $image, int $x, int $y, int $width, int $height): string
    {
        $small = imagecreatetruecolor(9, 8);
        imagecopyresampled($small, $image, 0, 0, $x, $y, 9, 8, max(1, $width), max(1, $height));

        $bits = '';

        for ($row = 0; $row < 8; $row++) {
            $previous = $this->brightness($small, 0, $row);

            for ($column = 1; $column < 9; $column++) {
                $current = $this->brightness($small, $column, $row);
                $bits .= $previous > $current ? '1' : '0';
                $previous = $current;
            }
        }

        // 64 bits as 16 hex characters, four bits at a time (no integer overflow).
        return implode('', array_map(fn (string $nibble): string => dechex((int) bindec($nibble)), str_split($bits, 4)));
    }

    private function brightness(GdImage $image, int $x, int $y): float
    {
        $rgb = imagecolorat($image, $x, $y);

        return 0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF);
    }
}
