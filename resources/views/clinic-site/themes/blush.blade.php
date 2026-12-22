{{--
    BLUSH ('clinic-blush'): a beauty studio. Rose and plum, rounded type, a split gradient hero, services as a grid of
    cards with the price as a chip at the bottom, round portraits.
--}}
@php
    $blushDark = <<<'CSS'
--bg: #171016; --surface: #201620; --card: #281c27; --ink: #f8eef4; --muted: #bfaab7;
--line: rgb(248 238 244 / .12); --rule: rgb(248 238 244 / .24); --tint: color-mix(in srgb, var(--accent) 22%, transparent);
--glass: rgb(23 16 22 / .76); --shadow: 0 1px 2px rgb(0 0 0 / .32), 0 14px 36px rgb(0 0 0 / .26); --scrim: rgb(0 0 0 / .62);
--accent-ink: color-mix(in srgb, var(--accent) 42%, #fff); --ok: #6ed3a0; --danger: #ff9a8f;
--band: color-mix(in srgb, var(--accent) 62%, #000); --on-band: #fff;
CSS;
@endphp
:root {
    --accent: #b0356a;
    --accent-ink: color-mix(in srgb, var(--accent) 88%, #000); --on-accent: #fff; --btn-bg: var(--accent); --btn-ink: #fff;
    --bg: #fffafb; --surface: #fbeef2; --card: #ffffff; --ink: #2b1a26; --muted: #6c5665;
    --line: rgb(43 26 38 / .1); --rule: rgb(43 26 38 / .22); --tint: color-mix(in srgb, var(--accent) 9%, transparent);
    --glass: rgb(255 250 251 / .78); --shadow: 0 1px 2px rgb(43 26 38 / .05), 0 14px 36px rgb(176 53 106 / .08); --scrim: rgb(43 26 38 / .42);
    --ok: #1f7a52; --danger: #b3261e;
    --band: color-mix(in srgb, var(--accent) 90%, #000); --on-band: #fff;
    --font-body: ui-rounded, "SF Pro Rounded", "Hiragino Maru Gothic ProN", system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Georgian", "BPG Nino Mtavruli", Arial, sans-serif;
    --font-display: var(--font-body);
    --r-sm: 12px; --r-md: 16px; --r-lg: 24px; --r-xl: 32px; --r-pill: 999px;
    --maxw: 1160px; --gutter: clamp(20px, 4vw, 32px); --nav: 68px; --ease: cubic-bezier(.23, 1, .32, 1);
    color-scheme: light dark;
}
html[data-theme="dark"] { color-scheme: dark; {!! $blushDark !!} }
html[data-theme="light"] { color-scheme: light; }
@media (prefers-color-scheme: dark) { html:not([data-theme]) { {!! $blushDark !!} } }
@media (prefers-contrast: more) { :root { --line: color-mix(in srgb, var(--ink) 45%, transparent); --muted: var(--ink); } }

@verbatim
.nav .btn { min-height: 44px; }

/* Hero: a wash of rose, title left, the facts of the page below it */
.hero { padding: clamp(12px, 2vw, 24px) 0 0; }
.hero-grid { gap: 0; --face-ring: var(--surface); position: relative; overflow: hidden; isolation: isolate; background: radial-gradient(120% 140% at 100% 0%, color-mix(in srgb, var(--accent) 26%, var(--surface)) 0%, var(--surface) 55%); border-radius: var(--r-xl); padding: clamp(32px, 7vw, 104px) clamp(24px, 5vw, 72px); }
.hero-grid::after { content: ""; position: absolute; z-index: -1; right: -90px; bottom: -130px; width: clamp(220px, 34vw, 420px); aspect-ratio: 1; border-radius: 50%; border: 36px solid color-mix(in srgb, var(--accent) 14%, transparent); pointer-events: none; }
.eyebrow { display: inline-block; padding: 6px 14px; border-radius: var(--r-pill); background: var(--card); box-shadow: inset 0 0 0 1px var(--line); }
.hero h1 { font-size: clamp(2.75rem, 1.3rem + 6vw, 5.75rem); line-height: 1.02; letter-spacing: -.03em; font-weight: 800; max-width: 11em; }

/* Sections */
.section-title { font-weight: 800; }
.group-title { display: inline-block; margin-left: 0; padding: 4px 14px; border-radius: var(--r-pill); background: var(--tint); color: var(--accent-ink); }

/* Services: a grid of cards */
.list { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 280px), 1fr)); gap: 16px; background: transparent; border: 0; border-radius: 0; overflow: visible; }
.list > li { display: flex; min-width: 0; }
.list > li + li { border-top: 0; }
.row { flex: 1; flex-direction: column; align-items: stretch; justify-content: space-between; gap: 20px; padding: 24px; background: var(--card); border: 1px solid var(--line); border-radius: var(--r-lg); box-shadow: var(--shadow); transition: transform 180ms var(--ease), border-color 180ms var(--ease); }
.row-title { font-size: 1.1875rem; font-weight: 700; }
.row-side { justify-content: space-between; }
.row-price { padding: 6px 14px; border-radius: var(--r-pill); background: var(--tint); color: var(--accent-ink); }
.row:active { transform: scale(.98); background: var(--card); }
@media (hover: hover) and (pointer: fine) { .row:hover { background: var(--card); border-color: var(--accent); } }
@media (max-width: 519px) { .row { padding: 20px; gap: 14px; } }

/* People: round portraits */
.portrait { aspect-ratio: 1; border-radius: 50%; width: 82%; margin-inline: auto; }
.doctor-body { align-items: center; text-align: center; }

/* Contact and closing */
.table { box-shadow: var(--shadow); }
.band h2 { font-weight: 800; }
@endverbatim
