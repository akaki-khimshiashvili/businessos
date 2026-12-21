{{--
    SOFT ('clinic-soft'): friendly pastels, very round (28-36px cards, pill buttons and chips), violet accent, a centred
    hero, tinted service cards per category, big rounded doctor cards, rounded system type. Ignores the clinic's accent.
--}}
@php
    $softDark = <<<'CSS'
--bg: #17141f; --surface: #1f1b2a; --card: #262135; --ink: #f3f0fa; --muted: #b0a9c0;
--line: rgb(243 240 250 / .12); --rule: rgb(243 240 250 / .24); --tint: rgb(184 170 255 / .14);
--glass: rgb(23 20 31 / .78); --shadow: 0 12px 32px rgb(0 0 0 / .3); --scrim: rgb(5 3 12 / .62);
--accent: #b8aaff; --accent-ink: #b8aaff; --on-accent: #17141f; --btn-bg: #b8aaff; --btn-ink: #17141f;
--ok: #6ee7b7; --danger: #ff9a9a;
--band: #2d2646; --on-band: #f1edff;
--t1: #2a2545; --t2: #3a2b34; --t3: #1f3430; --t4: #1f3041;
CSS;
@endphp
:root {
    --bg: #fbf7f4; --surface: #f5eee9; --card: #fff; --ink: #231f2e; --muted: #625b6e;
    --line: rgb(35 31 46 / .1); --rule: rgb(35 31 46 / .2); --tint: rgb(109 91 208 / .09);
    --glass: rgb(251 247 244 / .8); --shadow: 0 1px 2px rgb(60 40 90 / .04), 0 12px 32px rgb(60 40 90 / .07); --scrim: rgb(35 31 46 / .4);
    --accent: #6d5bd0; --accent-ink: #5b49c0; --on-accent: #fff; --btn-bg: #6d5bd0; --btn-ink: #fff;
    --ok: #1d7a4d; --danger: #b3342a;
    --band: #ece8fb; --on-band: #2b2160;
    --t1: #ece8fb; --t2: #fde9de; --t3: #def3ea; --t4: #e0eefa;
    --font-body: ui-rounded, "SF Pro Rounded", "Hiragino Maru Gothic ProN", system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Georgian", "BPG Nino Mtavruli", Arial, sans-serif;
    --font-display: var(--font-body);
    --r-sm: 16px; --r-md: 20px; --r-lg: 28px; --r-xl: 32px; --r-pill: 999px;
    --maxw: 1120px; --gutter: clamp(20px, 4vw, 32px); --nav: 68px; --ease: cubic-bezier(.23, 1, .32, 1);
    color-scheme: light dark;
}
html[data-theme="dark"] { color-scheme: dark; {!! $softDark !!} }
html[data-theme="light"] { color-scheme: light; }
@media (prefers-color-scheme: dark) { html:not([data-theme]) { {!! $softDark !!} } }
@media (prefers-contrast: more) { :root { --line: color-mix(in srgb, var(--ink) 45%, transparent); --muted: color-mix(in srgb, var(--ink) 85%, var(--bg)); } }

@verbatim
.nav .btn { min-height: 44px; }
.btn-quiet { background: var(--quiet-bg, var(--t1)); color: var(--quiet-ink, var(--ink)); box-shadow: inset 0 0 0 1.5px var(--quiet-ink, color-mix(in srgb, var(--ink) 42%, transparent)); }

