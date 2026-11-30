<?php

namespace App\Services\Website;

use App\Models\ShopWebsite;
use RuntimeException;

/**
 * The files of a shop's website for an outside host: the storefront app from the Vite build (same paths as here, under
 * /build/assets), one HTML page per product (so a link pasted into Instagram shows that product's name and photo),
 * and a rule sending every other address to the app.
 *
 * Each page carries the catalog as it was when published, so the site shows something even when this app cannot be
 * reached; it then loads the live catalog (prices, stock) from this app.
 */
class StorefrontBundle
{
    public const ENTRY = 'resources/js/storefront/main.tsx';

    public function __construct(private StorefrontCatalog $catalog) {}

    /**
     * @return array<string, string> path on the site => contents
     */
    public function files(ShopWebsite $website): array
    {
        [$scripts, $styles, $files] = $this->assets();
        $catalog = $this->catalog->build($website);
        $address = rtrim((string) $website->url, '/');

        $page = fn (array $meta): string => view('storefront', [
            'catalog' => $catalog,
            'config' => self::config($website, '/'),
            'meta' => $meta,
            'assets' => ['scripts' => $scripts, 'styles' => $styles],
        ])->render();

        $files['index.html'] = $page(self::shopMeta($catalog, $address));

        foreach ($catalog['products'] as $product) {
            $files['p/'.$product['slug'].'/index.html'] = $page([
                'title' => $product['name'].' · '.$catalog['shop']['name'],
                'description' => trim(number_format($product['price'] / 100, 2).' ₾ · '.($catalog['shop']['tagline'] ?? '')),
                'image' => $product['image'],
                'url' => $address.'/p/'.$product['slug'],
            ]);
        }

        // Any other address (filters, a product added after publishing) opens the app, which finds its way.
        $files['_redirects'] = "/*  /index.html  200\n";
        $files['robots.txt'] = "User-agent: *\nAllow: /\n";

        return $files;
    }

    /**
     * What the storefront app needs to know about where it runs.
     *
     * @return array{api: string, base: string, preview: bool, closed: bool}
     */
    public static function config(ShopWebsite $website, string $base, bool $preview = false, bool $closed = false): array
    {
        return [
            'api' => route('storefront.catalog', ['subdomain' => $website->subdomain]),
            'base' => $base,
            'preview' => $preview,
            'closed' => $closed,
        ];
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @return array{title: string, description: string|null, image: string|null, url: string|null}
     */
    public static function shopMeta(array $catalog, ?string $url): array
    {
        return [
            'title' => $catalog['shop']['name'],
            'description' => $catalog['shop']['tagline'] ?? $catalog['shop']['about'] ?? null,
            'image' => array_values(array_filter(array_column($catalog['products'], 'image')))[0] ?? null,
            'url' => $url,
        ];
    }

    /**
     * The storefront's scripts and styles from the production build, plus every file they load (chunks, fonts).
     *
     * @return array{0: list<string>, 1: list<string>, 2: array<string, string>}
     */
    private function assets(): array
    {
        $manifestPath = public_path('build/manifest.json');
        $manifest = is_file($manifestPath) ? json_decode((string) file_get_contents($manifestPath), true) : null;

        if (! is_array($manifest) || ! isset($manifest[self::ENTRY])) {
            throw new RuntimeException('The storefront is not built. Run "npm run build" first.');
        }

        $scripts = ['/build/'.$manifest[self::ENTRY]['file']];
        $styles = [];
        $paths = [];
        $queue = [self::ENTRY];
        $seen = [];

        while ($queue !== []) {
            $key = array_shift($queue);

            if (isset($seen[$key]) || ! isset($manifest[$key])) {
                continue;
            }

            $seen[$key] = true;
            $chunk = $manifest[$key];
            $paths[] = $chunk['file'];

            foreach ($chunk['css'] ?? [] as $css) {
                $paths[] = $css;
                $styles[] = '/build/'.$css;
            }

            foreach ([...($chunk['imports'] ?? []), ...($chunk['dynamicImports'] ?? [])] as $import) {
                $queue[] = $import;
            }
        }

        $files = [];

        foreach (array_unique($paths) as $path) {
            $files['build/'.$path] = (string) file_get_contents(public_path('build/'.$path));

            // Fonts and images the stylesheets point to.
            if (str_ends_with($path, '.css') && preg_match_all('#/build/(assets/[^)"\'?\#\s]+)#', $files['build/'.$path], $matches) > 0) {
                foreach (array_unique($matches[1]) as $asset) {
                    if (is_file(public_path('build/'.$asset))) {
                        $files['build/'.$asset] = (string) file_get_contents(public_path('build/'.$asset));
                    }
                }
            }
        }

        return [$scripts, array_values(array_unique($styles)), $files];
    }
}
