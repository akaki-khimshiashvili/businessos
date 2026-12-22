{{--
    EDITORIAL ('clinic-editorial'): warm paper / ink-brown, serif display type at large sizes, ruled lists with numbers,
    framed portraits, 12-column asymmetry, 4px radii, one restrained accent (oxblood / sand). Ignores the clinic's accent.
--}}
@php
    $editorialDark = <<<'CSS'
--bg: #14110f; --surface: #1d1915; --card: #1a1613; --ink: #f1e9dc; --muted: #ada293;
--line: rgb(241 233 220 / .16); --rule: #f1e9dc; --tint: rgb(231 201 164 / .1);
--glass: rgb(20 17 15 / .8); --shadow: none; --scrim: rgb(0 0 0 / .62);
--accent: #e7c9a4; --accent-ink: #e7c9a4; --on-accent: #14110f; --btn-bg: #f1e9dc; --btn-ink: #14110f;
--ok: #8fbf86; --danger: #ff9a8f;
--band: #14110f; --on-band: #f1e9dc;
CSS;
@endphp
:root {
    --bg: #f5f0e8; --surface: #ece5d8; --card: #faf6ef; --ink: #1c1814; --muted: #5d5347;
    --line: rgb(28 24 20 / .16); --rule: #1c1814; --tint: rgb(124 45 45 / .07);
    --glass: rgb(245 240 232 / .8); --shadow: none; --scrim: rgb(28 24 20 / .45);
    --accent: #7c2d2d; --accent-ink: #7c2d2d; --on-accent: #fff; --btn-bg: #1c1814; --btn-ink: #f5f0e8;
    --ok: #3f6b3a; --danger: #a52c22;
    --band: #f5f0e8; --on-band: #1c1814;
    --font-body: system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Georgian", "BPG Nino Mtavruli", "Helvetica Neue", Arial, sans-serif;
    --font-display: Georgia, "Noto Serif Georgian", "Iowan Old Style", "Palatino Linotype", Sylfaen, "Times New Roman", serif;
    --r-sm: 4px; --r-md: 4px; --r-lg: 4px; --r-xl: 4px; --r-pill: 4px;
    --maxw: 1240px; --gutter: clamp(20px, 4vw, 48px); --nav: 68px; --ease: cubic-bezier(.23, 1, .32, 1);
    color-scheme: light dark;
}
html[data-theme="dark"] { color-scheme: dark; {!! $editorialDark !!} }
html[data-theme="light"] { color-scheme: light; }
@media (prefers-color-scheme: dark) { html:not([data-theme]) { {!! $editorialDark !!} } }
@media (prefers-contrast: more) { :root { --line: color-mix(in srgb, var(--ink) 55%, transparent); --muted: var(--ink); } }

@verbatim
.hero-grid { --face-r: 4px; }
body { font-size: 1.0625rem; }
.brand { font-weight: 400; font-size: 1.375rem; letter-spacing: -.02em; }
.nav-links { letter-spacing: .02em; }
.btn { font-weight: 500; letter-spacing: .02em; border-color: var(--btn-bg); }
.btn-quiet { background: var(--quiet-bg, transparent); color: var(--quiet-ink, var(--ink)); border-color: var(--quiet-ink, var(--ink)); box-shadow: none; }
.nav .btn { min-height: 44px; }
.theme-btn { border-color: var(--ink); }
.text-link { text-decoration: underline; text-underline-offset: 5px; text-decoration-thickness: 1px; }

/* Hero: an oversized headline under a thin rule, the clinic's facts hung off a 12-column grid */
.hero { padding: clamp(32px, 5vw, 72px) 0 clamp(24px, 4vw, 48px); }
.hero-grid { border-top: 1px solid var(--rule); padding-top: 20px; }
.eyebrow { font-size: .8125rem; font-weight: 600; letter-spacing: .16em; text-transform: uppercase; color: var(--accent-ink); margin-bottom: clamp(24px, 4vw, 56px); }
.hero h1 { font-weight: 400; font-size: clamp(3rem, 1rem + 10.5vw, 9rem); line-height: .96; letter-spacing: -.04em; text-wrap: balance; }
.lead { font-family: var(--font-display); font-size: clamp(1.1875rem, 1rem + .8vw, 1.5rem); line-height: 1.5; color: var(--ink); max-width: 28em; }
.cta { margin-top: 32px; }
.status { font-family: var(--font-body); font-size: 1.0625rem; font-weight: 600; font-variant-numeric: lining-nums tabular-nums; }
.trust { border-top: 1px solid var(--rule); padding-top: 16px; gap: 8px 48px; font-family: var(--font-body); font-weight: 500; font-size: 1.0625rem; font-variant-numeric: lining-nums tabular-nums; }
@media (min-width: 900px) {
    .hero-grid { grid-template-columns: repeat(12, minmax(0, 1fr)); grid-template-areas: none; column-gap: 24px; row-gap: 0; align-items: start; }
    .hero-copy { display: contents; }
    .eyebrow { grid-column: 1 / -1; grid-row: 1; }
    .hero h1 { grid-column: 1 / -1; grid-row: 2; }
    .lead { grid-column: 1 / 7; grid-row: 3; margin-top: clamp(32px, 4vw, 56px); }
    .cta { grid-column: 1 / 7; grid-row: 4; align-self: start; }
    .lead { align-self: start; }
    .hero-copy:not(:has(.lead)) .cta { grid-row: 3; margin-top: clamp(32px, 4vw, 56px); }
        .trust { grid-column: 1 / -1; grid-row: 5; margin-top: clamp(40px, 5vw, 72px); }
}

