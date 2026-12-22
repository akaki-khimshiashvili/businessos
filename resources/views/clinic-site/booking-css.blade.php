{{-- The booking sheet's styles (included in clinic-site's <style>). The sheet itself is built by booking-js. --}}
@verbatim
/* Booking sheet */
html.bk-lock { overflow: hidden; }
.bk { position: fixed; inset: 0; z-index: 100; }
.bk[hidden] { display: none; }
.bk-dim { position: absolute; inset: 0; background: var(--scrim); opacity: 0; transition: opacity 280ms var(--ease); }
.bk.open .bk-dim { opacity: 1; }
.bk-sheet { position: fixed; left: 0; right: 0; bottom: 0; height: min(90vh, 760px); height: min(90dvh, 760px); display: flex; flex-direction: column; background: var(--bg); color: var(--ink); border-radius: var(--r-xl) var(--r-xl) 0 0; border: 1px solid var(--line); border-bottom: 0; box-shadow: 0 -8px 40px rgb(0 0 0 / .16); transform: translateY(100%); transition: transform 320ms cubic-bezier(.32, .72, 0, 1); outline: none; overflow: hidden; touch-action: manipulation; }
.bk.open .bk-sheet { transform: none; }
.bk-head { flex: none; touch-action: none; user-select: none; -webkit-user-select: none; }
.bk-grab { width: 36px; height: 5px; border-radius: 3px; background: var(--line); margin: 8px auto 0; background: color-mix(in srgb, var(--ink) 22%, transparent); }
.bk-bar { display: grid; grid-template-columns: 44px 1fr 44px; align-items: center; padding: 4px 8px 0; min-height: 52px; }
.bk-title { font-family: var(--font-display); font-size: 1.0625rem; font-weight: 650; letter-spacing: -.01em; text-align: center; outline: none; }
.bk-icon { width: 44px; height: 44px; display: grid; place-items: center; border: 0; border-radius: 50%; background: transparent; color: var(--ink); cursor: pointer; }
.bk-icon.off { visibility: hidden; pointer-events: none; }
.bk-progress { height: 3px; margin: 4px 20px 0; border-radius: 2px; background: var(--line); overflow: hidden; }
.bk-progress i { display: block; height: 100%; width: 100%; background: var(--btn-bg); transform-origin: left; transform: scaleX(.2); transition: transform 300ms var(--ease); border-radius: 2px; }
.bk-body { flex: 1; overflow-y: auto; overscroll-behavior: contain; padding: 12px 20px 24px; -webkit-overflow-scrolling: touch; }
.bk-step { animation: bkIn 260ms var(--ease) both; }
@keyframes bkIn { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: none; } }
.bk-foot { flex: none; padding: 12px 20px calc(12px + env(safe-area-inset-bottom)); border-top: 1px solid var(--line); background: var(--bg); }
.bk-foot[hidden] { display: none; }
.bk-foot .btn { width: 100%; }
.bk button { font: inherit; -webkit-tap-highlight-color: transparent; }
.bk button:not(.btn) { color: inherit; }
.bk .btn:disabled { opacity: .55; cursor: default; }

.bk-search { position: relative; margin-bottom: 16px; }
.bk-search svg { position: absolute; left: 14px; top: 50%; margin-top: -8px; color: var(--muted); pointer-events: none; }
.bk-input, .bk-search input { width: 100%; height: 48px; padding: 0 16px; border: 1px solid var(--line); border-radius: var(--r-md); background: var(--surface); color: var(--ink); font: inherit; font-size: 1rem; -webkit-appearance: none; appearance: none; }
.bk-search input { padding-left: 42px; }
.bk-input:focus-visible, .bk-search input:focus-visible { outline: 2px solid var(--accent-ink); outline-offset: 0; background: var(--bg); }
textarea.bk-input { height: auto; min-height: 88px; padding: 12px 16px; resize: vertical; line-height: 1.45; }
.bk-input[aria-invalid="true"] { border-color: var(--danger); }

