<?php

namespace App\Services\Catalog;

use App\Models\Product;
use Illuminate\Support\Facades\Storage;

/**
 * Finds the product in a buyer's photo by comparing fingerprints with the shop's product photos (see ImageFingerprint).
 * Runs in the current shop. Only a clear match counts: close enough, and clearly closer than the next best product.
 */
class ProductPhotoMatcher
{
    /** The best match must beat the runner-up by at least this many bits, or it is a guess. */
    private const MARGIN = 4;

    public function __construct(private ImageFingerprint $fingerprint) {}

    public function match(string $bytes): ?Product
    {
        $variants = $this->fingerprint->variants($bytes);

        if ($variants === []) {
            return null;
        }

        $scores = Product::query()
            ->whereNotNull('image_hash')
            ->get(['id', 'name', 'image_hash', 'sell_price'])
            ->map(fn (Product $product): array => [
                'product' => $product,
                'distance' => min(array_map(fn (string $hash): int => $this->fingerprint->distance($hash, (string) $product->image_hash), $variants)),
            ])
            ->sortBy('distance')
            ->values();

        $best = $scores->first();
        $runnerUp = $scores->get(1);

        if ($best === null || $best['distance'] > ImageFingerprint::MAX_DISTANCE) {
            return null;
        }

        if ($runnerUp !== null && $runnerUp['distance'] - $best['distance'] < self::MARGIN) {
            return null;
        }

        return $best['product'];
    }

    /**
     * Stores the fingerprint of a product's current photo (or clears it when the photo was removed).
     */
    public function remember(Product $product): void
    {
        $hash = null;

        if ($product->image_path !== null) {
            $disk = Storage::disk(config('filesystems.default'));
            $hash = $disk->exists($product->image_path) ? $this->fingerprint->of((string) $disk->get($product->image_path)) : null;
        }

        if ($product->image_hash !== $hash) {
            $product->forceFill(['image_hash' => $hash])->saveQuietly();
        }
    }
}
