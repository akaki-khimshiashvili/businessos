{{--
    The clinic site's shared CSS: reset, layout primitives, buttons, search, section/list/doctor/contact structure, mobile
    dock, reveal. It never hard-codes a colour, radius, font or shadow: every value is a variable the active theme defines.

    THEME CONTRACT. A theme partial (clinic-site/themes/*.blade.php) must define, for BOTH light and dark:
      colours   --accent        brand colour (fills, rules)            --accent-ink  accent usable as TEXT on --bg (>= 4.5:1)
                --on-accent     text on --accent                       --btn-bg / --btn-ink  primary button and selected chip
                --bg --surface --card   page, recessed band, raised card     --ink  body text   --muted  secondary text (>= 4.5:1)
                --line          hairline    --rule  strong rule         --tint  soft accent wash (hover, today)
                --ok            "open now" dot                         --danger  errors (text >= 4.5:1)
                --glass         translucent nav background             --shadow  card shadow   --scrim  sheet backdrop
                --band / --on-band   closing call-to-action background and its text (>= 4.5:1)
      optional  --quiet-bg / --quiet-ink   the second button (.btn-quiet), set only when the owner picks a second colour;
                a theme's .btn-quiet reads them as var(--quiet-bg, <its own>) so it follows the owner when set.
      type is two roles only: --font-display for titles, --font-body for everything else (no other family anywhere).
    and, once (not per mode):
      type      --font-body --font-display
      shape     --r-sm 12 --r-md 14 --r-lg 16 --r-xl 24 --r-pill   --maxw (content width)   --gutter (side padding)   --nav (nav height)   --ease
    Light tokens go in :root; dark tokens are emitted twice (html[data-theme="dark"] and the prefers-color-scheme fallback
    for visitors without JS). See themes/calm.blade.php for the pattern. Anything else a design wants goes in its own
    selectors after the tokens, using only these variables. The booking sheet (booking-css) follows the same variables.
--}}
@verbatim
*, *::before, *::after { box-sizing: border-box; }
html { -webkit-text-size-adjust: 100%; scroll-padding-top: calc(var(--nav) + 72px); background: var(--bg); }
@media (prefers-reduced-motion: no-preference) { html { scroll-behavior: smooth; } }
body { margin: 0; color: var(--ink); background: var(--bg); font: 1.0625rem/1.6 var(--font-body); -webkit-font-smoothing: antialiased; text-rendering: optimizeLegibility; overflow-x: clip; }
a { color: inherit; text-decoration: none; -webkit-tap-highlight-color: transparent; }
h1, h2, h3, p, ul, dl, dd { margin: 0; }
ul { padding: 0; list-style: none; }
[hidden], [data-off] { display: none !important; }
svg { display: block; }
button { font: inherit; }
.wrap { width: min(100% - 2 * var(--gutter), var(--maxw)); margin-inline: auto; }
.sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
.skip { position: fixed; left: 16px; top: 8px; z-index: 50; padding: 12px 18px; border-radius: var(--r-pill); background: var(--ink); color: var(--bg); transform: translateY(-160%); transition: transform 200ms var(--ease); }
.skip:focus-visible { transform: none; }
:focus-visible { outline: 2px solid var(--accent-ink); outline-offset: 3px; border-radius: var(--r-sm); }
html.theme-fade, html.theme-fade *, html.theme-fade *::before, html.theme-fade *::after { transition: background-color 160ms linear, color 160ms linear, border-color 160ms linear !important; }

/* Buttons */
.press { transition: transform 160ms var(--ease), opacity 160ms var(--ease), background-color 160ms var(--ease), color 160ms var(--ease); }
.press:active { transform: scale(.97); }
.btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 44px; padding: 0 24px; border-radius: var(--r-pill); background: var(--btn-bg); color: var(--btn-ink); font-weight: 600; font-size: 1rem; letter-spacing: -.005em; white-space: nowrap; border: 1px solid transparent; cursor: pointer; }
.btn-lg { min-height: 52px; padding: 0 32px; font-size: 1.0625rem; }
/* The second button: an outlined button in the text colour, so it reads on any page colour (never a faint wash). */
.btn-quiet { background: var(--quiet-bg, transparent); color: var(--quiet-ink, var(--ink)); box-shadow: inset 0 0 0 1.5px var(--quiet-ink, color-mix(in srgb, var(--ink) 48%, transparent)); }
@media (hover: hover) and (pointer: fine) { .btn-quiet:hover { background: var(--quiet-bg, var(--tint)); opacity: 1; } }
.btn-light { background: var(--on-band); color: var(--band); }
@media (hover: hover) and (pointer: fine) { .btn:hover { opacity: .88; } .text-link:hover { text-decoration: underline; text-underline-offset: 4px; } }

/* Navigation: the only translucent surface */
.nav { position: sticky; top: 0; z-index: 20; background: var(--glass); -webkit-backdrop-filter: saturate(180%) blur(20px); backdrop-filter: saturate(180%) blur(20px); border-bottom: 1px solid transparent; transition: border-color 200ms var(--ease); }
.nav.scrolled { border-bottom-color: var(--line); }
@media (prefers-reduced-transparency: reduce) { .nav { background: var(--bg); -webkit-backdrop-filter: none; backdrop-filter: none; } }
@media (prefers-contrast: more) { .nav { border-bottom-color: var(--line); } }
.nav .wrap { display: flex; align-items: center; gap: 12px; height: var(--nav); }
.brand { font-family: var(--font-display); font-weight: 700; font-size: 1.125rem; letter-spacing: -.015em; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; margin-right: auto; min-height: 44px; display: inline-flex; align-items: center; }
.nav-links { display: none; gap: 8px; font-size: .9375rem; color: var(--muted); margin-right: 12px; }
.nav-links a { transition: color 160ms var(--ease); min-height: 44px; display: inline-flex; align-items: center; padding: 0 12px; }
@media (hover: hover) and (pointer: fine) { .nav-links a:hover { color: var(--ink); } }
.nav .btn { min-height: 40px; padding: 0 20px; font-size: .9375rem; }
@media (max-width: 479px) { .nav .btn { padding: 0 14px; font-size: .875rem; } .nav .wrap { gap: 8px; } }
@media (min-width: 720px) { .nav-links { display: flex; } }
.theme-btn { display: none; width: 44px; height: 44px; place-items: center; border: 1px solid var(--line); border-radius: var(--r-pill); background: transparent; color: var(--ink); cursor: pointer; flex: none; }
.js .theme-btn { display: grid; }
.menu-btn { display: none; width: 44px; height: 44px; place-items: center; border: 1px solid var(--line); border-radius: var(--r-pill); background: transparent; color: var(--ink); cursor: pointer; flex: none; }
.js .menu-btn { display: grid; }
@media (min-width: 720px) { .js .menu-btn, .menu { display: none !important; } }
@media (max-width: 719px) { .nav .brand { display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; white-space: normal; overflow-wrap: anywhere; line-height: 1.15; font-size: 1rem; min-height: 0; align-self: center; } }
@media (max-width: 719px) { .nav .theme-btn { display: none !important; } .nav .wrap { gap: 8px; } .nav .brand { min-width: 0; flex: 1; margin-right: 0; } .menu-btn, .theme-btn { width: 44px; } }
.menu { position: fixed; inset: 0; z-index: 40; display: flex; flex-direction: column; background: var(--bg); opacity: 0; transform: translateY(-12px); transition: opacity 240ms var(--ease), transform 240ms var(--ease); overscroll-behavior: contain; }
.menu[hidden] { display: none; }
.menu.open { opacity: 1; transform: none; }
.menu-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; height: var(--nav); flex: none; }
.menu-actions { display: flex; gap: 8px; }
.menu-head .brand { min-width: 0; }
.menu-links { display: flex; flex-direction: column; padding-top: 12px; padding-bottom: 32px; overflow-y: auto; flex: 1; min-height: 0; }
.menu-links a { display: flex; align-items: center; min-height: 64px; font-size: 1.75rem; font-weight: 650; letter-spacing: -.01em; border-bottom: 1px solid var(--line); opacity: 0; transform: translateY(8px); transition: opacity 260ms var(--ease), transform 260ms var(--ease); }
.menu.open .menu-links a { opacity: 1; transform: none; }
.menu.open .menu-links a:nth-child(2) { transition-delay: 40ms; }
.menu.open .menu-links a:nth-child(3) { transition-delay: 80ms; }
.menu-links a:focus-visible { outline: 2px solid var(--accent); outline-offset: -2px; }
@media (prefers-reduced-motion: reduce) { .menu, .menu-links a { transition: opacity 120ms linear; transform: none; } }
.theme-btn svg { grid-area: 1 / 1; }
.theme-btn .i-moon { display: none; }
html[data-theme="dark"] .theme-btn .i-sun { display: none; }
html[data-theme="dark"] .theme-btn .i-moon { display: block; }
@media (hover: hover) and (pointer: fine) { .theme-btn:hover { background: var(--tint); } }

/* Hero */
.hero { padding: clamp(40px, 7vw, 96px) 0 clamp(24px, 4vw, 56px); }
.hero-grid { display: grid; gap: 40px; grid-template-areas: "copy" "facts"; }
.hero-copy { grid-area: copy; min-width: 0; }
.trust { grid-area: facts; }
.eyebrow { display: block; font-size: .875rem; font-weight: 600; color: var(--accent-ink); margin-bottom: 20px; overflow-wrap: anywhere; }
.hero h1 { font-family: var(--font-display); font-size: clamp(2.5rem, 1.4rem + 5vw, 4.75rem); line-height: 1.04; letter-spacing: -.03em; font-weight: 700; overflow-wrap: anywhere; text-wrap: balance; }
.lead { margin-top: 24px; max-width: 32em; font-size: clamp(1.0625rem, 1rem + .6vw, 1.3125rem); line-height: 1.55; color: var(--muted); text-wrap: pretty; }
.cta { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 32px; }
.trust { display: flex; flex-wrap: wrap; gap: 8px 40px; padding-top: 24px; border-top: 1px solid var(--line); font-size: 1rem; font-weight: 600; font-variant-numeric: tabular-nums; }
.status { display: inline-flex; align-items: center; gap: 10px; font-weight: 600; margin-bottom: 16px; }
.dot { width: 8px; height: 8px; border-radius: 50%; background: var(--muted); flex: none; }
.status.open .dot { background: var(--ok); box-shadow: 0 0 0 4px color-mix(in srgb, var(--ok) 22%, transparent); }
@media (min-width: 900px) {
    .hero-grid { grid-template-columns: minmax(0, 1fr); grid-template-areas: "copy" "facts"; gap: 56px; }
}

/* Doctors' real photos in the hero (built by the page script, only when photos exist) */
.faces { display: flex; align-items: center; margin-top: 28px; padding-left: 14px; }
.face { position: relative; flex: none; width: 52px; height: 52px; margin-left: -14px; border-radius: var(--face-r, 50%); border: 3px solid var(--face-ring, var(--bg)); background: var(--surface); }
.face img { width: 100%; height: 100%; object-fit: cover; border-radius: calc(var(--face-r, 50%) - 3px); }
.face-name { position: absolute; left: 50%; bottom: calc(100% + 8px); z-index: 2; transform: translateX(-50%); padding: 4px 10px; border-radius: var(--r-sm); background: var(--ink); color: var(--bg); font-size: .8125rem; font-weight: 600; white-space: nowrap; opacity: 0; pointer-events: none; transition: opacity 160ms var(--ease); }
.face:focus-visible .face-name { opacity: 1; }
@media (hover: hover) and (pointer: fine) { .face:hover .face-name { opacity: 1; } }

/* Search */
.finder { position: sticky; top: var(--nav); z-index: 15; padding: 12px 0; background: var(--bg); }
.finder-box { position: relative; max-width: 640px; }
.finder-icon { position: absolute; left: 16px; top: 50%; margin-top: -9px; color: var(--muted); pointer-events: none; }
.finder input { width: 100%; height: 48px; padding: 0 48px 0 46px; border: 1px solid var(--line); border-radius: var(--r-md); background: var(--surface); color: var(--ink); font: inherit; font-size: 1rem; -webkit-appearance: none; appearance: none; transition: background-color 160ms var(--ease), border-color 160ms var(--ease); }
.finder input::placeholder { color: var(--muted); opacity: 1; }
.finder input:focus-visible { outline: 2px solid var(--accent-ink); outline-offset: 0; background: var(--bg); }
.finder input::-webkit-search-cancel-button { display: none; }
.finder-clear { position: absolute; right: 2px; top: 50%; width: 44px; height: 44px; margin-top: -22px; display: grid; place-items: center; border: 0; border-radius: 50%; background: transparent; color: var(--muted); cursor: pointer; }
.finder-count { min-height: 1.3em; margin-top: 6px; font-size: .875rem; color: var(--muted); }
.finder { display: none; }
.js .finder { display: block; }
.empty { padding: 56px 0 24px; text-align: center; color: var(--muted); }
.empty h2 { font-family: var(--font-display); font-size: 1.5rem; letter-spacing: -.015em; color: var(--ink); margin-bottom: 8px; }
.empty .btn { margin-top: 24px; }

/* Sections */
.section { padding: clamp(56px, 8vw, 96px) 0 0; }
.section-title { font-family: var(--font-display); font-size: clamp(1.875rem, 1.2rem + 2.6vw, 3rem); line-height: 1.08; letter-spacing: -.025em; font-weight: 700; margin-bottom: 32px; text-wrap: balance; }
.group { margin-bottom: 40px; }
.group-title { font-size: .8125rem; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: var(--muted); margin: 0 0 12px 4px; }
.list { background: var(--card); border: 1px solid var(--line); border-radius: var(--r-lg); overflow: hidden; }
.list > li + li { border-top: 1px solid var(--line); }
.row { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 18px 24px; min-height: 72px; transition: background-color 120ms linear; }
.row:active { background: var(--tint); }
.row-main { min-width: 0; display: flex; flex-direction: column; gap: 2px; }
.row-title { font-weight: 600; letter-spacing: -.01em; overflow-wrap: anywhere; }
.row-text { color: var(--muted); font-size: .9375rem; line-height: 1.5; overflow-wrap: anywhere; }
.row-meta { display: flex; flex-wrap: wrap; gap: 2px 14px; font-size: .875rem; color: var(--muted); }
.row-meta:empty { display: none; }
.row-side { display: flex; align-items: center; gap: 12px; flex: none; color: var(--muted); }
.row-price { color: var(--ink); font-weight: 600; font-variant-numeric: tabular-nums; white-space: nowrap; }
.chev { opacity: .5; transition: transform 200ms var(--ease); }
@media (hover: hover) and (pointer: fine) { .row:hover { background: var(--tint); } .row:hover .chev { transform: translateX(3px); } }
@media (max-width: 519px) { .chev { display: none; } .row { padding: 16px; } }

/* Doctors */
.doctors { display: flex; gap: 16px; overflow-x: auto; scroll-snap-type: x mandatory; padding: 4px var(--gutter) 12px; scroll-padding-inline: var(--gutter); scrollbar-width: none; overscroll-behavior-x: contain; }
.doctors::-webkit-scrollbar { display: none; }
.doctor { flex: 0 0 76%; scroll-snap-align: start; display: flex; flex-direction: column; min-width: 0; }
.portrait { aspect-ratio: 4 / 5; border-radius: var(--r-xl); overflow: hidden; background: color-mix(in srgb, var(--accent) 14%, var(--surface)); display: grid; place-items: center; }
.portrait img { width: 100%; height: 100%; object-fit: cover; display: block; }
.initial { font-family: var(--font-display); font-size: 5rem; font-weight: 700; letter-spacing: -.04em; color: var(--accent-ink); opacity: .7; }
.doctor-body { padding: 16px 4px 0; display: flex; flex-direction: column; gap: 4px; flex: 1; align-items: flex-start; }
.doctor-name { font-family: var(--font-display); font-size: 1.25rem; letter-spacing: -.015em; font-weight: 650; overflow-wrap: anywhere; }
.doctor-specialty { color: var(--accent-ink); font-weight: 600; font-size: .9375rem; }
.doctor-bio { color: var(--muted); font-size: .9375rem; line-height: 1.55; display: -webkit-box; -webkit-line-clamp: 3; line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; margin-top: 6px; }
.text-link { margin-top: auto; padding-top: 8px; min-height: 44px; display: inline-flex; align-items: center; font-weight: 600; color: var(--accent-ink); }
.text-link::after { content: " \2192"; white-space: pre; }
@media (min-width: 720px) {
    .doctors { display: grid; grid-template-columns: repeat(2, 1fr); gap: 40px 24px; overflow: visible; padding: 0; width: min(100% - 2 * var(--gutter), var(--maxw)); margin-inline: auto; }
    .doctor { flex: none; }
}
@media (min-width: 1040px) { .doctors { grid-template-columns: repeat(3, 1fr); } }
.wrap-rail { width: 100%; }
#doctors { padding-bottom: clamp(24px, 4vw, 48px); }

/* About + contact */
.contact-grid { display: grid; gap: 40px; }
.about { white-space: pre-line; font-size: 1.125rem; line-height: 1.65; color: var(--muted); max-width: 34em; text-wrap: pretty; }
.facts { display: grid; gap: 20px; margin-top: 32px; }
.fact dt { font-size: .8125rem; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: var(--muted); margin-bottom: 4px; }
.fact dd { overflow-wrap: anywhere; }
.fact a { color: var(--accent-ink); font-weight: 600; display: inline-block; min-height: 24px; }
.table { background: var(--card); border: 1px solid var(--line); border-radius: var(--r-lg); overflow: hidden; align-self: start; }
.table h3 { font-size: .8125rem; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: var(--muted); padding: 20px 24px 8px; }
.table li { display: flex; justify-content: space-between; gap: 16px; padding: 12px 24px; border-top: 1px solid var(--line); font-variant-numeric: tabular-nums; }
.table li.today { font-weight: 650; background: var(--tint); }
.table .status { margin: 6px 24px 16px; }
@media (min-width: 900px) { .contact-grid { grid-template-columns: 1.1fr .9fr; gap: 72px; } }
.band { margin: clamp(56px, 8vw, 96px) 0 0; padding: clamp(40px, 6vw, 72px) 24px; border-radius: var(--r-xl); text-align: center; color: var(--on-band); background: var(--band); }
.band h2 { font-family: var(--font-display); font-size: clamp(1.875rem, 1.2rem + 2.6vw, 3rem); line-height: 1.08; letter-spacing: -.025em; font-weight: 700; text-wrap: balance; }
.band .btn { margin-top: 32px; }
footer { margin-top: clamp(56px, 8vw, 96px); padding: 28px 0 40px; border-top: 1px solid var(--line); color: var(--muted); font-size: .875rem; }
footer .wrap { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 8px; }

/* Mobile Book bar */
.dock { display: none; }
@media (max-width: 719px) {
    footer { padding-bottom: calc(96px + env(safe-area-inset-bottom)); }
    .dock { display: block; position: fixed; left: 0; right: 0; bottom: 0; z-index: 30; padding: 12px var(--gutter) calc(12px + env(safe-area-inset-bottom)); background: var(--bg); border-top: 1px solid var(--line); transform: translateY(100%); visibility: hidden; transition: transform 280ms cubic-bezier(.32, .72, 0, 1), visibility 0s linear 280ms; }
    .dock.show { transform: none; visibility: visible; transition-delay: 0s; }
    .dock .btn { width: 100%; }
}

/* One light reveal, only with JS, so the page is complete without it */
@media (prefers-reduced-motion: no-preference) {
    .js .reveal { opacity: 0; transform: translateY(8px); transition: opacity 420ms var(--ease), transform 420ms var(--ease); transition-delay: var(--d, 0ms); }
    .js .reveal.in { opacity: 1; transform: none; }
}
@media (prefers-reduced-motion: reduce) {
    .press:active { transform: none; }
    .dock, .chev, .skip, .nav { transition: none; }
}
@endverbatim
.doctor-filter { display: flex; gap: 8px; overflow-x: auto; margin: 0 0 24px; padding-bottom: 2px; scrollbar-width: none; }
.doctor-filter::-webkit-scrollbar { display: none; }
.doctor-filter .chip { flex: none; min-height: 44px; padding: 0 18px; border: 1px solid var(--line); border-radius: var(--r-pill); background: transparent; color: var(--ink); font: inherit; font-size: .9375rem; font-weight: 600; cursor: pointer; transition: background-color 160ms var(--ease), color 160ms var(--ease); }
.doctor-filter .chip[aria-pressed="true"] { background: var(--btn-bg); color: var(--btn-ink); border-color: transparent; }

/* Booking switched off (or nothing to book yet): no Book buttons; the phone stays. */
.no-book .btn[data-book], .no-book .text-link[data-book], .no-book #band, .no-book .dock { display: none !important; }
.call-btn { display: none; }
.no-book .call-btn { display: inline-flex; }
.book-note { margin: 12px 0 0; padding: 10px 14px; border-radius: 12px; background: var(--tint); color: var(--muted); font-size: .875rem; line-height: 1.45; }
#q { text-overflow: ellipsis; }