.bk-group { margin-bottom: 20px; }
.bk-group h3 { font-size: .8125rem; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: var(--muted); margin: 0 0 8px 12px; }
.bk-list { background: var(--card); border: 1px solid var(--line); border-radius: var(--r-lg); overflow: hidden; }
.bk-list li + li { border-top: 1px solid var(--line); }
.bk-row { display: flex; width: 100%; align-items: center; gap: 12px; text-align: left; padding: 14px 16px; min-height: 60px; border: 0; background: transparent; cursor: pointer; transition: background-color 120ms linear; }
.bk-row:active { background: var(--tint); }
.bk-row-main { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 1px; }
.bk-row-title { font-weight: 600; overflow-wrap: anywhere; }
.bk-row-sub { font-size: .875rem; color: var(--muted); }
.bk-row-price { font-weight: 600; font-variant-numeric: tabular-nums; white-space: nowrap; }
.bk-was { opacity: .6; font-weight: 500; margin-right: 6px; }
.bk-avatar { flex: none; width: 44px; height: 44px; border-radius: 50%; overflow: hidden; display: grid; place-items: center; font-weight: 700; color: var(--accent-ink); background: color-mix(in srgb, var(--accent) 30%, var(--surface)); }
.bk-avatar img { width: 100%; height: 100%; object-fit: cover; }
/* The sheet follows the page's two fonts (titles var(--font-display), everything else var(--font-body)), with lining figures */
.bk-sheet, .bk-sheet button, .bk-sheet input, .bk-sheet textarea { font-family: var(--font-body); font-variant-numeric: lining-nums tabular-nums; }
.bk-pick { display: grid; gap: 2px; margin: 0 0 20px; padding-bottom: 16px; border-bottom: 1px solid var(--line); }
.bk-pick b { font-size: 1.0625rem; font-weight: 650; line-height: 1.3; overflow-wrap: anywhere; color: var(--ink); }
.bk-pick span { font-size: .9375rem; color: var(--muted); }
.bk-days { position: relative; display: flex; gap: 8px; overflow-x: auto; scroll-snap-type: x proximity; scroll-padding-inline: 20px; padding: 6px 20px 12px; margin: -4px -20px 4px; scrollbar-width: none; }
.bk-days::-webkit-scrollbar { display: none; }
.bk-dayhead { display: flex; align-items: center; justify-content: space-between; gap: 12px; min-height: 36px; margin-bottom: 8px; }
.bk-month { font-size: .9375rem; font-weight: 650; color: var(--ink); }
.bk-navs { display: flex; gap: 8px; }
.bk-nav { width: 36px; height: 36px; display: grid; place-items: center; padding: 0; border-radius: 50%; border: 1px solid var(--line); background: var(--surface); color: var(--ink); cursor: pointer; transition: transform .16s cubic-bezier(.23,1,.32,1), background-color .16s ease, opacity .16s ease; }
.bk-nav:active:not(:disabled) { transform: scale(.94); }
.bk-nav:disabled { opacity: .35; cursor: default; }
.bk-nav:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
@media (hover: hover) and (pointer: fine) { .bk-nav:hover:not(:disabled) { background: color-mix(in srgb, var(--accent) 10%, var(--surface)); } }
@media (hover: none) { .bk-navs { display: none; } }
.bk-day { flex: none; scroll-snap-align: start; width: 58px; min-height: 68px; padding: 10px 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 4px; border: 1.5px solid color-mix(in srgb, var(--ink) 24%, transparent); border-radius: var(--r-md); background: var(--card); color: var(--ink); cursor: pointer; transition: transform 160ms var(--ease), background-color 120ms linear, border-color 120ms linear; }
.bk-day:active { transform: scale(.97); }
.bk-day small { font-size: .75rem; line-height: 1; font-weight: 500; color: var(--muted); text-transform: uppercase; }
.bk-day b { font-size: 1.25rem; line-height: 1; font-weight: 650; color: var(--ink); }
.bk-day[aria-pressed="true"] { background: var(--btn-bg); border-color: var(--btn-bg); color: var(--btn-ink); box-shadow: 0 0 0 2px var(--bg), 0 0 0 4px var(--btn-bg); }
.bk-day[aria-pressed="true"] small, .bk-day[aria-pressed="true"] b { color: var(--btn-ink); opacity: 1; }
.bk-day:disabled { background: transparent; border-style: dashed; border-color: color-mix(in srgb, var(--ink) 20%, transparent); cursor: default; }
.bk-day:disabled b, .bk-day:disabled small { color: var(--muted); opacity: 1; }
.bk-day:disabled b { text-decoration: line-through; text-decoration-thickness: 1px; }
.bk-day:focus-visible, .bk-chip:focus-visible, .bk-icon:focus-visible { outline: 2px solid var(--accent-ink); outline-offset: 2px; }
.bk-times { display: grid; gap: 20px; margin-top: 12px; }
.bk-date { font-size: 1rem; font-weight: 650; line-height: 1.3; color: var(--ink); }
.bk-part { display: grid; gap: 10px; }
.bk-part h4 { font-size: .875rem; font-weight: 600; color: var(--muted); }
.bk-chips { display: grid; grid-template-columns: repeat(auto-fill, minmax(84px, 1fr)); gap: 10px; }
.bk-chip { min-height: 48px; padding: 0 8px; border: 1.5px solid color-mix(in srgb, var(--ink) 24%, transparent); border-radius: var(--r-md); background: var(--card); color: var(--ink); font-size: 1rem; font-weight: 600; cursor: pointer; transition: transform 160ms var(--ease), background-color 120ms linear, border-color 120ms linear; }
.bk-chip:active { transform: scale(.97); }
.bk-chip[aria-pressed="true"] { background: var(--btn-bg); border-color: var(--btn-bg); color: var(--btn-ink); box-shadow: 0 0 0 2px var(--bg), 0 0 0 4px var(--btn-bg); }
@media (hover: hover) and (pointer: fine) { .bk-day:not(:disabled):not([aria-pressed="true"]):hover, .bk-chip:not([aria-pressed="true"]):hover { background: var(--tint); border-color: color-mix(in srgb, var(--ink) 28%, var(--line)); } }
@media (prefers-reduced-motion: reduce) { .bk-day, .bk-chip { transition: background-color 120ms linear, border-color 120ms linear; } .bk-day:active, .bk-chip:active { transform: none; } }
.bk-note { font-size: .875rem; color: var(--muted); margin-top: 14px; }
.bk-empty { padding: 28px 8px; text-align: center; color: var(--muted); }
.bk-skel { background: var(--surface); border-radius: var(--r-sm); animation: bkPulse 1.1s ease-in-out infinite alternate; }
@keyframes bkPulse { from { opacity: .45; } to { opacity: 1; } }

