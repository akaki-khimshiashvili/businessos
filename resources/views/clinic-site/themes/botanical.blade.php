{{--
    BOTANICAL ('clinic-botanical'): a quiet spa. Sage and cream, a centred serif hero, an arched leaf-green panel,
    arched portraits, services as soft separate rows in one narrow column.
--}}
@php
    $botanicalDark = <<<'CSS'
--bg: #111511; --surface: #171d17; --card: #1d241d; --ink: #edf0e6; --muted: #a7b0a0;
--line: rgb(237 240 230 / .12); --rule: rgb(237 240 230 / .26); --tint: color-mix(in srgb, var(--accent) 22%, transparent);
--glass: rgb(17 21 17 / .76); --shadow: 0 1px 2px rgb(0 0 0 / .3); --scrim: rgb(0 0 0 / .62);
--accent-ink: color-mix(in srgb, var(--accent) 45%, #fff); --ok: #7fd19a; --danger: #ff9a8f;
--band: color-mix(in srgb, var(--accent) 60%, #000); --on-band: #fff;
CSS;
@endphp
:root {
    --accent: #47663f;
    --accent-ink: color-mix(in srgb, var(--accent) 90%, #000); --on-accent: #fff; --btn-bg: var(--accent); --btn-ink: #fff;
    --bg: #faf8f1; --surface: #eef0e5; --card: #fffefa; --ink: #1d241b; --muted: #566050;
    --line: rgb(29 36 27 / .11); --rule: rgb(29 36 27 / .24); --tint: color-mix(in srgb, var(--accent) 10%, transparent);
    --glass: rgb(250 248 241 / .78); --shadow: 0 1px 2px rgb(29 36 27 / .05), 0 16px 40px rgb(29 36 27 / .05); --scrim: rgb(29 36 27 / .42);
    --ok: #2c7a45; --danger: #a9392c;
    --band: color-mix(in srgb, var(--accent) 88%, #000); --on-band: #fff;
    --font-body: system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Georgian", "BPG Nino Mtavruli", "Helvetica Neue", Arial, sans-serif;
    --font-display: Georgia, "Noto Serif Georgian", "Iowan Old Style", "Palatino Linotype", Sylfaen, "Times New Roman", serif;
    --r-sm: 12px; --r-md: 16px; --r-lg: 24px; --r-xl: 32px; --r-pill: 999px;
    --maxw: 1080px; --gutter: clamp(20px, 4vw, 32px); --nav: 68px; --ease: cubic-bezier(.23, 1, .32, 1);
    color-scheme: light dark;
}
html[data-theme="dark"] { color-scheme: dark; {!! $botanicalDark !!} }
html[data-theme="light"] { color-scheme: light; }
@media (prefers-color-scheme: dark) { html:not([data-theme]) { {!! $botanicalDark !!} } }
@media (prefers-contrast: more) { :root { --line: color-mix(in srgb, var(--ink) 45%, transparent); --muted: var(--ink); } }

@verbatim
.nav .btn { min-height: 44px; }
.brand { font-weight: 400; font-size: 1.3rem; }

/* Hero: a tall arch holding the title, centred */
.hero { padding: clamp(16px, 3vw, 32px) 0 0; }
.hero-grid { gap: 0; --face-ring: var(--surface); background: var(--surface); border-radius: min(48vw, 420px) min(48vw, 420px) var(--r-xl) var(--r-xl); padding: clamp(72px, 12vw, 152px) clamp(24px, 6vw, 96px) clamp(40px, 6vw, 80px); text-align: center; }
.hero-copy { display: flex; flex-direction: column; align-items: center; }
.hero h1 { font-weight: 400; font-size: clamp(2.5rem, 1.3rem + 5vw, 5rem); line-height: 1.08; letter-spacing: -.02em; max-width: 13em; }
.cta, .faces { justify-content: center; }

/* Sections */
.section-title { font-weight: 400; text-align: center; }
.group { max-width: 760px; margin-inline: auto; }
.group-title { text-align: center; margin-left: 0; text-transform: none; letter-spacing: 0; font-family: var(--font-display); font-weight: 400; font-size: 1.25rem; color: var(--accent-ink); }
#services .doctor-filter { max-width: 760px; margin-inline: auto; }

/* Services: separate soft pills of rows */
.list { background: transparent; border: 0; border-radius: 0; overflow: visible; display: flex; flex-direction: column; gap: 10px; }
.list > li + li { border-top: 0; }
.row { background: var(--card); border: 1px solid var(--line); border-radius: var(--r-lg); padding: 18px 24px; }
.row-title { font-family: var(--font-display); font-weight: 400; font-size: 1.1875rem; }
.row:active { background: var(--surface); }
@media (hover: hover) and (pointer: fine) { .row:hover { background: var(--card); border-color: var(--accent); } }

/* People: arched portraits */
.portrait { border-radius: 999px 999px var(--r-lg) var(--r-lg); }
.doctor-body { align-items: center; text-align: center; }
.doctor-name { font-weight: 400; }

/* Contact and closing */
.table { box-shadow: var(--shadow); }
.band h2 { font-weight: 400; }
@endverbatim
