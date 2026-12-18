{{--
    BOLD ('clinic-bold'): high contrast, giant headline, 2px borders, 8px radii, electric lime used only as a fill with
    black text (never as text on white), lime hover rows, a solid lime status block and closing band. Ignores the clinic's accent.
--}}
@php
    $boldDark = <<<'CSS'
--bg: #000; --surface: #0e0e0f; --card: #000; --ink: #fff; --muted: #b4b4b8;
--line: rgb(255 255 255 / .22); --rule: #fff; --tint: rgb(200 242 58 / .16);
--glass: rgb(0 0 0 / .82); --shadow: none; --scrim: rgb(0 0 0 / .7);
--accent: #c8f23a; --accent-ink: #c8f23a; --on-accent: #0b0b0c; --btn-bg: #c8f23a; --btn-ink: #0b0b0c;
--ok: #4ade80; --danger: #ff8a80; --edge: #fff;
CSS;
@endphp
:root {
    --bg: #fff; --surface: #f2f2ef; --card: #fff; --ink: #0b0b0c; --muted: #4a4a50;
    --line: rgb(11 11 12 / .2); --rule: #0b0b0c; --tint: rgb(200 242 58 / .38);
    --glass: rgb(255 255 255 / .86); --shadow: none; --scrim: rgb(11 11 12 / .55);
    --accent: #c8f23a; --accent-ink: #3d5600; --on-accent: #0b0b0c; --btn-bg: #c8f23a; --btn-ink: #0b0b0c;
    --ok: #17803f; --danger: #c0261b; --edge: #0b0b0c;
    --band: #c8f23a; --on-band: #0b0b0c;
    --font-body: system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Georgian", "BPG Nino Mtavruli", "Helvetica Neue", Arial, sans-serif;
    --font-display: var(--font-body);
    --r-sm: 8px; --r-md: 8px; --r-lg: 8px; --r-xl: 8px; --r-pill: 8px;
    --maxw: 1240px; --gutter: clamp(20px, 4vw, 40px); --nav: 68px; --ease: cubic-bezier(.23, 1, .32, 1);
    color-scheme: light dark;
}
html[data-theme="dark"] { color-scheme: dark; {!! $boldDark !!} --band: #c8f23a; --on-band: #0b0b0c; }
html[data-theme="light"] { color-scheme: light; }
@media (prefers-color-scheme: dark) { html:not([data-theme]) { {!! $boldDark !!} --band: #c8f23a; --on-band: #0b0b0c; } }
@media (prefers-contrast: more) { :root { --line: var(--ink); --muted: var(--ink); } }

@verbatim
.hero-grid { --face-r: 8px; }
body { font-weight: 450; }
.nav { border-bottom: 2px solid var(--edge); }
.brand { font-weight: 800; letter-spacing: -.03em; font-size: 1.25rem; }
.btn { border: 2px solid var(--edge); font-weight: 700; }
.btn-quiet { background: var(--quiet-bg, transparent); color: var(--quiet-ink, var(--ink)); box-shadow: none; }
.nav .btn { min-height: 44px; }
.theme-btn { border: 2px solid var(--edge); }
.text-link { font-weight: 700; color: var(--ink); text-decoration: underline; text-decoration-thickness: 2px; text-underline-offset: 5px; }
.dock { border-top: 2px solid var(--edge); }
.finder input { border: 2px solid var(--edge); background: var(--bg); }
.finder input:focus-visible { outline-offset: 2px; }

/* Booking sheet */
.bk-sheet { border: 2px solid var(--edge); }
.bk-progress i { background: var(--ink); }
.bk-day[aria-pressed="true"], .bk-chip[aria-pressed="true"] { border-color: var(--edge); }

/* Hero: the headline over eight columns, a solid lime status block beside it */
.hero { padding: clamp(28px, 5vw, 64px) 0 clamp(24px, 4vw, 48px); }
.eyebrow { display: inline-block; padding: 4px 12px; background: var(--accent); color: var(--on-accent); border: 2px solid var(--edge); border-radius: var(--r-sm); font-weight: 700; letter-spacing: .04em; margin-bottom: 24px; }
.hero h1 { font-size: clamp(3rem, 1rem + 10vw, 9rem); font-weight: 800; letter-spacing: -.045em; line-height: .94; }
.lead { color: var(--ink); font-weight: 500; max-width: 30em; }
.trust { border-top: 2px solid var(--edge); padding-top: 20px; gap: 12px; }
.trust span { padding: 6px 16px; border: 2px solid var(--edge); border-radius: var(--r-sm); font-weight: 700; }
.status { font-size: 1.125rem; font-weight: 800; }
.status .dot, .status.open .dot { background: var(--on-accent); box-shadow: none; }
@media (min-width: 900px) {
    .hero-grid { grid-template-columns: repeat(12, minmax(0, 1fr)); grid-template-areas: none; column-gap: 24px; row-gap: 0; align-items: start; }
    .hero-copy { display: contents; }
    .eyebrow { grid-column: 1 / -1; grid-row: 1; justify-self: start; }
    .hero h1 { grid-column: 1 / -1; grid-row: 2; }
    .lead { grid-column: 1 / 9; grid-row: 3; margin-top: 32px; }
    .cta { grid-column: 1 / 9; grid-row: 4; }
    .faces { grid-column: 1 / 9; grid-row: 5; }
        .trust { grid-column: 1 / -1; grid-row: 6; margin-top: clamp(32px, 4vw, 56px); }
}

/* Sections */
.section-title { font-weight: 800; font-size: clamp(2.25rem, 1rem + 5vw, 4.75rem); letter-spacing: -.045em; line-height: .98; }
.group-title { color: var(--ink); font-weight: 800; letter-spacing: .08em; }

/* Services: full-width rows that fill lime on hover and press */
.list { border: 2px solid var(--edge); border-radius: var(--r-lg); background: var(--card); }
.list > li + li { border-top: 2px solid var(--edge); }
.row { padding: 24px 20px; }
.row-title { font-size: clamp(1.25rem, 1rem + 1vw, 1.875rem); font-weight: 800; letter-spacing: -.03em; line-height: 1.15; }
.row-text, .row-meta { color: var(--muted); }
.row-price { border: 2px solid var(--edge); border-radius: var(--r-sm); padding: 4px 14px; font-weight: 800; background: var(--bg); color: var(--ink); }
.row:active { background: var(--accent); color: var(--on-accent); }
.row:active .row-text, .row:active .row-meta, .row:active .chev { color: var(--on-accent); }
@media (hover: hover) and (pointer: fine) {
    .row:hover { background: var(--accent); color: var(--on-accent); }
    .row:hover .row-text, .row:hover .row-meta, .row:hover .chev { color: var(--on-accent); opacity: 1; }
    .row:hover .row-price { background: var(--on-accent); color: var(--accent); border-color: var(--on-accent); }
}

/* Doctors: a bordered grid with strong captions */
.doctor { border: 2px solid var(--edge); border-radius: var(--r-lg); overflow: hidden; background: var(--card); }
.portrait { border-radius: 0; border-bottom: 2px solid var(--edge); background: var(--surface); }
.initial { font-weight: 800; color: var(--ink); opacity: .35; }
.doctor-body { padding: 16px 18px 18px; }
.doctor-name { font-size: 1.625rem; font-weight: 800; letter-spacing: -.035em; line-height: 1.1; }
.doctor-specialty { background: var(--accent); color: var(--on-accent); padding: 2px 10px; border-radius: 4px; font-weight: 700; }

/* Contact and closing */
.about { color: var(--ink); font-weight: 500; }
.fact dt { color: var(--ink); font-weight: 800; }
.table { border: 2px solid var(--edge); border-radius: var(--r-lg); background: var(--card); }
.table h3 { color: var(--ink); font-weight: 800; border-bottom: 2px solid var(--edge); padding-bottom: 12px; }
.table li { border-top: 1px solid var(--line); }
.table h3 + ul li:first-child { border-top: 0; }
.table li.today { background: var(--accent); color: var(--on-accent); font-weight: 800; }
.band { text-align: left; border: 2px solid var(--edge); border-radius: var(--r-lg); padding: clamp(32px, 6vw, 80px); }
.band h2 { font-size: clamp(2.5rem, 1rem + 7vw, 7rem); font-weight: 800; letter-spacing: -.045em; line-height: .95; }
.band .btn-light { background: var(--on-band); color: var(--band); border-color: var(--on-band); }
footer { border-top: 2px solid var(--edge); padding-bottom: 0; overflow: hidden; }
.wordmark { margin-top: 32px; font-size: clamp(3rem, 1rem + 13vw, 13rem); font-weight: 800; letter-spacing: -.055em; line-height: .86; white-space: nowrap; color: var(--ink); user-select: none; padding-bottom: 8px; }
@media (max-width: 719px) { footer { padding-bottom: calc(96px + env(safe-area-inset-bottom)); } }
@endverbatim