.bk-ticket { padding: 14px 16px; border-radius: var(--r-lg); background: var(--tint); margin-bottom: 18px; display: grid; gap: 2px; }
.bk-ticket b { font-weight: 650; overflow-wrap: anywhere; }
.bk-ticket span { color: var(--muted); font-size: .9375rem; font-variant-numeric: tabular-nums; }
.bk-field { display: grid; gap: 6px; margin-bottom: 14px; }
.bk-field label { font-size: .875rem; font-weight: 600; }
.bk-fe { color: var(--danger); font-size: .875rem; min-height: 0; }
.bk-fe:empty { display: none; }
.bk-captcha { min-height: 65px; margin: 0 0 14px; }
.bk-captcha .btn { min-height: 44px; margin-top: 8px; }
.bk-hp { position: absolute; left: -9999px; width: 1px; height: 1px; overflow: hidden; }
.bk-consent { display: flex; gap: 12px; align-items: flex-start; font-size: .9375rem; line-height: 1.45; margin: 4px 0 14px; }
.bk-consent input { flex: none; width: 22px; height: 22px; margin: 1px 0 0; accent-color: var(--accent); }
.bk-consent a { color: var(--accent-ink); font-weight: 600; text-decoration: underline; text-underline-offset: 3px; }
.bk-banner { padding: 12px 14px; border-radius: var(--r-sm); margin-bottom: 14px; font-size: .9375rem; background: color-mix(in srgb, var(--danger) 12%, var(--bg)); color: var(--ink); border: 1px solid color-mix(in srgb, var(--danger) 40%, transparent); }
.bk-banner[hidden] { display: none; }
.bk-banner a { font-weight: 600; text-decoration: underline; }
.bk-spin { width: 18px; height: 18px; border-radius: 50%; border: 2px solid color-mix(in srgb, currentColor 35%, transparent); border-top-color: currentColor; animation: bkSpin .7s linear infinite; }
@keyframes bkSpin { to { transform: rotate(360deg); } }

.bk-done { text-align: center; padding: 12px 0 0; }
.bk-check { width: 72px; height: 72px; margin: 8px auto 18px; }
.bk-check circle { fill: color-mix(in srgb, var(--accent) 14%, transparent); }
.bk-check path { fill: none; stroke: var(--accent-ink); stroke-width: 4; stroke-linecap: round; stroke-linejoin: round; stroke-dasharray: 40; stroke-dashoffset: 40; animation: bkDraw 420ms 150ms var(--ease) forwards; }
@keyframes bkDraw { to { stroke-dashoffset: 0; } }
.bk-done h3 { font-family: var(--font-display); font-size: 1.5rem; letter-spacing: -.02em; margin-bottom: 6px; }
.bk-done p { color: var(--muted); }
.bk-done .bk-ticket { text-align: left; margin: 20px 0 16px; }
.bk-actions { display: grid; gap: 10px; }
.bk-actions .btn { width: 100%; }

@media (min-width: 720px) {
    .bk-sheet { inset: 0; margin: auto; width: 520px; height: min(680px, 88vh); border-radius: var(--r-xl); border-bottom: 1px solid var(--line); transform: scale(.96); opacity: 0; transition: transform 180ms ease-out, opacity 180ms ease-out; box-shadow: 0 24px 80px rgb(0 0 0 / .25); }
    .bk.open .bk-sheet { transform: none; opacity: 1; }
    .bk-dim { transition-duration: 180ms; }
    .bk-grab { display: none; }
    .bk-bar { padding-top: 12px; }
    .bk-foot { padding-bottom: 14px; }
}
@media (hover: hover) and (pointer: fine) {
    .bk-row:hover { background: var(--tint); }
    .bk-chip:hover:not([aria-pressed="true"]), .bk-day:hover:not(:disabled):not([aria-pressed="true"]) { border-color: var(--accent); }
    .bk-icon:hover { background: var(--tint); }
}
.bk-icon, .bk-day, .bk-chip, .bk-icon:active, .bk-day:active:not(:disabled), .bk-chip:active, @media (prefers-reduced-motion: reduce) {
    .bk-sheet { transform: none; opacity: 0; transition: opacity 160ms linear; }
    .bk.open .bk-sheet { opacity: 1; }
    .bk-step { animation: bkFade 160ms linear both; }
    @keyframes bkFade { from { opacity: 0; } to { opacity: 1; } }
    .bk-progress i { transition: none; }
    .bk-check path { animation: none; stroke-dashoffset: 0; }
    .bk-skel { animation: none; }
    .bk-icon:active, .bk-day:active, .bk-chip:active, }
@endverbatim
