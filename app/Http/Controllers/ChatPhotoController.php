<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductPhoto;
use App\Models\Scopes\ShopScope;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * A product's photo (the main one, or ?photo= one of the others) through a short-lived signed link, without signing in: Instagram, Facebook and WhatsApp download
 * the photo from it when the assistant sends it to a buyer. Photos that are not JPEG or PNG (webp…) are converted, since
 * Instagram refuses them.
 */
class ChatPhotoController extends Controller
{
    /** How long Meta may use the link, in minutes. */
    private const LINK_MINUTES = 60;

    /**
     * The link Meta downloads the photo from: signed, with the public host in front (like the photos of posts).
     */
    public static function url(Product $product, ?ProductPhoto $photo = null): string
    {
        return url(URL::temporarySignedRoute('chat.photo', now()->addMinutes(self::LINK_MINUTES), array_filter(['product' => $product->id, 'photo' => $photo?->id]), absolute: false));
    }

    public function show(Request $request, int $product): Response
    {
        $found = Product::withoutGlobalScope(ShopScope::class)->find($product);

        abort_if($found === null || $found->image_path === null, 404);

        $path = $request->has('photo')
            ? ProductPhoto::withoutGlobalScope(ShopScope::class)->where('shop_id', $found->shop_id)->where('product_id', $found->id)->find($request->integer('photo'))?->path
            : $found->image_path;

        abort_if($path === null, 404);

        $bytes = Storage::disk(config('filesystems.default'))->get($path);

        abort_if($bytes === null, 404);

        $type = @getimagesizefromstring($bytes)[2] ?? null;
        $mime = $type === IMAGETYPE_PNG ? 'image/png' : 'image/jpeg';

        if ($type !== IMAGETYPE_JPEG && $type !== IMAGETYPE_PNG) {
            $source = @imagecreatefromstring($bytes);

            abort_if($source === false, 404);

            // Transparent areas get a white background instead of black.
            $target = imagecreatetruecolor(imagesx($source), imagesy($source));
            imagefill($target, 0, 0, (int) imagecolorallocate($target, 255, 255, 255));
            imagecopy($target, $source, 0, 0, 0, 0, imagesx($source), imagesy($source));

            ob_start();
            imagejpeg($target, null, 90);
            $bytes = (string) ob_get_clean();
        }

        return response($bytes, 200, ['Content-Type' => $mime, 'Cache-Control' => 'public, max-age=3600']);
    }
}
