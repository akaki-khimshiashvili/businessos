<?php

namespace App\Services\Posts;

use App\Models\Post;
use App\Models\Product;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A post's photos, made ready for Instagram and Facebook: JPEG (the only kind Instagram takes), no wider than 1440 px,
 * and cropped from the middle into the shapes Instagram allows (from 4:5 portrait to 1.91:1 landscape).
 */
class PostPhotos
{
    private const MAX_WIDTH = 1440;

    /** Taller than 4:5 or wider than 1.91:1 is refused by Instagram. */
    private const MIN_RATIO = 0.8;

    private const MAX_RATIO = 1.91;

    /** How long Meta may take to download a photo from its link (scheduled posts get a fresh link when they go out). */
    private const LINK_HOURS = 6;

    /**
     * @return array{path: string, width: int, height: int}
     */
    public function fromUpload(UploadedFile $file, int $shopId): array
    {
        return $this->prepare((string) file_get_contents($file->getRealPath()), $shopId);
    }

    /**
     * The product's own photo, copied for the post (the product may change its photo later).
     *
     * @return array{path: string, width: int, height: int}|null
     */
    public function fromProduct(Product $product): ?array
    {
        if ($product->image_path === null) {
            return null;
        }

        $bytes = Storage::disk(config('filesystems.default'))->get($product->image_path);

        return $bytes !== null ? $this->prepare($bytes, $product->shop_id) : null;
    }

    /**
     * Public links Meta downloads the photos from, valid for a few hours.
     *
     * @return list<string>
     */
    public function publicUrls(Post $post): array
    {
        return array_map(fn (int $index): string => url(self::signedPath($post, $index, now()->addHours(self::LINK_HOURS))), array_keys($post->media));
    }

    /**
     * The photo's signed link without the host: the app's pages load it from whatever address they are opened on
     * (localhost or the public tunnel), and Meta gets it with the public host in front.
     */
    public static function signedPath(Post $post, int $index, \DateTimeInterface $expires): string
    {
        return URL::temporarySignedRoute('posts.media', $expires, ['post' => $post->id, 'index' => $index], absolute: false);
    }

    /**
     * @return array{path: string, width: int, height: int}
     */
    private function prepare(string $bytes, int $shopId): array
    {
        $source = @imagecreatefromstring($bytes);

        if ($source === false) {
            throw new RuntimeException('This file is not a photo that can be posted.');
        }

        [$width, $height] = [imagesx($source), imagesy($source)];
        [$cropX, $cropY, $cropWidth, $cropHeight] = $this->crop($width, $height);
        $scale = min(1, self::MAX_WIDTH / $cropWidth);
        $targetWidth = max(1, (int) round($cropWidth * $scale));
        $targetHeight = max(1, (int) round($cropHeight * $scale));

        $target = imagecreatetruecolor($targetWidth, $targetHeight);
        // Transparent PNGs get a white background instead of black.
        imagefill($target, 0, 0, (int) imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, $cropX, $cropY, $targetWidth, $targetHeight, $cropWidth, $cropHeight);

        ob_start();
        imagejpeg($target, null, 90);
        $jpeg = (string) ob_get_clean();

        $path = "posts/{$shopId}/".Str::uuid()->toString().'.jpg';
        Storage::disk(config('filesystems.default'))->put($path, $jpeg, ['visibility' => 'private']);

        return ['path' => $path, 'width' => $targetWidth, 'height' => $targetHeight];
    }

    /**
     * The middle part of the photo within Instagram's allowed shapes.
     *
     * @return array{int, int, int, int} x, y, width, height
     */
    private function crop(int $width, int $height): array
    {
        $ratio = $width / max(1, $height);

        if ($ratio < self::MIN_RATIO) {
            $newHeight = (int) floor($width / self::MIN_RATIO);

            return [0, intdiv($height - $newHeight, 2), $width, $newHeight];
        }

        if ($ratio > self::MAX_RATIO) {
            $newWidth = (int) floor($height * self::MAX_RATIO);

            return [intdiv($width - $newWidth, 2), 0, $newWidth, $height];
        }

        return [0, 0, $width, $height];
    }
}
