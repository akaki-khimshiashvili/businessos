<?php

namespace App\Http\Controllers;

use App\Models\Post;
use App\Models\Scopes\ShopScope;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A post's photo through a short-lived signed link, without signing in: Instagram and Facebook download the photos
 * from it when publishing. The app's own pages show thumbnails through the same kind of link.
 */
class PostMediaController extends Controller
{
    public function show(int $post, int $index): StreamedResponse
    {
        $found = Post::withoutGlobalScope(ShopScope::class)->find($post);
        $path = $found?->media[$index]['path'] ?? null;

        abort_if($path === null || ! Storage::disk(config('filesystems.default'))->exists($path), 404);

        return Storage::disk(config('filesystems.default'))->response($path, "post-{$post}-{$index}.jpg", [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
