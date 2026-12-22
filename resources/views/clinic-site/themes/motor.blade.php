{{--
    MOTOR ('clinic-motor'): a garage or gym. Graphite and signal orange, heavy sans titles, a hero with a slanted colour
    block, services as a numbered grid of tiles with big prices.
--}}
@php
    $motorDark = <<<'CSS'
--bg: #101215; --surface: #171a1f; --card: #1d2127; --ink: #f2f4f7; --muted: #a9b0ba;
--line: rgb(242 244 247 / .13); --rule: rgb(242 244 247 / .4); --tint: color-mix(in srgb, var(--accent) 20%, transparent);
--glass: rgb(16 18 21 / .8); --shadow: none; --scrim: rgb(0 0 0 / .66);
--accent-ink: color-mix(in srgb, var(--accent) 62%, #fff); --ok: #4ade80; --danger: #ff8a80;
--edge: #f2f4f7;
CSS;
@endphp
:root {
    --accent: #c2410c;
    --accent-ink: color-mix(in srgb, var(--accent) 88%, #000); --on-accent: #fff; --btn-bg: var(--accent); --btn-ink: #fff;
    --bg: #f5f6f8; --surface: #e9ebef; --card: #ffffff; --ink: #14171c; --muted: #4c5563;
    --line: rgb(20 23 28 / .13); --rule: rgb(20 23 28 / .5); --tint: color-mix(in srgb, var(--accent) 10%, transparent);
    --glass: rgb(245 246 248 / .84); --shadow: none; --scrim: rgb(20 23 28 / .55);
    --ok: #15803d; --danger: #b91c1c; --edge: #14171c;
    --band: var(--accent); --on-band: #fff;
    --font-body: system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Georgian", "BPG Nino Mtavruli", "Helvetica Neue", Arial, sans-serif;
    --font-display: var(--font-body);
    --r-sm: 6px; --r-md: 6px; --r-lg: 8px; --r-xl: 8px; --r-pill: 6px;
    --maxw: 1200px; --gutter: clamp(20px, 4vw, 40px); --nav: 68px; --ease: cubic-bezier(.23, 1, .32, 1);
    color-scheme: light dark;
}
html[data-theme="dark"] { color-scheme: dark; {!! $motorDark !!} }
html[data-theme="light"] { color-scheme: light; }
@media (prefers-color-scheme: dark) { html:not([data-theme]) { {!! $motorDark !!} } }
@media (prefers-contrast: more) { :root { --line: var(--ink); --muted: var(--ink); } }

@verbatim
.nav .btn { min-height: 44px; }
.brand { font-weight: 800; letter-spacing: -.03em; font-size: 1.25rem; }
.btn { font-weight: 700; }

/* Hero: a card with a slanted accent block down its right side */
.hero { padding: clamp(12px, 2vw, 24px) 0 0; }
.hero-grid { gap: 0; --face-r: 8px; --face-ring: var(--card); position: relative; overflow: hidden; background: var(--card); border: 1px solid var(--line); border-left: 8px solid var(--accent); border-radius: var(--r-xl); padding: clamp(32px, 6vw, 96px) clamp(20px, 4vw, 56px); }
@media (min-width: 900px) {
    .hero-grid { padding-right: 30%; }
    .hero-grid::after { content: ""; position: absolute; top: 0; bottom: 0; right: 0; width: 26%; background: repeating-linear-gradient(115deg, var(--accent) 0 40px, color-mix(in srgb, var(--accent) 80%, #000) 40px 80px); clip-path: polygon(32% 0, 100% 0, 100% 100%, 0 100%); }
}
.hero h1 { font-size: clamp(2.75rem, 1.2rem + 6.5vw, 6rem); font-weight: 800; line-height: .98; letter-spacing: -.04em; }
.lead { color: var(--ink); }

/* Sections */
.section-title { font-weight: 800; letter-spacing: -.04em; font-size: clamp(2.25rem, 1.2rem + 3.5vw, 3.75rem); }
.section-title::after { content: ""; display: block; width: 72px; height: 6px; margin-top: 16px; background: var(--accent); }
.group-title { color: var(--ink); font-weight: 800; }

/* Services: numbered tiles */
#services { counter-reset: svc; }
.list { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 260px), 1fr)); gap: 12px; background: transparent; border: 0; border-radius: 0; overflow: visible; }
.list > li { display: flex; min-width: 0; counter-increment: svc; }
.list > li + li { border-top: 0; }
.row { flex: 1; flex-direction: column; align-items: stretch; justify-content: space-between; gap: 24px; padding: 20px; background: var(--card); border: 1px solid var(--line); border-radius: var(--r-lg); transition: transform 180ms var(--ease), border-color 180ms var(--ease); }
.row::before { content: counter(svc, decimal-leading-zero); font-weight: 800; font-size: .875rem; color: var(--accent-ink); font-variant-numeric: tabular-nums; }
.row-main { flex: 1; margin-top: -12px; }
.row-title { font-size: 1.25rem; font-weight: 800; letter-spacing: -.02em; line-height: 1.2; }
.row-side { justify-content: space-between; border-top: 1px solid var(--line); padding-top: 14px; }
.row-price { font-size: 1.5rem; font-weight: 800; letter-spacing: -.02em; }
.row:active { transform: scale(.98); background: var(--card); }
@media (hover: hover) and (pointer: fine) { .row:hover { background: var(--card); border-color: var(--accent); } }

/* People */
.portrait { border-radius: var(--r-lg); }
.doctor-name { font-weight: 800; letter-spacing: -.02em; }

/* Contact and closing */
.table { border-top: 6px solid var(--accent); }
.band { text-align: left; }
.band h2 { font-weight: 800; letter-spacing: -.04em; }
@endverbatim
