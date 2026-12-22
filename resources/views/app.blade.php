@php
    $themePreference = auth()->user()?->theme?->value ?? request()->cookie('theme') ?? 'system';
    $themePreference = in_array($themePreference, ['system', 'light', 'dark'], true) ? $themePreference : 'system';
    // Clinic accounts (and signing one up, and their booking pages) have their own colours; an appointments business keeps the plain shop ones: marked before first paint, so nothing flashes.
    $isClinic = app(\App\Support\Tenancy\CurrentShop::class)->get()?->isClinic() === true
        || (request()->routeIs('book.*') && ! \App\Models\Shop::query()->where('booking_slug', request()->route('slug'))->where('business_type', 'appointments')->exists())
        || (request()->routeIs('register') && request()->query('type') === 'clinic');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme-preference="{{ $themePreference }}" @if ($isClinic) data-business="clinic" @endif>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="color-scheme" content="light dark">
        <meta name="theme-color" content="{{ $isClinic ? '#f2f6fc' : '#fcfcfd' }}" media="(prefers-color-scheme: light)">
        <meta name="theme-color" content="{{ $isClinic ? '#101b2d' : '#0e0f12' }}" media="(prefers-color-scheme: dark)">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="default">
        <meta name="apple-mobile-web-app-title" content="BusinessOS">

        <link rel="manifest" href="/manifest.webmanifest">
        <link rel="icon" href="/favicon.png" type="image/png" sizes="48x48">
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
                <svg viewBox="124 122 780 780" width="34" height="34" class="loader-mark" aria-hidden="true">
                    <path class="loader-tile" style="--delay: 0ms; clip-path: inset(0 0 50% 0)" fill="currentColor" fill-rule="evenodd" d="M 288 134 L 672 296 C 758 332 758 462 672 498 L 642 511 L 672 524 C 758 560 758 692 672 728 L 288 890 L 288 600 L 648 448 C 688 431 688 365 648 348 L 344 220 L 344 388 L 531 467 L 457 498 L 288 424 Z M 344 636 L 344 804 L 648 676 C 688 659 688 593 648 576 L 566 541 Z" />
                    <path class="loader-tile" style="--delay: 200ms; clip-path: inset(50% 0 0 0)" fill="currentColor" fill-rule="evenodd" d="M 288 134 L 672 296 C 758 332 758 462 672 498 L 642 511 L 672 524 C 758 560 758 692 672 728 L 288 890 L 288 600 L 648 448 C 688 431 688 365 648 348 L 344 220 L 344 388 L 531 467 L 457 498 L 288 424 Z M 344 636 L 344 804 L 648 676 C 688 659 688 593 648 576 L 566 541 Z" />
                </svg>
            </span>
            <span class="boot-splash__name">BusinessOS</span>
            <span class="sr-only">{{ __('Loading…') }}</span>
        </div>
        <x-inertia::app />
    </body>
</html>
