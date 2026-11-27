@php
    $themePreference = auth()->user()?->theme?->value ?? request()->cookie('theme') ?? 'system';
    $themePreference = in_array($themePreference, ['system', 'light', 'dark'], true) ? $themePreference : 'system';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme-preference="{{ $themePreference }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="color-scheme" content="light dark">
        <meta name="theme-color" content="#eceef1" media="(prefers-color-scheme: light)">
        <meta name="theme-color" content="#0f1114" media="(prefers-color-scheme: dark)">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="default">
        <meta name="apple-mobile-web-app-title" content="BusinessOS">

        <link rel="manifest" href="/manifest.webmanifest">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">

        {{-- Resolve the theme before first paint so dark mode never flashes white. --}}
        <script nonce="{{ Vite::cspNonce() }}">
            (function () {
                var root = document.documentElement;
                var pref = root.dataset.themePreference;
                try { pref = localStorage.getItem('bos-theme') || pref; } catch (e) {}
                var dark = pref === 'dark' || (pref !== 'light' && window.matchMedia('(prefers-color-scheme: dark)').matches);
                root.dataset.theme = dark ? 'dark' : 'light';
            })();
        </script>

        {{-- The wordmark font, known before any script runs so the splash never flashes another font first. --}}
        <link rel="preload" href="/fonts/sora-latin-wght.woff2" as="font" type="font/woff2" crossorigin>
        <style>
            @font-face {
                font-family: 'Sora Wordmark';
                src: url('/fonts/sora-latin-wght.woff2') format('woff2');
                font-weight: 100 800;
                font-style: normal;
                /* Wait for it (it is preloaded and tiny) instead of drawing a fallback and swapping. */
                font-display: block;
            }
        </style>

        @routes(nonce: Vite::cspNonce())
        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx'])
        <x-inertia::head>
            <title>{{ config('app.name') }}</title>
        </x-inertia::head>
    </head>
    <body>
        {{-- First open: the logo while the app loads. Hidden by CSS as soon as the app has drawn the page. --}}
        <div class="boot-splash" role="status" aria-live="polite">
            <svg viewBox="0 0 32 32" width="56" height="56" class="loader-mark" aria-hidden="true">
                <rect width="32" height="32" rx="9" fill="var(--accent)" />
                <rect class="loader-tile" style="--delay: 0ms" x="7" y="7" width="10" height="10" rx="3" fill="var(--accent-fg)" />
                <rect class="loader-tile" style="--delay: 150ms" x="19" y="7" width="6" height="10" rx="2.5" fill="var(--accent-fg)" />
                <rect class="loader-tile" style="--delay: 300ms" x="15" y="19" width="10" height="6" rx="2.5" fill="var(--accent-fg)" />
                <rect class="loader-tile" style="--delay: 450ms" x="7" y="19" width="6" height="6" rx="2.5" fill="var(--accent-fg)" />
            </svg>
            <span class="boot-splash__name">BusinessOS</span>
            <span class="sr-only">{{ __('Loading…') }}</span>
        </div>
        <x-inertia::app />
    </body>
</html>
