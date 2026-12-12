{{--
    A shop's website (resources/js/storefront). Drawn here for the preview and the /s/{name} pages, and rendered to
    static files for outside hosts (StorefrontBundle), where $assets lists the built files instead of @vite.
--}}
@php
    $locale = $catalog['locale'] ?? config('app.locale');
    $look = $catalog['look'] ?? [];
    $themeColors = \App\Services\Website\StorefrontBundle::themeColors($catalog['template'], $look);
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="color-scheme" content="light dark">
        <meta name="theme-color" content="{{ $themeColors['light'] }}" media="(prefers-color-scheme: light)">
        <meta name="theme-color" content="{{ $themeColors['dark'] }}" media="(prefers-color-scheme: dark)">
        <meta name="format-detection" content="telephone=no">
        <title>{{ $meta['title'] }}</title>
        @if ($meta['description'])
            <meta name="description" content="{{ $meta['description'] }}">
        @endif
        <meta property="og:type" content="website">
        <meta property="og:title" content="{{ $meta['title'] }}">
        @if ($meta['description'])
            <meta property="og:description" content="{{ $meta['description'] }}">
        @endif
        @if ($meta['image'])
            <meta property="og:image" content="{{ $meta['image'] }}">
        @endif
        @if ($meta['url'])
            <meta property="og:url" content="{{ $meta['url'] }}">
            <link rel="canonical" href="{{ $meta['url'] }}">
        @endif
        <link rel="icon" href="data:image/svg+xml,{{ rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><rect width="32" height="32" rx="9" fill="#1d1b19"/><text x="16" y="22" font-family="Georgia,serif" font-size="17" text-anchor="middle" fill="#fff">'.e(mb_substr($catalog['shop']['name'], 0, 1)).'</text></svg>') }}">

        {{-- The template's colors, and the fonts of the first screen, arrive with the page itself: nothing changes after it paints. --}}
        <style>{!! \App\Services\Website\StorefrontBundle::templateStyle($catalog['template'], $look) !!}</style>
        @foreach (\App\Services\Website\StorefrontBundle::fontPreloads($catalog['template'], isset($assets), $look) as $font)
            <link rel="preload" href="{{ $font }}" as="font" type="font/woff2" crossorigin>
        @endforeach
        @foreach (\App\Services\Website\StorefrontBundle::fontStylesheets($catalog['template'], $look, isset($assets)) as $sheet)
            <link rel="stylesheet" href="{{ $sheet }}">
        @endforeach
        <link rel="preconnect" href="{{ parse_url($config['api'], PHP_URL_SCHEME).'://'.parse_url($config['api'], PHP_URL_HOST) }}" crossorigin>

        {{-- Settles light or dark before the first paint, so the page never flashes the wrong one. --}}
        {{-- The buyer's own choice comes first, then the shop's setting, then the system. --}}
        <script @if (! isset($assets)) nonce="{{ Vite::cspNonce() }}" @endif>
            (function () {
                var chosen = null;
                try {
                    chosen = @json($config['preview']) ? null : localStorage.getItem('sf-theme:' + @json($config['base']));
                } catch (error) {}
                var shop = @json($look['theme'] ?? 'auto');
                document.documentElement.dataset.theme = chosen === 'light' || chosen === 'dark'
                    ? chosen
                    : shop === 'auto' ? (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light') : shop;
            })();
            document.documentElement.dataset.template = @json($catalog['template']);
        </script>
        <script id="store-data" type="application/json">{!! json_encode(['catalog' => $catalog, 'config' => $config], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>

        @isset($assets)
            @foreach ($assets['styles'] as $style)
                <link rel="stylesheet" href="{{ $style }}">
            @endforeach
            @foreach ($assets['scripts'] as $script)
                <script type="module" src="{{ $script }}"></script>
            @endforeach
        @else
            @viteReactRefresh
            {{-- While Vite runs, the script would add the stylesheet only after it loads: link it, so the page never draws unstyled. --}}
            @if (Vite::isRunningHot())
                <link rel="stylesheet" href="{{ Vite::asset('resources/css/storefront.css') }}">
            @endif
            @vite(['resources/js/storefront/main.tsx'])
        @endisset
    </head>
    <body>
        <div id="store"></div>
        <noscript>
            <h1>{{ $catalog['shop']['name'] }}</h1>
            <ul>
                @foreach ($catalog['products'] as $product)
                    <li>{{ $product['name'] }} · {{ number_format($product['price'] / 100, 2) }} ₾</li>
                @endforeach
            </ul>
        </noscript>
    </body>
</html>