/* Centred hero with pill chips and a floating status card */
.hero { padding: clamp(40px, 7vw, 88px) 0 clamp(16px, 3vw, 40px); }
.hero-grid { justify-items: center; text-align: center; grid-template-areas: "copy" "facts"; gap: 32px; }
.hero-copy { display: flex; flex-direction: column; align-items: center; max-width: 52rem; }
.eyebrow { display: inline-block; padding: 8px 18px; border-radius: var(--r-pill); background: var(--t1); color: var(--ink); margin-bottom: 28px; font-weight: 600; }
.hero h1 { font-size: clamp(2.5rem, 1.3rem + 5.2vw, 5.25rem); font-weight: 700; letter-spacing: -.035em; line-height: 1.04; }
.lead { margin-inline: auto; }
.cta { justify-content: center; }
.trust { justify-content: center; gap: 12px; padding: 0; border: 0; }
.finder-box { margin-inline: auto; }
.finder-count { text-align: center; }
.trust span { padding: 10px 20px; border-radius: var(--r-pill); background: var(--t1); color: var(--ink); font-weight: 600; }
.trust span:nth-child(2) { background: var(--t2); }
.trust span:nth-child(3) { background: var(--t3); }
.status { padding: 8px 16px; border-radius: var(--r-pill); background: var(--t3); margin-bottom: 18px; }
.status:not(.open) { background: var(--t4); }
@media (min-width: 900px) { .hero-grid { grid-template-columns: minmax(0, 1fr); grid-template-areas: "copy" "facts"; gap: 36px; } }
/* Sections */
.section-title { font-weight: 700; }
.group-title { display: inline-block; padding: 6px 14px; border-radius: var(--r-pill); background: var(--tc, var(--t1)); color: var(--ink); margin: 0 0 16px; letter-spacing: .04em; }

/* Services: tinted cards, a tint per category */
.group { --tc: var(--t1); }
.group:nth-of-type(4n + 2) { --tc: var(--t2); }
.group:nth-of-type(4n + 3) { --tc: var(--t3); }
.group:nth-of-type(4n + 4) { --tc: var(--t4); }
.list { display: grid; grid-template-columns: minmax(0, 1fr); gap: 16px; background: transparent; border: 0; border-radius: 0; overflow: visible; }
.list > li, .list > li + li { background: var(--tc); border: 0; border-radius: var(--r-lg); overflow: hidden; }
.row { flex-direction: column; align-items: stretch; justify-content: space-between; gap: 20px; padding: 24px; height: 100%; border-radius: inherit; }
.row-title { font-size: 1.1875rem; }
.row-text, .row-meta { color: color-mix(in srgb, var(--ink) 72%, transparent); }
.row-side { justify-content: flex-start; }
.row-price { background: var(--card); color: var(--ink); padding: 6px 16px; border-radius: var(--r-pill); }
.row-side:not(:has(.row-price)) { display: none; }
.chev { display: none; }
@media (hover: hover) and (pointer: fine) { .row:hover { background: color-mix(in srgb, var(--ink) 5%, transparent); } }
.row:active { background: color-mix(in srgb, var(--ink) 8%, transparent); }
@media (min-width: 720px) { .list { grid-template-columns: repeat(2, minmax(0, 1fr)); } }

/* Doctors: large rounded cards */
.doctor { background: var(--card); border-radius: var(--r-xl); padding: 12px; box-shadow: var(--shadow); }
.portrait { border-radius: var(--r-xl); background: var(--t1); }
.doctor:nth-child(4n + 2) .portrait { background: var(--t2); }
.doctor:nth-child(4n + 3) .portrait { background: var(--t3); }
.doctor:nth-child(4n + 4) .portrait { background: var(--t4); }
.initial { font-family: var(--font-body); font-weight: 600; color: var(--ink); opacity: .55; }
.doctor-body { padding: 18px 12px 10px; }
.doctor-specialty { color: var(--accent-ink); }
.text-link { margin-top: 16px; padding: 0 22px; border-radius: var(--r-pill); background: var(--btn-bg); color: var(--btn-ink); }
.text-link::after { content: ""; }

/* Contact and closing */
.table, .list { box-shadow: none; }
.table { border-color: transparent; box-shadow: var(--shadow); border-radius: var(--r-xl); }
.table li.today { background: var(--t1); }
.band { border-radius: 36px; padding: clamp(48px, 8vw, 96px) 24px; }
.band h2 { font-weight: 700; }
@endverbatim
