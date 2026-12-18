{{--
    CALM ('clinic'): teal by default (the owner's accent comes over it from ClinicLook), neutral surfaces, soft 24px radii, sans type.
    Pattern for every theme: light tokens in :root, dark tokens emitted twice from one string, then design selectors.
--}}
@php
    $calmDark = <<<'CSS'
--bg: #0b0f0e; --surface: #111716; --card: #171e1d; --ink: #eef3f2; --muted: #9fafab;
--line: rgb(255 255 255 / .1); --rule: rgb(255 255 255 / .2); --tint: color-mix(in srgb, var(--accent) 24%, transparent);
--glass: rgb(11 15 14 / .72); --shadow: 0 1px 2px rgb(0 0 0 / .3), 0 12px 32px rgb(0 0 0 / .28); --scrim: rgb(0 0 0 / .6);
--accent-ink: color-mix(in srgb, var(--accent) 50%, #fff); --on-accent: #fff; --btn-bg: var(--accent); --btn-ink: #fff;
--ok: #3ccf82; --danger: #ff8f85;
--band: color-mix(in srgb, var(--accent) 62%, #000); --on-band: #fff;
CSS;
@endphp
:root {
    --accent: #0f766e;
    --accent-ink: color-mix(in srgb, var(--accent) 88%, #000); --on-accent: #fff; --btn-bg: var(--accent); --btn-ink: #fff;
    --bg: #fbfcfb; --surface: #f0f4f3; --card: #fff; --ink: #0e1514; --muted: #55625f;
    --line: rgb(14 21 20 / .1); --rule: rgb(14 21 20 / .2); --tint: color-mix(in srgb, var(--accent) 9%, transparent);
    --glass: rgb(251 252 251 / .74); --shadow: 0 1px 2px rgb(14 21 20 / .04), 0 12px 32px rgb(14 21 20 / .06); --scrim: rgb(14 21 20 / .42);
    --ok: #17803f; --danger: #b3342a;
    --band: color-mix(in srgb, var(--accent) 88%, #000); --on-band: #fff;
    --font-body: system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Georgian", "BPG Nino Mtavruli", "Helvetica Neue", Arial, sans-serif;
    --font-display: var(--font-body);
    --r-sm: 12px; --r-md: 14px; --r-lg: 20px; --r-xl: 24px; --r-pill: 999px;
    --maxw: 1120px; --gutter: clamp(20px, 4vw, 32px); --nav: 64px; --ease: cubic-bezier(.23, 1, .32, 1);
    color-scheme: light dark;
}
html[data-theme="dark"] { color-scheme: dark; {!! $calmDark !!} }
html[data-theme="light"] { color-scheme: light; }
@media (prefers-color-scheme: dark) { html:not([data-theme]) { {!! $calmDark !!} } }
@media (prefers-contrast: more) { :root { --line: color-mix(in srgb, var(--ink) 45%, transparent); --muted: color-mix(in srgb, var(--ink) 80%, var(--bg)); } }

@verbatim
.nav .btn { min-height: 44px; }

/* Hero: one calm card, the title and promise left, the status card inside it, the facts as a divided row below */
.hero { padding: clamp(20px, 3.5vw, 40px) 0 0; }
.hero-grid { --face-ring: color-mix(in srgb, var(--accent) 8%, var(--surface)); background: color-mix(in srgb, var(--accent) 8%, var(--surface)); border: 1px solid var(--line); border-radius: var(--r-xl); padding: clamp(24px, 5vw, 64px); gap: 32px; }
.eyebrow::before { content: ""; display: inline-block; width: 8px; height: 8px; border-radius: 50%; background: var(--accent); margin-right: 10px; vertical-align: 1px; }
.hero h1 { font-size: clamp(2.75rem, 1.4rem + 5.6vw, 5.5rem); line-height: 1; letter-spacing: -.035em; }
.lead { margin-top: 20px; }
.cta { margin-top: 28px; }
.trust { gap: 0; padding-top: 28px; border-top: 1px solid var(--line); }
.trust span { padding: 0 clamp(16px, 3vw, 40px); border-left: 1px solid var(--line); line-height: 1.2; }
.trust span:first-child { padding-left: 0; border-left: 0; }
.trust span:last-child { padding-right: 0; }
@media (min-width: 900px) {
    .hero-grid { grid-template-columns: minmax(0, 1fr); gap: 40px; align-items: stretch; }
    .hero-copy { align-self: center; }
    }
@media (max-width: 519px) { .trust span { padding: 0 12px; font-size: .9375rem; } }

/* Sections */
#services { background: var(--surface); margin-top: clamp(32px, 5vw, 64px); padding-bottom: clamp(48px, 7vw, 88px); }
#services .group:last-child { margin-bottom: 0; }
#services .list { border-color: transparent; box-shadow: var(--shadow); }
#services .row:active { background: var(--surface); }
.row-title { font-size: 1.0625rem; }
.contact-grid { align-items: start; }
.table { box-shadow: var(--shadow); }
@endverbatim
