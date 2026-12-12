<?php

namespace App\Services\Website;

use App\Enums\Currency;
use App\Models\Product;
use App\Models\ProductPhoto;
use App\Models\Scopes\ShopScope;
use App\Models\ShopWebsite;
use App\Services\Catalog\CategoryPhotos;
use App\Support\Money;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Vite;
use RuntimeException;

/**
 * The files of a shop's website for an outside host: the storefront app from the Vite build (same paths as here, under
 * /build/assets), one HTML page per product (so a link pasted into Instagram shows that product's name and photo),
 * and a rule sending every other address to the app.
 *
 * Each page carries the catalog as it was when published, and the site carries its photos, so it looks complete even
 * when this app cannot be reached; it then loads the live catalog (prices, stock) from this app.
 */
class StorefrontBundle
{
    public const ENTRY = 'resources/js/storefront/main.tsx';

    /** The most the copied photos may weigh, so a very big shop's upload still goes through; the rest come from the app. */
    private const PHOTO_BUDGET = 60 * 1024 * 1024;

    /**
     * The fonts a website can use (resources/js/storefront/fonts.json, shared with the page's code).
     *
     * @return array<string, array{name: string, group: string, georgian: bool, stack: string, sample: string, stretch: string, css: string, builtin: bool}>
     */
    public static function fonts(): array
    {
        static $fonts = null;

        return $fonts ??= json_decode((string) file_get_contents(resource_path('js/storefront/fonts.json')), true);
    }

    /**
     * @return list<string>
     */
    public static function fontIds(): array
    {
        return array_keys(self::fonts());
    }

    /**
     * @return array{name: string, group: string, georgian: bool, stack: string, sample: string, stretch: string, css: string, builtin: bool}
     */
    private static function font(?string $id): array
    {
        return self::fonts()[$id ?? 'sans'] ?? self::fonts()['sans'];
    }

    /**
     * Where a font's stylesheet is: in the files uploaded to a host (always the production build), or here (the Vite
     * dev server while it runs, else the build).
     */
    private static function stylesheetUrl(string $css, bool $built): ?string
    {
        if (! $built) {
            return Vite::asset($css);
        }

        $manifest = self::manifest();

        return isset($manifest[$css]['file']) ? '/build/'.$manifest[$css]['file'] : null;
    }

    /**
     * The stylesheets of the fonts this look uses (built-in ones are part of the page's own stylesheet), for <head>.
     *
     * @param  array<string, string|int>  $look
     * @return list<string>
     */
    public static function fontStylesheets(string $template, array $look = [], bool $built = false): array
    {
        $resolved = self::resolve($template, $look);
        $urls = [];

        foreach (array_unique([$resolved['display'], $resolved['bodyFont']]) as $id) {
            $font = self::font($id);

            if (! $font['builtin'] && ($url = self::stylesheetUrl($font['css'], $built)) !== null) {
                $urls[] = $url;
            }
        }

        return $urls;
    }

    /**
     * Every font's stylesheet (font id => address), so the page can switch fonts without reloading.
     *
     * @param  bool  $forOwner  The owner's picker needs the built-in ones too (its samples)
     * @return array<string, string>
     */
    public static function fontUrls(bool $built = false, bool $forOwner = false): array
    {
        $urls = [];

        foreach (self::fonts() as $id => $font) {
            if (($forOwner || ! $font['builtin']) && ($url = self::stylesheetUrl($font['css'], $built)) !== null) {
                $urls[$id] = $url;
            }
        }

        return $urls;
    }

    /**
     * The fonts for the owner's picker, each with what it needs to draw its sample.
     *
     * @return list<array{id: string, name: string, group: string, georgian: bool, stack: string, stretch: string, url: string|null}>
     */
    public static function fontChoices(): array
    {
        $urls = self::fontUrls(forOwner: true);

        return array_map(fn (string $id, array $font): array => [
            'id' => $id,
            'name' => $font['name'],
            'group' => $font['group'],
            'georgian' => $font['georgian'],
            // Plain families (the website's stacks use its own variables, which the owner's app does not have).
            'stack' => $font['sample'],
            'stretch' => $font['stretch'],
            'url' => $urls[$id] ?? null,
        ], array_keys(self::fonts()), self::fonts());
    }

    /**
     * @return array<string, mixed>
     */
    private static function manifest(): array
    {
        $path = public_path('build/manifest.json');
        $manifest = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($manifest) ? $manifest : [];
    }

    public function __construct(private StorefrontCatalog $catalog, private ProductPhotos $photos) {}

