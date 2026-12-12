<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * Gzips pages and data for browsers that accept it: a first page load carries the whole dictionary and shrinks about
 * six times. Downloads and streamed files are left alone, as are responses a web server or proxy already encoded.
 */
class CompressResponse
{
    /** Below this many bytes the saving is not worth the work. */
    private const MIN_BYTES = 1024;

    /**
     * @param  Closure(Request): (BaseResponse)  $next
     */
    public function handle(Request $request, Closure $next): BaseResponse
    {
        $response = $next($request);

        if ((! $response instanceof Response && ! $response instanceof JsonResponse)
            || ! in_array('gzip', $request->getEncodings(), true)
            || $response->headers->has('Content-Encoding')
            || preg_match('#^(text/|application/(json|manifest\+json)\b)#', (string) $response->headers->get('Content-Type')) !== 1) {
            return $response;
        }

        $content = (string) $response->getContent();

        if (strlen($content) < self::MIN_BYTES) {
            return $response;
        }

        $compressed = gzencode($content, 5);

        if ($compressed === false) {
            return $response;
        }

        // setContent() would forget the view or the data behind the response, which error pages and tests still read.
        $original = $response->original ?? null;
        $response instanceof JsonResponse ? $response->setJson($compressed) : $response->setContent($compressed);
        $response->original = $original;

        $response->headers->set('Content-Encoding', 'gzip');
        $response->headers->set('Content-Length', (string) strlen($compressed));
        $response->setVary('Accept-Encoding', false);

        return $response;
    }
}
