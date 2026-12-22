{{--
    A clinic's website, one static page (ClinicSiteBundle). Services and doctors come from clinic-site/catalog and are
    refreshed from the app when the page opens, so a price change needs no new publish. Booking happens on the clinic's
    own booking page: every Book button leads there. Everything is inline (no build step); the only outside request is the
    one Google Fonts stylesheet ($fontHref), present only when the owner chose a web font. Two font families run the page:
    var(--font-display) for titles and var(--font-body) for everything else. The small
    script at the end adds the search, the open/closed status, the scroll reveal and the mobile Book bar.
    Expects: $clinic, $meta, $accent, $catalogHtml, $stats, $bookingApi, $liveUrl (null: no refresh), $locale, and optionally
    $template (clinic | clinic-editorial | clinic-soft | clinic-bold; default clinic). The design's CSS lives in clinic-site/themes/*.
    The owner's Studio choices arrive as $lookCss (CSS variables over the design), $lookTheme (auto | light | dark),
    $sections (doctors, services, search, hours: bool) and $clinic['headline'] / ['ctaLabel']. With $preview the page keeps the
    sections that are switched off (marked data-off) and listens for changes from the editor (clinic-site/studio-listener).
--}}
@php
    $say = fn (string $key, array $replace = []): string => isset($site) ? $site->t($key, $replace) : __($key, $replace);
    $intro = $clinic['tagline'] ?? $clinic['defaultTagline'] ?? ($clinic['about'] ? \Illuminate\Support\Str::limit(preg_replace('/\s+/u', ' ', $clinic['about']), 180) : null);
    $hoursData = array_map(fn (array $row): array => [$row['weekday'], $row['ranges'], $row['day']], $clinic['hours']);
    $preview = $preview ?? false;
    $sections = $sections ?? ['doctors' => true, 'services' => true, 'search' => true, 'hours' => true];
    $lookCss = $lookCss ?? '';
    $lookTheme = $lookTheme ?? 'auto';
    $showHours = $sections['hours'] && count($clinic['hours']) > 0;
    $hasFacts = $clinic['address'] || $clinic['phone'];
    $hasContact = $clinic['about'] || $hasFacts || $showHours;
    $off = fn (bool $on): string => $on ? '' : ' data-off';
    $mapsUrl = $clinic['address'] ? 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($clinic['address']) : null;
    $tel = $clinic['phone'] ? 'tel:'.preg_replace('/[^0-9+]/', '', $clinic['phone']) : null;
    $template = $template ?? 'clinic';
    $themeFile = match ($template) {
        'clinic-editorial' => 'editorial',
        'clinic-soft' => 'soft',
        'clinic-bold' => 'bold',
        default => 'calm',
    };
    $fontHref = $fontHref ?? null;
    $themeColors = $themeColors ?? match ($template) {
        'clinic-editorial' => ['#f5f0e8', '#14110f'],
        'clinic-soft' => ['#fbf7f4', '#17141f'],
        'clinic-bold' => ['#ffffff', '#000000'],
        default => ['#fbfcfb', '#0b0f0e'],
    };
    $canBook = $clinic['canBook'] ?? true;
    $bookLabel = $clinic['ctaLabel'] ?? $say('Book appointment');
    $bookingText = collect(['Back', 'Close', 'Search services', 'Choose a service', 'Choose a doctor', 'Pick a time', 'Your details', 'Booked', 'Any doctor', 'First available doctor', 'Earliest available', 'Today', 'Tomorrow', 'Earlier days', 'Later days', 'Morning', 'Afternoon', 'Evening', 'No free times on this day', 'No free times soon. Please call the clinic.', 'Full name', 'Phone', 'Email (optional)', 'Note for the clinic (optional)', 'I agree to the', 'Terms of Service', 'and', 'Privacy Policy', 'Confirm booking', 'Booking…', 'Add to calendar', 'Manage your visit', 'Your visit is booked', 'Your request is sent', 'The clinic will confirm your visit shortly.', 'That time was just taken. Please pick another.', 'Please check the highlighted fields.', 'Too many attempts. Please try again later.', 'Could not reach the clinic. Check your connection and try again.', 'Booking is not available right now.', 'Call :phone', 'Times are in clinic time (:zone)', 'Please accept to continue', 'Step :current of :total', 'from :amount', 'min', 'Free', ':hours h', ':hours h :minutes min', 'Nothing found', 'Clear', 'Try again', 'Please confirm you are not a robot and try again.', 'We could not run the security check right now. Please try again in a moment.', 'Could not load the security check. Check your connection and try again.'])->mapWithKeys(fn (string $text): array => [$text => $say($text)])->all();
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" data-template="{{ $template }}"@if (! $canBook) class="no-book"@endif @if ($lookTheme !== 'auto') data-theme="{{ $lookTheme }}"@endif>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="color-scheme" content="light dark">
        <meta name="theme-color" content="{{ $themeColors[0] }}" media="(prefers-color-scheme: light)">
        <meta name="theme-color" content="{{ $themeColors[1] }}" media="(prefers-color-scheme: dark)">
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
        <link rel="icon" href="data:image/svg+xml,{{ rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><rect width="32" height="32" rx="9" fill="'.$accent.'"/><text x="16" y="22" font-family="Georgia,serif" font-size="17" text-anchor="middle" fill="#fff">'.e(mb_substr($clinic['name'], 0, 1)).'</text></svg>') }}">
        <script>
            (function () {
                var r = document.documentElement, C = { light: '{{ $themeColors[0] }}', dark: '{{ $themeColors[1] }}' }, t = null, D = '{{ $lookTheme }}';
                r.classList.add('js');
                try { t = localStorage.getItem('clinic-theme'); } catch (e) {}
                function set(m) {
                    r.setAttribute('data-theme', m);
                    document.querySelectorAll('meta[name="theme-color"]').forEach(function (el) { el.removeAttribute('media'); el.setAttribute('content', C[m]); });
                }
                var mq = window.matchMedia ? matchMedia('(prefers-color-scheme: dark)') : null;
                set(t === 'light' || t === 'dark' ? t : (D === 'light' || D === 'dark' ? D : (mq && mq.matches ? 'dark' : 'light')));
                window.clinicTheme = set;
                if (mq && mq.addEventListener) { mq.addEventListener('change', function (e) { var s = null; try { s = localStorage.getItem('clinic-theme'); } catch (x) {} if (s !== 'light' && s !== 'dark' && D === 'auto') { set(e.matches ? 'dark' : 'light'); } }); }
            })();
        </script>
        <style>
            @include('clinic-site.base-css')
            @include('clinic-site.themes.'.$themeFile)
            @include('clinic-site.booking-css')
        </style>
        @if ($fontHref)
            <link rel="preconnect" href="https://fonts.googleapis.com">
            <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
            <link rel="stylesheet" href="{{ $fontHref }}" id="look-fonts">
        @endif
        @if ($lookCss !== '' || $preview)
            <style id="look-override">{!! $lookCss !!}</style>
        @endif
    </head>
    <body id="site"
          @if ($preview) data-preview data-look-defaults="{{ json_encode($lookSpec, JSON_UNESCAPED_UNICODE) }}" data-words="{{ json_encode(['tagline' => $clinic['tagline'], 'about' => $clinic['about'], 'headline' => $clinic['headline'] === $clinic['name'] ? null : $clinic['headline'], 'ctaLabel' => $clinic['ctaLabel']], JSON_UNESCAPED_UNICODE) }}" data-name="{{ $clinic['name'] }}" data-default-tagline="{{ $clinic['defaultTagline'] }}" data-book-label="{{ $say('Book appointment') }}" data-has-facts="{{ $hasFacts ? '1' : '0' }}" @endif
          data-book-api="{{ $bookingApi }}"
          data-i18n="{{ json_encode($bookingText, JSON_UNESCAPED_UNICODE) }}"
          data-locale="{{ $locale }}"
          data-tz="{{ $clinic['timezone'] }}"
          data-hours="{{ json_encode($hoursData) }}"
          data-t-open="{{ __('Open now · until :time') }}"
          data-t-closed="{{ __('Closed') }}"
          data-t-opens="{{ __('Closed · opens :day :time') }}"
          data-t-results="{{ __(':count results') }}"
          data-t-services="{{ __(':count services') }}"
          data-t-doctors="{{ $say(':count doctors') }}"
          data-t-languages="{{ __(':count languages') }}">
        <a class="skip" href="#main">{{ __('Skip to content') }}</a>

        <header class="nav" id="nav">
            <div class="wrap">
                <a class="brand" href="#top">{{ $clinic['name'] }}</a>
                <nav class="nav-links" aria-label="{{ $clinic['name'] }}">
                    @if (($stats['services'] ?? 0) > 0 && ($preview || $sections['services']))
                        <a href="#services" data-nav="services"{!! $off($sections['services']) !!}>{{ __('Services') }}</a>
                    @endif
                    @if (($stats['doctors'] ?? 0) > 0 && ($preview || $sections['doctors']))
                        <a href="#doctors" data-nav="doctors"{!! $off($sections['doctors']) !!}>{{ $say('Doctors') }}</a>
                    @endif
                    @if ($hasContact || $preview)
                        <a href="#contact" data-nav="contact"{!! $off($hasContact) !!}>{{ __('Contact') }}</a>
                    @endif
                </nav>
                <button class="menu-btn press" id="menuBtn" type="button" aria-label="{{ __('Menu') }}" aria-expanded="false" aria-controls="menuPanel">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M4 8h16M4 16h16"/></svg>
                </button>
                <button class="theme-btn press" data-theme-btn id="themeBtn" type="button" aria-label="{{ __('Switch theme') }}" aria-pressed="false">
                    <svg class="i-sun" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
                    <svg class="i-moon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 14.5A8.5 8.5 0 019.5 4a8.5 8.5 0 1010.5 10.5z"/></svg>
                </button>
                <a class="btn press" data-book data-edit="cta" href="{{ $clinic['bookUrl'] }}">{{ $bookLabel }}</a>
                @if (! $canBook && $tel)
                    <a class="btn press call-btn" href="{{ $tel }}">{{ __('Call') }}</a>
                @endif
            </div>
        </header>

        <div class="menu" id="menuPanel" role="dialog" aria-modal="true" aria-label="{{ __('Menu') }}" hidden>
            <div class="wrap menu-head">
                <span class="brand">{{ $clinic['name'] }}</span>
                <span class="menu-actions">
                    <button class="theme-btn press" data-theme-btn id="menuTheme" type="button" aria-label="{{ __('Switch theme') }}" aria-pressed="false">
                    <svg class="i-sun" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
                    <svg class="i-moon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 14.5A8.5 8.5 0 019.5 4a8.5 8.5 0 1010.5 10.5z"/></svg>
                </button>
                    <button class="theme-btn press" id="menuClose" type="button" aria-label="{{ __('Close') }}" style="display:grid">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
                    </button>
                </span>
            </div>
            <nav class="wrap menu-links" id="menuLinks" aria-label="{{ $clinic['name'] }}"></nav>
        </div>

        <main id="main">
            <section class="hero" id="top">
                <div class="wrap hero-grid">
                    <div class="hero-copy">
                        <p class="eyebrow">{{ $template === 'clinic-editorial' ? trim($clinic['label'].($clinic['address'] ? ' / '.$clinic['address'] : '')) : ($clinic['address'] ?? $clinic['label']) }}</p>
                        <h1 data-edit="headline">{{ $clinic['headline'] }}</h1>
                        @if ($intro || $preview)
                            <p class="lead" data-edit="tagline"{!! $off((bool) $intro) !!}>{{ $intro }}</p>
                        @endif
                        <div class="cta">
                            <a class="btn btn-lg press" id="heroCta" data-book data-edit="cta" href="{{ $clinic['bookUrl'] }}">{{ $bookLabel }}</a>
                            @if ($tel)
                                <a class="btn btn-lg btn-quiet press" href="{{ $tel }}">{{ __('Call') }}</a>
                            @endif
                        </div>
                        @if ($preview && ! $canBook)
                            <p class="book-note">{{ __('Book buttons appear once your booking page is on and you have services to book.') }}</p>
                        @endif
                        <div class="faces" id="faces" hidden></div>
                    </div>

                    <p class="trust" id="trust">
                        @if (($stats['services'] ?? 0) > 0 && ($preview || $sections['services']))
                            <span data-trust="services" data-section-stat="services"{!! $off($sections['services']) !!}>{{ __(':count services', ['count' => $stats['services']]) }}</span>
                        @endif
                        @if (($stats['doctors'] ?? 0) > 0 && ($preview || $sections['doctors']))
                            <span data-trust="doctors" data-section-stat="doctors"{!! $off($sections['doctors']) !!}>{{ $say(':count doctors', ['count' => $stats['doctors']]) }}</span>
                        @endif
                        @if (($stats['languages'] ?? 0) > 0)
                            <span data-trust="languages">{{ __(':count languages', ['count' => $stats['languages']]) }}</span>
                        @endif
                    </p>
                </div>
            </section>

            @if ($preview || $sections['search'])
            <div class="finder" id="finder" role="search" data-section="search"{!! $off($sections['search']) !!}>
                <div class="wrap">
                    <div class="finder-box">
                        <svg class="finder-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
                        <input id="q" type="search" inputmode="search" enterkeyhint="search" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="{{ $say('Search services or doctors') }}" aria-label="{{ $say('Search services or doctors') }}">
                        <button class="finder-clear" id="qClear" type="button" aria-label="{{ __('Clear') }}" hidden>
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
                        </button>
                    </div>
                    <p class="finder-count" id="qCount" role="status" aria-live="polite"></p>
                </div>
            </div>
            @endif

            <div id="catalog">{!! $catalogHtml !!}</div>

            @if ($preview || $sections['search'])
                <div class="empty" id="empty" hidden>
                    <div class="wrap">
                        <h2>{{ __('Nothing found') }}</h2>
                        <p>{{ __('Try another spelling or fewer words.') }}</p>
                        <button class="btn btn-quiet press" type="button" id="emptyClear">{{ __('Clear') }}</button>
                    </div>
                </div>
            @endif

            @if ($hasContact || $preview)
                <section class="section" id="contact" aria-labelledby="contact-title"{!! $off($hasContact) !!}>
                    <div class="wrap">
                        <h2 class="section-title reveal" id="contact-title" @if ($preview) data-t-about="{{ __('About us') }}" data-t-contact="{{ __('Contact') }}" @endif>{{ $clinic['about'] ? __('About us') : __('Contact') }}</h2>
                        <div class="contact-grid">
                            <div class="reveal">
                                @if ($clinic['about'] || $preview)
                                    <p class="about" data-edit="about"{!! $off((bool) $clinic['about']) !!}>{{ $clinic['about'] }}</p>
                                @endif
                                @if ($clinic['address'] || $clinic['phone'])
                                    <dl class="facts">
                                        @if ($clinic['address'])
                                            <div class="fact">
                                                <dt>{{ __('Address') }}</dt>
                                                <dd>{{ $clinic['address'] }} · <a href="{{ $mapsUrl }}" target="_blank" rel="noopener">{{ __('Get directions') }}</a></dd>
                                            </div>
                                        @endif
                                        @if ($clinic['phone'])
                                            <div class="fact">
                                                <dt>{{ __('Phone') }}</dt>
                                                <dd><a href="{{ $tel }}">{{ $clinic['phone'] }}</a></dd>
                                            </div>
                                        @endif
                                    </dl>
                                @endif
                            </div>
                            @if (count($clinic['hours']) > 0 && ($preview || $sections['hours']))
                                <div class="table reveal" style="--d: 60ms" data-section="hours"{!! $off($sections['hours']) !!}>
                                    <h3>{{ __('Opening hours') }}</h3>
                                    <p class="status" id="status" hidden><span class="dot" aria-hidden="true"></span><span id="statusText"></span></p>
                                    <ul>
                                        @foreach ($clinic['hours'] as $row)
                                            <li data-wd="{{ $row['weekday'] }}"><span>{{ $row['day'] }}</span><span>{{ $row['time'] }}</span></li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                        </div>
                    </div>
                </section>
            @endif

            <div class="wrap">
                <section class="band reveal" id="band" aria-labelledby="band-title">
                    <h2 id="band-title">{{ $say('Book your visit') }}</h2>
                    <a class="btn btn-lg btn-light press" data-book data-edit="cta" href="{{ $clinic['bookUrl'] }}">{{ $bookLabel }}</a>
                </section>
            </div>
        </main>

        <footer>
            <div class="wrap">
                <span>{{ $clinic['name'] }}</span>
                <span>{{ __('Booking by BusinessOS') }}</span>
            </div>
            @if ($template === 'clinic-bold')
                <div class="wrap wordmark" aria-hidden="true">{{ $clinic['name'] }}</div>
            @endif
        </footer>

        <div class="dock" id="dock">
            <a class="btn btn-lg press" data-book data-edit="cta" href="{{ $clinic['bookUrl'] }}">{{ $bookLabel }}</a>
        </div>

        <script>
            (function () {
                var root = document.documentElement;
                try {
                    var body = document.getElementById('site');
                    var box = document.getElementById('catalog');
                    var d = body.dataset;
                    var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
                    var hasIO = 'IntersectionObserver' in window;

                    /* Theme: light or dark, remembered; the head script has already set the first one */
                    var tbtns = document.querySelectorAll('[data-theme-btn]');
                    var isDark = function () { return root.getAttribute('data-theme') === 'dark'; };
                    var themeMeta = function () { tbtns.forEach(function (b) { b.setAttribute('aria-pressed', isDark() ? 'true' : 'false'); }); };
                    themeMeta();
                    var toggleTheme = function () {
                        var next = isDark() ? 'light' : 'dark';
                        if (!reduce) { root.classList.add('theme-fade'); setTimeout(function () { root.classList.remove('theme-fade'); }, 240); }
                        if (window.clinicTheme) { window.clinicTheme(next); } else { root.setAttribute('data-theme', next); }
                        try { localStorage.setItem('clinic-theme', next); } catch (e) {}
                        themeMeta();
                    };
                    tbtns.forEach(function (b) { b.addEventListener('click', toggleTheme); });

                    /* Phone menu: the nav links in a full-screen panel */
                    var mbtn = document.getElementById('menuBtn'), mpanel = document.getElementById('menuPanel'), mlinks = document.getElementById('menuLinks');
                    if (mbtn && mpanel && mlinks) {
                        document.querySelectorAll('.nav-links a').forEach(function (a) { var c = a.cloneNode(true); c.removeAttribute('data-nav'); mlinks.appendChild(c); });
                        var mHide;
                        var setMenu = function (open) {
                            clearTimeout(mHide);
                            mbtn.setAttribute('aria-expanded', open ? 'true' : 'false');
                            if (open) {
                                mpanel.hidden = false;
                                void mpanel.offsetWidth;
                                mpanel.classList.add('open');
                                document.documentElement.style.overflow = 'hidden';
                                var first = mpanel.querySelector('a'); if (first) { first.focus({ preventScroll: true }); }
                            } else {
                                mpanel.classList.remove('open');
                                document.documentElement.style.overflow = '';
                                mHide = setTimeout(function () { mpanel.hidden = true; }, reduce ? 0 : 260);
                                mbtn.focus({ preventScroll: true });
                            }
                        };
                        mbtn.addEventListener('click', function () { setMenu(true); });
                        document.getElementById('menuClose').addEventListener('click', function () { setMenu(false); });
                        mlinks.addEventListener('click', function (e) { if (e.target.closest('a')) { setMenu(false); } });
                        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && mpanel.classList.contains('open')) { setMenu(false); } });
                        matchMedia('(min-width: 720px)').addEventListener('change', function (m) { if (m.matches && mpanel.classList.contains('open')) { setMenu(false); } });
                    }

                    /* Nav border once scrolled */
                    var nav = document.getElementById('nav');
                    var onScroll = function () { nav.classList.toggle('scrolled', window.scrollY > 8); };
                    window.addEventListener('scroll', onScroll, { passive: true });
                    onScroll();

                    /* Scroll reveal: once, staggered inside a group */
                    var seen = hasIO ? new IntersectionObserver(function (entries) {
                        entries.forEach(function (entry) {
                            if (entry.isIntersecting) { entry.target.classList.add('in'); seen.unobserve(entry.target); }
                        });
                    }, { rootMargin: '0px 0px -8% 0px', threshold: 0.05 }) : null;
                    function reveal(scope) {
                        var groups = new Map();
                        scope.querySelectorAll('.reveal:not(.in)').forEach(function (el) {
                            if (!seen) { el.classList.add('in'); return; }
                            var n = groups.get(el.parentNode) || 0;
                            groups.set(el.parentNode, n + 1);
                            el.style.setProperty('--d', Math.min(n, 5) * 50 + 'ms');
                            seen.observe(el);
                        });
                    }

                    /* Search: Latin and Georgian letters find each other */
                    var GE = { 'ა': 'a', 'ბ': 'b', 'გ': 'g', 'დ': 'd', 'ე': 'e', 'ვ': 'v', 'ზ': 'z', 'თ': 't', 'ი': 'i', 'კ': 'k', 'ლ': 'l', 'მ': 'm', 'ნ': 'n', 'ო': 'o', 'პ': 'p', 'ჟ': 'zh', 'რ': 'r', 'ს': 's', 'ტ': 't', 'უ': 'u', 'ფ': 'p', 'ქ': 'k', 'ღ': 'gh', 'ყ': 'k', 'შ': 'sh', 'ჩ': 'ch', 'ც': 'ts', 'ძ': 'dz', 'წ': 'ts', 'ჭ': 'ch', 'ხ': 'kh', 'ჯ': 'j', 'ჰ': 'h' };
                    function key(text) {
                        var out = '';
                        String(text).toLowerCase().split('').forEach(function (ch) { out += GE[ch] !== undefined ? GE[ch] : ch; });
                        return out.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9\s]/g, '').replace(/q/g, 'k').replace(/c(?!h)/g, 'k').replace(/\s+/g, ' ').trim();
                    }
                    var input = document.getElementById('q');
                    var clear = document.getElementById('qClear');
                    var count = document.getElementById('qCount');
                    var empty = document.getElementById('empty');

                    var pickedDoctor = '';
                    function byDoctor(el) {
                        if (pickedDoctor === '') { return true; }
                        if (el.dataset.doctorId !== undefined) { return el.dataset.doctorId === pickedDoctor; }
                        return (el.dataset.doctorIds || '').split(',').indexOf(pickedDoctor) > -1;
                    }
                    function filter() {
                        var raw = input ? input.value.toLowerCase().trim() : '';
                        if (clear) { clear.hidden = raw === ''; }
                        var items = box.querySelectorAll('[data-item]');
                        box.querySelectorAll('[data-doctor-filter] .chip').forEach(function (chip) { chip.setAttribute('aria-pressed', String(chip.dataset.pick === pickedDoctor)); });
                        if (raw === '' && pickedDoctor === '') {
                            box.querySelectorAll('[hidden]').forEach(function (el) { el.hidden = false; });
                            if (empty) { empty.hidden = true; count.textContent = ''; }
                            return;
                        }
                        var tokens = raw === '' ? [] : raw.split(/\s+/).map(function (t) { return [t, key(t)]; });
                        var hit = function (el) {
                            var text = el.dataset.search || '', k = key(text);
                            return tokens.every(function (t) { return text.indexOf(t[0]) > -1 || (t[1] !== '' && k.indexOf(t[1]) > -1); });
                        };
                        var names = [];
                        items.forEach(function (el) { if (el.dataset.name && hit(el)) { names.push(el.dataset.name); } });
                        var shown = 0;
                        items.forEach(function (el) {
                            var ok = hit(el);
                            if (!ok && el.dataset.doctors && raw !== '') { ok = names.some(function (n) { return el.dataset.doctors.indexOf(n) > -1; }); }
                            ok = ok && byDoctor(el);
                            el.hidden = !ok;
                            if (ok) { shown++; }
                        });
                        box.querySelectorAll('[data-group]').forEach(function (g) { g.hidden = !g.querySelector('[data-item]:not([hidden])'); });
                        box.querySelectorAll('[data-group-section]').forEach(function (s) { s.hidden = !s.querySelector('[data-item]:not([hidden])'); });
                        box.querySelectorAll('.reveal').forEach(function (el) { el.classList.add('in'); });
                        if (!empty) { return; }
                        empty.hidden = shown > 0;
                        count.textContent = shown > 0 ? d.tResults.replace(':count', shown) : '';
                    }
                    function reset() { input.value = ''; pickedDoctor = ''; filter(); input.focus(); }
                    box.addEventListener('click', function (e) {
                        var chip = e.target.closest ? e.target.closest('[data-doctor-filter] .chip') : null;
                        if (chip) { pickedDoctor = chip.dataset.pick; filter(); }
                    });
                    if (input) {
                        input.addEventListener('input', filter);
                        input.addEventListener('keydown', function (e) { if (e.key === 'Escape' && input.value !== '') { e.preventDefault(); reset(); } });
                        clear.addEventListener('click', reset);
                        document.getElementById('emptyClear').addEventListener('click', reset);
                    }

                    /* Trust strip follows the live catalog */
                    function trust() {
                        var c = box.querySelector('.catalog');
                        if (!c) { return; }
                        [['services', 'tServices'], ['doctors', 'tDoctors'], ['languages', 'tLanguages']].forEach(function (p) {
                            var el = document.querySelector('[data-trust="' + p[0] + '"]');
                            var n = parseInt(c.dataset['count' + p[0].charAt(0).toUpperCase() + p[0].slice(1)], 10) || 0;
                            if (el) { el.textContent = d[p[1]].replace(':count', n); el.hidden = n === 0; }
                        });
                    }

                    /* Doctors' real photos in the hero: only when there are any */
                    function faces() {
                        var el = document.getElementById('faces');
                        if (!el) { return; }
                        el.textContent = '';
                        var imgs = Array.prototype.filter.call(box.querySelectorAll('.doctor .portrait img'), function (img) { return !img.closest('[data-off]'); });
                        el.hidden = imgs.length === 0;
                        Array.prototype.slice.call(imgs, 0, 6).forEach(function (img) {
                            var a = document.createElement('a'), im = document.createElement('img'), name = document.createElement('span');
                            a.className = 'face'; a.href = '#doctors'; a.setAttribute('aria-label', img.alt);
                            im.src = img.currentSrc || img.src; im.alt = ''; im.width = 52; im.height = 52;
                            name.className = 'face-name'; name.setAttribute('aria-hidden', 'true'); name.textContent = img.alt;
                            a.appendChild(im); a.appendChild(name); el.appendChild(a);
                        });
                    }

                    /* Open now / closed, in the clinic's own time */
                    function status() {
                        var hours, tz = d.tz;
                        try { hours = JSON.parse(d.hours); } catch (e) { return; }
                        if (!hours.length) { return; }
                        var parts;
                        try {
                            parts = new Intl.DateTimeFormat('en-US', { timeZone: tz, weekday: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(new Date());
                        } catch (e) { return; }
                        var get = function (t) { return parts.filter(function (p) { return p.type === t; })[0].value; };
                        var wd = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].indexOf(get('weekday')) + 1;
                        var now = parseInt(get('hour'), 10) * 60 + parseInt(get('minute'), 10);
                        var mins = function (t) { var a = t.split(':'); return parseInt(a[0], 10) * 60 + parseInt(a[1], 10); };
                        var ranges = function (day) { var r = hours.filter(function (h) { return h[0] === day; })[0]; return r ? r[1] : []; };
                        var line = null, open = false;
                        ranges(wd).forEach(function (r) { if (mins(r[0]) <= now && now < mins(r[1])) { open = true; line = d.tOpen.replace(':time', r[1]); } });
                        if (!open) {
                            for (var i = 0; i < 7 && !line; i++) {
                                var day = ((wd - 1 + i) % 7) + 1;
                                ranges(day).forEach(function (r) {
                                    if (!line && (i > 0 || mins(r[0]) > now)) {
                                        var name = hours.filter(function (h) { return h[0] === day; })[0][2];
                                        line = d.tOpens.replace(':day', name).replace(':time', r[0]);
                                    }
                                });
                            }
                            line = line || d.tClosed;
                        }
                        var el = document.getElementById('status');
                        if (!el) { return; }
                        document.getElementById('statusText').textContent = line;
                        el.classList.toggle('open', open);
                        el.hidden = false;
                        document.querySelectorAll('[data-wd="' + wd + '"]').forEach(function (li) { li.classList.add('today'); });
                    }

                    /* Mobile Book bar: after the hero button leaves, until the closing band shows */
                    var dock = document.getElementById('dock');
                    if (hasIO) {
                        var past = false, atEnd = false;
                        var sync = function () { dock.classList.toggle('show', past && !atEnd); };
                        new IntersectionObserver(function (e) { past = !e[0].isIntersecting && e[0].boundingClientRect.top < 0; sync(); }).observe(document.getElementById('heroCta'));
                        new IntersectionObserver(function (e) { atEnd = e[0].isIntersecting; sync(); }).observe(document.getElementById('band'));
                    }

                    @include('clinic-site.booking-js')

                    trust(); faces(); status(); reveal(document);
                    if (input && input.value !== '') { filter(); }

                    @if ($liveUrl)
                    /* Today's services and prices from the app; if it cannot be reached, the page as published stays. */
                    if (window.fetch) {
                        fetch({!! json_encode($liveUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}, { headers: { 'ngrok-skip-browser-warning': '1' } })
                            .then(function (response) { return response.ok ? response.text() : null; })
                            .then(function (html) {
                                if (html === null) { return; }
                                box.innerHTML = html;
                                root.classList.toggle('no-book', !!box.querySelector('.catalog[data-booking="off"]'));
                                reveal(box); trust(); faces(); filter();
                            })
                            .catch(function () {});
                    }
                    @endif
                } catch (e) {
                    root.classList.remove('js');
                }
            })();
        </script>
        @if ($preview)
            @include('clinic-site.studio-listener')
        @endif
    </body>
</html>