/* Search */
.finder input { background: transparent; border-color: var(--ink); }
.finder input:focus-visible { background: var(--card); }

/* Sections */
.section-title { font-weight: 400; font-size: clamp(2.25rem, 1rem + 5vw, 4.5rem); line-height: 1; letter-spacing: -.035em; padding-top: 20px; border-top: 1px solid var(--rule); margin-bottom: clamp(24px, 4vw, 48px); }
.group-title { font-family: var(--font-body); letter-spacing: .16em; color: var(--accent-ink); margin-left: 0; }
.group { margin-bottom: 48px; }

/* Services: a numbered, ruled list with a dotted leader to each price */
#services { counter-reset: svc; }
.list { background: transparent; border: 0; border-radius: 0; border-bottom: 1px solid var(--line); }
.list > li { counter-increment: svc; }
.list > li + li, .list > li { border-top: 1px solid var(--line); }
.row { display: grid; grid-template-columns: 2.75rem minmax(0, auto) 1fr auto; column-gap: 12px; align-items: baseline; padding: 20px 0; }
.row::before { content: counter(svc, decimal-leading-zero); grid-column: 1; grid-row: 1; font-size: .8125rem; font-weight: 600; letter-spacing: .08em; color: var(--accent-ink); font-variant-numeric: tabular-nums; }
.row::after { content: ""; grid-column: 3; grid-row: 1; align-self: end; border-bottom: 1px dotted var(--muted); margin-bottom: .45em; min-width: 16px; }
.row:not(:has(.row-price))::after { display: none; }
.row-main, .row-side { display: contents; }
.row-title { grid-column: 2; grid-row: 1; font-family: var(--font-display); font-size: clamp(1.25rem, 1.05rem + .8vw, 1.625rem); font-weight: 400; letter-spacing: -.015em; }
.row-text { grid-column: 2 / -1; grid-row: 2; margin-top: 4px; max-width: 40em; }
.row-meta { grid-column: 2 / -1; grid-row: 3; margin-top: 4px; }
.row-price { grid-column: 4; grid-row: 1; font-family: var(--font-body); font-size: 1.0625rem; font-weight: 600; font-variant-numeric: lining-nums tabular-nums; }
.chev { display: none; }
.row:active { background: transparent; }
@media (hover: hover) and (pointer: fine) { .row:hover { background: transparent; } .row:hover .row-title { color: var(--accent-ink); } }
@media (max-width: 519px) { .row::after { display: none; } .row { padding: 18px 0; column-gap: 8px; grid-template-columns: 2rem minmax(0, auto) 1fr auto; } }
@media (min-width: 900px) {
    #services > .wrap { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); column-gap: 24px; align-items: start; }
    #services .section-title { grid-column: 1 / 5; grid-row: 1; }
    #services .group { grid-column: 5 / -1; }
    #services .doctor-filter { grid-column: 5 / -1; grid-row: 1; }
}

/* Doctors: tall portrait cards in a hairline frame, the middle column set lower */
.doctor { border: 1px solid var(--line); padding: 12px; }
.portrait { border-radius: var(--r-sm); background: var(--surface); }
.initial { font-family: var(--font-body); font-weight: 300; }
.doctor-body { margin-top: 16px; padding: 14px 0 0; border-top: 1px solid var(--line); gap: 6px; }
.doctor-name { font-size: 1.5rem; font-weight: 400; letter-spacing: -.02em; }
.doctor-specialty { font-size: .8125rem; letter-spacing: .12em; text-transform: uppercase; }
.row-meta { letter-spacing: .01em; }
@media (min-width: 1040px) { .doctor:nth-child(3n + 2) { margin-top: 56px; } .doctors { align-items: start; } }

/* Contact */
.about { font-family: var(--font-display); font-size: clamp(1.25rem, 1rem + 1vw, 1.625rem); line-height: 1.5; color: var(--ink); max-width: 30em; }
.fact dt { letter-spacing: .16em; }
.table { background: transparent; border: 0; border-top: 1px solid var(--rule); border-radius: 0; }
.table h3 { padding: 16px 0 12px; letter-spacing: .16em; }
.table li { padding: 12px 0; }
.table .status { margin-inline: 0; }
.table li.today { background: transparent; color: var(--accent-ink); }

/* Closing line */
.band { background: transparent; border-top: 1px solid var(--rule); border-radius: 0; text-align: left; padding: clamp(32px, 5vw, 56px) 0 0; display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 24px 48px; }
.band h2 { font-weight: 400; font-size: clamp(2.5rem, 1rem + 6.5vw, 6rem); line-height: .98; letter-spacing: -.04em; }
.band .btn { margin-top: 0; }
@endverbatim
