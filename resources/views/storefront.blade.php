{{--
    A shop's website (resources/js/storefront). Drawn here for the preview and the /s/{name} pages, and rendered to
    static files for outside hosts (StorefrontBundle), where $assets lists the built files instead of @vite.
--}}
@php
    $locale = $catalog['locale'] ?? config('app.locale');
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="color-scheme" content="light dark">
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

        {{-- Settles light or dark before the first paint, so the page never flashes the wrong one. --}}
        <script @if (! isset($assets)) nonce="{{ Vite::cspNonce() }}" @endif>
            document.documentElement.dataset.theme = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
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
            @vite(['resources/js/storefront/main.tsx'])
        @endisset
    </head>
    <body>
        <div id="store"></div>
        <noscript>{{ $catalog['shop']['name'] }}</noscript>
    </body>
</html>