    /**
     * @return array<string, string> path on the site => contents
     */
    public function files(ShopWebsite $website): array
    {
        [$scripts, $styles, $files] = $this->assets();
        $catalog = $this->catalog->build($website);
        $address = rtrim((string) $website->url, '/');
        $currency = Currency::tryFrom((string) ($catalog['shop']['currency'] ?? '')) ?? Currency::Gel;

        [$photoFiles, $photos] = $this->photos($website, $catalog);
        $files = [...$files, ...$photoFiles];
        // Link previews take the site's own copy too.
        $shared = function (?string $url) use ($photos, $address): ?string {
            $name = $url !== null ? ($photos[self::photoKey($url)] ?? null) : null;

            return $name !== null ? $address.'/photos/'.$name.'-1200.webp' : $url;
        };

        $page = fn (array $meta): string => view('storefront', [
            'catalog' => $catalog,
            'config' => [...self::config($website, '/', built: true), 'photos' => $photos],
            'meta' => [...$meta, 'image' => $shared($meta['image'])],
            'assets' => ['scripts' => $scripts, 'styles' => $styles],
        ])->render();

        $files['index.html'] = $page(self::shopMeta($catalog, $address));

        foreach ($catalog['products'] as $product) {
            $files['p/'.$product['slug'].'/index.html'] = $page([
                'title' => $product['name'].' · '.$catalog['shop']['name'],
                'description' => trim(Money::format((int) $product['price'], 'en', $currency).' · '.($catalog['shop']['tagline'] ?? ''), ' ·'),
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
     * Copies of the photos the site shows, at every width its pages ask for, and which address each one stands in for
     * (resources/js/storefront/photos.ts).
     *
     * @param  array<string, mixed>  $catalog
     * @return array{0: array<string, string>, 1: array<string, string>} files (path => contents), address => file name
     */
    private function photos(ShopWebsite $website, array $catalog): array
    {
        $products = collect($catalog['products']);
        // Main photos first: were the budget to run out, the extra ones are what is left to the app.
        $addresses = collect([$catalog['shop']['logo']['image'] ?? null])
            ->merge(collect($catalog['heroPhotos'])->pluck('image'))
            ->merge(collect($catalog['categories'])->pluck('image'))
            ->merge($products->pluck('image'))
            ->merge($products->flatMap(fn (array $product): array => collect($product['gallery'])->pluck('image')->all()))
            ->filter()->unique();

        $disk = Storage::disk(config('filesystems.default'));
        $files = [];
        $names = [];
        $weight = 0;

        foreach ($addresses as $address) {
            $key = self::photoKey($address);
            $path = isset($names[$key]) ? null : $this->photoPath($website, $key);

            if ($path === null) {
                continue;
            }

            $name = substr(md5($key), 0, 16);
            $sizes = [];

            foreach (ProductPhotos::WIDTHS as $width) {
                $resized = $this->photos->resized($path, $width);

                // A photo that cannot be read stays with the app, which sends it as uploaded.
                if ($resized === null) {
                    continue 2;
                }

                $sizes['photos/'.$name.'-'.$width.'.webp'] = (string) $disk->get($resized);
            }

            $weight += array_sum(array_map(strlen(...), $sizes));

            if ($weight > self::PHOTO_BUDGET) {
                break;
            }

            $files += $sizes;
            $names[$key] = $name;
        }

        return [$files, $names];
    }

    /**
     * A photo's address without the host and the width: the part that stays when the app moves to another address.
     */
    private static function photoKey(string $address): string
    {
        parse_str((string) parse_url($address, PHP_URL_QUERY), $query);

        return parse_url($address, PHP_URL_PATH).(is_string($query['v'] ?? null) ? '?v='.$query['v'] : '');
    }

    /**
     * The stored file behind one of this shop's photo addresses (routes/storefront.php).
     */
    private function photoPath(ShopWebsite $website, string $key): ?string
    {
        $path = (string) parse_url($key, PHP_URL_PATH);

        return match (true) {
            preg_match('#/images/(\d+)/photos/(\d+)$#', $path, $match) === 1 => ProductPhoto::withoutGlobalScope(ShopScope::class)->where('shop_id', $website->shop_id)->whereKey((int) $match[2])->value('path'),
            preg_match('#/images/(\d+)$#', $path, $match) === 1 => Product::withoutGlobalScope(ShopScope::class)->where('shop_id', $website->shop_id)->whereKey((int) $match[1])->value('image_path'),
            preg_match('#/logo/([0-9a-f-]{36})$#', $path, $match) === 1 => ShopLogo::path($website->shop_id, $match[1]),
            preg_match('#/hero/([0-9a-f-]{36})$#', $path, $match) === 1 => HeroPhotos::path($website->shop_id, $match[1]),
            preg_match('#/categories/([0-9a-f-]{36})$#', $path, $match) === 1 => CategoryPhotos::path($website->shop_id, $match[1]),
            default => null,
        };
    }

    /**
     * What the storefront app needs to know about where it runs.
     *
     * @param  bool  $built  For the files uploaded to a host (its fonts are among them)
     * @return array{api: string, base: string, preview: bool, closed: bool, fonts: array<string, string>}
     */
    public static function config(ShopWebsite $website, string $base, bool $preview = false, bool $closed = false, bool $built = false): array
    {
        return [
            'api' => route('storefront.catalog', ['subdomain' => $website->subdomain]),
            'base' => $base,
            'preview' => $preview,
            'closed' => $closed,
            'fonts' => self::fontUrls($built),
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
     * The template's colors and shapes as CSS variables, written into the page's <head> so the very first paint has them
     * (the light set, and the dark one for when the page settles on dark before painting). Mirrors themes.ts.
     *
     * @param  array<string, string|int>  $look  The owner's touches (ShopWebsite::look)
     */
    public static function templateStyle(string $template, array $look = []): string
    {
        $chosen = self::resolve($template, $look);
        $variables = fn (array $palette): string => implode(';', [
            '--bg:'.$palette['bg'],
            '--surface:'.$palette['surface'],
            '--ink:'.$palette['ink'],
            '--muted:'.$palette['muted'],
            '--line:'.$palette['line'],
            '--accent:'.$palette['accent'],
            '--accent-ink:'.$palette['accentInk'],
            '--tint:'.$palette['tint'],
            '--sale:'.$palette['sale'],
            '--radius:'.$chosen['radius'],
            '--button-radius:'.$chosen['buttonRadius'],
            '--ratio:'.$chosen['ratio'],
            '--display-weight:'.$chosen['displayWeight'],
            '--display-font:'.self::font($chosen['display'])['stack'],
            '--display-stretch:'.self::font($chosen['display'])['stretch'],
            '--display-transform:'.(($chosen['displayCase'] ?? 'normal') === 'upper' ? 'uppercase' : 'none'),
            '--display-tracking:'.['tight' => '-0.035em', 'normal' => '-0.02em', 'wide' => '0.04em'][$chosen['displayTracking'] ?? 'normal'],
            '--body-font:'.self::font($chosen['bodyFont'] ?? 'sans')['stack'],
            '--text-scale:'.['small' => '0.9375', 'normal' => '1', 'large' => '1.0625'][$chosen['textSize'] ?? 'normal'],
        ]);

        // Only our own values go in, but nothing may close the tag early.
        return str_replace('<', '', ':root{'.$variables($chosen['light']).';color-scheme:light}:root[data-theme=dark]{'.$variables($chosen['dark']).';color-scheme:dark}');
    }

    /**
     * The template's background color for the browser bar (light / dark).
     *
     * @param  array<string, string|int>  $look
     * @return array{light: string, dark: string}
     */
    public static function themeColors(string $template, array $look = []): array
    {
        $chosen = self::resolve($template, $look);

        return ['light' => $chosen['light']['bg'], 'dark' => $chosen['dark']['bg']];
    }

    /**
     * The font files the first screen needs (Georgian and Latin, in the template's title face), so the browser fetches
     * them with the page instead of after the stylesheet: text appears in its own face without jumping.
     *
     * @param  bool  $built  For the files uploaded to a host, which always carry the production build
     * @param  array<string, string|int>  $look
     * @return list<string>
     */
    public static function fontPreloads(string $template, bool $built = false, array $look = []): array
    {
        $manifestPath = public_path('build/manifest.json');

        // While the Vite dev server runs, pages here load its files instead (the bundle for a host always uses built ones).
        if ((! $built && is_file(public_path('hot'))) || ! is_file($manifestPath)) {
            return [];
        }

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $resolved = self::resolve($template, $look);
        $faces = [$resolved['display'], $resolved['bodyFont']];
        // Georgian text always needs a Noto face; Inter only when it is in use.
        $wanted = ['noto-sans-georgian/files/noto-sans-georgian-georgian-wdth-normal'];

        if (in_array('sans', $faces, true)) {
            $wanted[] = 'inter/files/inter-latin-wght-normal';
        }

        if (in_array('serif', $faces, true)) {
            $wanted[] = 'noto-serif-georgian/files/noto-serif-georgian-georgian-wght-normal';
        }

        if (in_array('condensed', $faces, true)) {
            $wanted[] = 'noto-sans-georgian/files/noto-sans-georgian-latin-wdth-normal';
        }

        if (in_array('geometric', $faces, true)) {
            $wanted[] = 'resources/fonts/sora-latin-wght';
        }

        $files = [];

        foreach (is_array($manifest) ? $manifest : [] as $key => $chunk) {
            foreach ($wanted as $name) {
                if (str_ends_with((string) $key, $name.'.woff2') && isset($chunk['file'])) {
                    $files[] = '/build/'.$chunk['file'];
                }
            }
        }

        return $files;
    }

    /**
     * The template with the owner's touches applied. Mirrors resolveTemplate in themes.ts.
     *
     * @param  array<string, string|int>  $look
     * @return array<string, mixed>
     */
    public static function resolve(string $template, array $look = []): array
    {
        $templates = self::templates();
        $chosen = $templates[$template] ?? $templates['market'];
        $corners = ['sharp' => ['0px', '0px'], 'soft' => ['12px', '12px'], 'round' => ['22px', '999px']][$look['corners'] ?? ''] ?? null;

        $chosen['display'] = $look['titleFont'] ?? $chosen['display'];
        $chosen['displayWeight'] = $look['titleWeight'] ?? $chosen['displayWeight'];
        $chosen['displayCase'] = $look['titleCase'] ?? 'normal';
        $chosen['displayTracking'] = $look['titleSpacing'] ?? 'normal';
        $chosen['bodyFont'] = $look['bodyFont'] ?? 'sans';
        $chosen['textSize'] = $look['textSize'] ?? 'normal';
        $chosen['ratio'] = $look['photo'] ?? $chosen['ratio'];
        $chosen['radius'] = $corners[0] ?? $chosen['radius'];
        $chosen['buttonRadius'] = $corners[1] ?? $chosen['buttonRadius'];
        $chosen['card'] = $look['cards'] ?? $chosen['card'];
        $chosen['hero'] = $look['hero'] ?? $chosen['hero'];
        $chosen['columns'] = $look['columns'] ?? $chosen['columns'];

        if (isset($look['accent'])) {
            $chosen['light'] = [...$chosen['light'], ...self::accentColors((string) $look['accent'], false)];
            $chosen['dark'] = [...$chosen['dark'], ...self::accentColors((string) $look['accent'], true)];
        }

        return $chosen;
    }

    /**
     * An accent the owner picked, made to work on both backgrounds: on dark pages a deep color is lifted toward white,
     * and the text on it is dark or light, whichever reads better. Mirrors accentColors in themes.ts.
     *
     * @return array{accent: string, accentInk: string}
     */
    public static function accentColors(string $hex, bool $dark): array
    {
        if (preg_match('/^#?([0-9a-f]{6})$/i', trim($hex), $match) !== 1) {
            return ['accent' => $hex, 'accentInk' => '#ffffff'];
        }

        $rgb = array_map(hexdec(...), str_split($match[1], 2));
        $luminance = function (array $color): float {
            $linear = array_map(function (float|int $channel): float {
                $value = $channel / 255;

                return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
            }, $color);

            return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
        };

        $shown = $dark && $luminance($rgb) < 0.3 ? array_map(fn (float|int $channel): float => $channel + (255 - $channel) * 0.38, $rgb) : $rgb;

        return [
            'accent' => '#'.implode('', array_map(fn (float|int $channel): string => str_pad(dechex((int) round($channel)), 2, '0', STR_PAD_LEFT), $shown)),
            'accentInk' => $luminance($shown) > 0.45 ? '#141414' : '#ffffff',
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function templates(): array
    {
        static $templates = null;

        return $templates ??= json_decode((string) file_get_contents(resource_path('js/storefront/templates.json')), true);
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
        $fontSheets = array_values(array_filter(array_map(fn (array $font): ?string => $font['builtin'] ? null : $font['css'], self::fonts())));
        $queue = [self::ENTRY, ...$fontSheets];
        $fontFiles = array_map(fn (string $css): ?string => $manifest[$css]['file'] ?? null, $fontSheets);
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

            // A font sheet is an entry of its own: it is not one of the page's styles (the page links the ones it uses).
            if (in_array($chunk['file'], $fontFiles, true)) {
                $styles = array_values(array_diff($styles, ['/build/'.$chunk['file']]));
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
                    // Font sheets: their Latin and Georgian files only (the alphabets a Georgian shop's pages use).
                    if (in_array($path, $fontFiles, true) && preg_match('/(latin|georgian)/', $asset) !== 1) {
                        continue;
                    }

                    if (is_file(public_path('build/'.$asset))) {
                        $files['build/'.$asset] = (string) file_get_contents(public_path('build/'.$asset));
                    }
                }
            }
        }

        return [$scripts, array_values(array_unique($styles)), $files];
    }
}
