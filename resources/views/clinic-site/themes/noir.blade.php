{{--
    NOIR ('clinic-noir'): a barber's price board. A black hero and closing panel in both themes, brass accent, serif
    titles, services as a two-column menu with dotted leaders to the price. The hero's colours are fixed, so it reads
    whatever page colour the owner picks.
--}}
@php
    $noirDark = <<<'CSS'
--bg: #0f0e0c; --surface: #17150f; --card: #1a1813; --ink: #f4efe4; --muted: #b3a996;
--line: rgb(244 239 228 / .14); --rule: rgb(244 239 228 / .42); --tint: color-mix(in srgb, var(--accent) 18%, transparent);
--glass: rgb(15 14 12 / .78); --shadow: none; --scrim: rgb(0 0 0 / .66);
--accent-ink: color-mix(in srgb, var(--accent) 55%, #fff); --ok: #7ccf8a; --danger: #ff9a8f;
CSS;
@endphp
:root {
    --accent: #8a6320;
    --accent-ink: color-mix(in srgb, var(--accent) 82%, #000); --on-accent: #fff; --btn-bg: var(--accent); --btn-ink: #fff;
    --bg: #f6f2ea; --surface: #ede7da; --card: #fdfbf6; --ink: #17140f; --muted: #5c5445;
    --line: rgb(23 20 15 / .14); --rule: rgb(23 20 15 / .4); --tint: color-mix(in srgb, var(--accent) 10%, transparent);
    --glass: rgb(246 242 234 / .8); --shadow: none; --scrim: rgb(23 20 15 / .5);
    --ok: #2f6f3a; --danger: #a52c22;
    --band: #14120e; --on-band: #f4efe4;
    --font-body: system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Georgian", "BPG Nino Mtavruli", "Helvetica Neue", Arial, sans-serif;
    --font-display: Georgia, "Noto Serif Georgian", "Iowan Old Style", "Palatino Linotype", Sylfaen, "Times New Roman", serif;
    --r-sm: 2px; --r-md: 2px; --r-lg: 4px; --r-xl: 4px; --r-pill: 2px;
    --maxw: 1160px; --gutter: clamp(20px, 4vw, 40px); --nav: 68px; --ease: cubic-bezier(.23, 1, .32, 1);
    color-scheme: light dark;
}
html[data-theme="dark"] { color-scheme: dark; {!! $noirDark !!} }
html[data-theme="light"] { color-scheme: light; }
@media (prefers-color-scheme: dark) { html:not([data-theme]) { {!! $noirDark !!} } }
@media (prefers-contrast: more) { :root { --line: color-mix(in srgb, var(--ink) 55%, transparent); --muted: var(--ink); } }

@verbatim
.nav .btn { min-height: 44px; }
.brand { font-weight: 700; font-size: 1.25rem; }

/* Hero: one black panel, centred, inside a thin double frame */
.hero { padding: clamp(12px, 2vw, 24px) 0 0; }
.hero-grid { gap: 0; --face-r: 50%; --face-ring: #14120e; position: relative; background: #14120e; color: #f4efe4; border-radius: var(--r-xl); padding: clamp(48px, 9vw, 128px) clamp(24px, 5vw, 64px); text-align: center; }
.hero-grid::before { content: ""; position: absolute; inset: 10px; border: 1px solid color-mix(in srgb, var(--accent) 70%, #f4efe4); border-radius: var(--r-sm); opacity: .55; pointer-events: none; }
.hero-copy { position: relative; display: flex; flex-direction: column; align-items: center; }
.eyebrow { color: color-mix(in srgb, var(--accent) 45%, #f4efe4); letter-spacing: .08em; }
.hero h1 { font-weight: 400; font-size: clamp(2.75rem, 1.2rem + 7vw, 6.5rem); line-height: 1.02; letter-spacing: -.02em; max-width: 12em; }
.lead { color: #cfc7b6; }
.cta { justify-content: center; }
.hero .btn-quiet { color: #f4efe4; background: transparent; box-shadow: inset 0 0 0 1px rgb(244 239 228 / .55); }
.faces { justify-content: center; }
.hero .book-note { background: rgb(244 239 228 / .08); color: #cfc7b6; }

/* Sections: a centred title between two rules */
.section-title { font-weight: 400; display: flex; align-items: center; gap: 20px; text-align: center; justify-content: center; }
.section-title::before, .section-title::after { content: ""; flex: 1 1 24px; min-width: 24px; height: 1px; background: var(--rule); }
.group-title { text-align: center; color: var(--accent-ink); margin-left: 0; letter-spacing: .1em; }

/* Services: a menu board, two columns, a dotted leader to each price */
.list { display: grid; grid-template-columns: minmax(0, 1fr); column-gap: 56px; background: transparent; border: 0; border-radius: 0; overflow: visible; }
@media (min-width: 900px) { .list { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
.list > li { border-bottom: 1px solid var(--line); }
.list > li + li { border-top: 0; }
.row { padding: 20px 0; align-items: flex-start; }
.row-title { font-family: var(--font-display); font-size: 1.25rem; font-weight: 400; }
.row-main { flex: 1; }
.row-side { align-items: baseline; }
.row-price { font-family: var(--font-display); font-size: 1.25rem; color: var(--accent-ink); }
.chev { display: none; }
.row:active { background: var(--tint); }
@media (hover: hover) and (pointer: fine) { .row:hover { background: transparent; } .row:hover .row-title { color: var(--accent-ink); } }

/* People: square portraits, centred captions */
.portrait { border-radius: var(--r-sm); aspect-ratio: 1; filter: grayscale(.35); }
.doctor-body { align-items: center; text-align: center; }
.doctor-name { font-weight: 400; font-size: 1.5rem; }

/* Contact and closing */
.table { background: var(--card); }
.band { border: 1px solid color-mix(in srgb, var(--band) 70%, var(--on-band)); }
.band h2 { font-weight: 400; }
@endverbatim
