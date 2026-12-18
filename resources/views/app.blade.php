@php
    $themePreference = auth()->user()?->theme?->value ?? request()->cookie('theme') ?? 'system';
    $themePreference = in_array($themePreference, ['system', 'light', 'dark'], true) ? $themePreference : 'system';
    // Clinic accounts (and signing one up) have their own colours: marked before first paint, so nothing flashes.
    $isClinic = app(\App\Support\Tenancy\CurrentShop::class)->get()?->isClinic() === true
        || request()->routeIs('book.*')
        || (request()->routeIs('register') && request()->query('type') === 'clinic');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme-preference="{{ $themePreference }}" @if ($isClinic) data-business="clinic" @endif>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="color-scheme" content="light dark">
        <meta name="theme-color" content="{{ $isClinic ? '#f2f6fc' : '#f4f5f7' }}" media="(prefers-color-scheme: light)">
        <meta name="theme-color" content="{{ $isClinic ? '#101b2d' : '#111318' }}" media="(prefers-color-scheme: dark)">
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
            <span class="boot-splash__mark">
                <svg viewBox="-9 -16 366 366" width="38" height="38" class="loader-mark" aria-hidden="true">
                    <path d="M125 115V79a58 58 0 0 1 116 0v36" fill="none" stroke="currentColor" stroke-width="22" stroke-linecap="round" stroke-linejoin="round" />
                    <path d="M78 115h210c15 0 27 10 30 25l34 150c4 18-9 35-28 35H112c-18 0-31-16-27-34l22-119H63c-9 0-16-7-16-16v-25c0-9 7-16 16-16h15z" fill="currentColor" />
                    <path class="loader-tile" style="--delay: 0ms" d="M31 190h117l-27 27H18c-10 0-16-11-11-19l10-16c3-5 8-8 14-8z" fill="currentColor" />
                    <path class="loader-tile" style="--delay: 200ms" d="M17 260h75l-26 27H7c-10 0-16-11-11-19l8-13c3-5 8-8 13-8z" fill="currentColor" />
                </svg>
            </span>
            <span class="boot-splash__name">Business<span>OS</span></span>
            <span class="sr-only">{{ __('Loading…') }}</span>
        </div>
        <x-inertia::app />
    </body>
</html>
