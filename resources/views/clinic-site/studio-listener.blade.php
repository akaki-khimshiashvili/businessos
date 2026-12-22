{{--
    Preview only (the published page never includes this): lets the clinic Studio change the page without reloading it.
    The editor posts {type: 'clinic-studio', patch: {look?, words?, sections?}} from the same origin; the page answers
    {type: 'clinic-preview-ready'} once loaded and {type: 'clinic-preview-reload'} when it cannot apply a change itself.
    The colour maths mirrors App\Services\Website\ClinicLook (keep them in step); the design's numbers come from
    data-look-defaults (ClinicLook::spec).
--}}
@verbatim
<script>
(function () {
    var root = document.documentElement, body = document.getElementById('site'), spec, words, d = body.dataset;
    try { spec = JSON.parse(d.lookDefaults); words = JSON.parse(d.words); } catch (e) { return; }
    var hasFacts = d.hasFacts === '1', LIMIT = 180;
    var sections = {};
    ['services', 'doctors', 'search', 'hours'].forEach(function (s) { var el = document.querySelector('[data-section="' + s + '"]'); sections[s] = !(el && el.hasAttribute('data-off')); });
    var look = null;

    function rgb(h) { return [parseInt(h.substr(1, 2), 16), parseInt(h.substr(3, 2), 16), parseInt(h.substr(5, 2), 16)]; }
    function lum(h) { var c = rgb(h).map(function (v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }); return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]; }
    function contrast(a, b) { var x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); }
    function mix(a, b, t) { var x = rgb(a), y = rgb(b); return '#' + [0, 1, 2].map(function (i) { return ('0' + Math.round(x[i] * (1 - t) + y[i] * t).toString(16)).slice(-2); }).join(''); }
    function settle(c, toward, against, min, from) {
        for (var s = from || 0; s <= 100; s += 2) {
            var k = mix(c, toward, s / 100);
            if (Math.min.apply(null, against.map(function (o) { return contrast(k, o); })) >= min) { return k; }
        }
        return toward;
    }
    function onAccent(c) { return contrast('#ffffff', c) >= contrast(spec.ink, c) ? '#ffffff' : spec.ink; }
    function readable(c) { var o = onAccent(c); if (contrast(o, c) >= 4.5) { return o; } return contrast('#ffffff', c) >= contrast('#000000', c) ? '#ffffff' : '#000000'; }
    function toward(c) { return lum(c) > 0.179 ? '#000000' : '#ffffff'; }
    function chip(base, c, t) { return settle(mix(base, c, t), base, [toward(base)], 4.5); }

    // The page colours of one mode: the design's own, or the owner's background and text with what is derived from them.
    function paper(l, m) {
        var bg = spec.bg[m], surface = spec.surface[m], card = spec.card[m], hasBg = !!l.background;
        if (!hasBg && !l.text) { return { bg: bg, surface: surface, ink: spec.text[m], tokens: {} }; }
        var tints = spec.tints ? spec.tints[m] : [];
        if (hasBg) {
            bg = m === 0 ? l.background : mix(l.background, '#0b0b0c', 0.88);
            var level = lum(bg);
            if (toward(bg) === '#000000') {
                surface = mix(bg, level > 0.45 ? '#000000' : '#ffffff', level > 0.45 ? 0.04 : 0.06);
                card = mix(bg, '#ffffff', level > 0.45 ? 0.55 : 0.3);
            } else {
                surface = mix(bg, level < 0.05 ? '#ffffff' : '#000000', 0.06);
                card = mix(bg, level < 0.05 ? '#ffffff' : '#000000', level < 0.05 ? 0.05 : 0.04);
            }
            if (spec.kind === 'soft') { tints = ['#ff9a6a', '#3fcf9a', '#4aa3f0'].map(function (h) { return chip(bg, h, m === 0 ? 0.14 : 0.16); }); }
        }
        if (spec.kind === 'soft' && l.accent) { tints = tints.concat([m === 0 ? chip(hasBg ? bg : '#ffffff', l.accent, 0.14) : settle(mix(bg, l.accent, 0.2), '#000000', ['#f3f0fa'], 4.5)]); }
        var against = [bg, surface, card].concat(tints);
        var text = l.text ? (m === 0 ? l.text : mix(l.text, '#ffffff', 0.85)) : spec.text[m];
        var ink = settle(text, toward(bg), against, 4.5);
        var muted = settle(mix(ink, bg, 0.4), ink, against, 4.5);
        var strong = spec.kind === 'editorial' || spec.kind === 'bold';
        var t = {};
        if (hasBg) {
            t['--bg'] = bg; t['--surface'] = surface; t['--card'] = card; t['--glass'] = 'color-mix(in srgb, ' + bg + ' 78%, transparent)';
        }
        t['--ink'] = ink; t['--muted'] = muted;
        t['--line'] = 'color-mix(in srgb, ' + ink + ' ' + spec.line[m] + '%, transparent)';
        t['--rule'] = strong ? ink : 'color-mix(in srgb, ' + ink + ' 20%, transparent)';
        if (hasBg && spec.kind === 'soft') { t['--t2'] = tints[0]; t['--t3'] = tints[1]; t['--t4'] = tints[2]; }
        if (spec.kind === 'bold') { t['--edge'] = ink; }
        if (spec.kind === 'editorial') { t['--btn-bg'] = ink; t['--btn-ink'] = bg; }
        return { bg: bg, surface: surface, ink: ink, tokens: t };
    }

    function accentTokens(a, m, p) {
        var dark = m === 1, on = readable(a);
        var t = { '--accent': a, '--accent-ink': settle(a, toward(p.bg), [p.bg, p.surface], 4.5), '--on-accent': on, '--tint': 'color-mix(in srgb, ' + a + ' ' + spec.tint[m] + '%, transparent)' };
        if (spec.kind === 'editorial') { return t; }
        t['--btn-bg'] = a; t['--btn-ink'] = on;
        if (spec.kind === 'bold') { t['--band'] = a; t['--on-band'] = on; return t; }
        if (spec.kind === 'calm') { t['--band'] = settle(a, '#000000', ['#ffffff'], 4.5, dark ? 38 : 12); t['--on-band'] = '#ffffff'; return t; }
        if (!dark) {
            var wash = chip(p.tokens['--bg'] ? p.bg : '#ffffff', a, 0.14);
            t['--band'] = wash; t['--on-band'] = settle(a, toward(wash), [wash], 4.5, 45); t['--t1'] = wash;
            return t;
        }
        t['--band'] = settle(mix(p.bg, a, 0.22), '#000000', ['#f1edff'], 4.5); t['--on-band'] = '#f1edff';
        t['--t1'] = settle(mix(p.bg, a, 0.2), '#000000', ['#f3f0fa'], 4.5);
        return t;
    }
    function colorTokens(l, m) {
        var p = paper(l, m), t = p.tokens, k, themed = Object.keys(t).length > 0;
        if (l.accent) { var at = accentTokens(l.accent, m, p); for (k in at) { t[k] = at[k]; } }
        if (l.secondary) {
            var quiet = mix(p.bg, l.secondary, Math.max(spec.tint[m], 12) / 100);
            t['--quiet-bg'] = quiet; t['--quiet-ink'] = settle(l.secondary, toward(quiet), [quiet], 4.5);
        }
        if (l.band) { t['--band'] = l.band; t['--on-band'] = readable(l.band); }
        else if (spec.kind === 'editorial' && themed) { t['--band'] = p.bg; t['--on-band'] = p.ink; }
        return t;
    }
    function block(v) { return Object.keys(v).map(function (k) { return k + ':' + v[k] + ';'; }).join(''); }
    function build(l) {
        var r = {}, light = colorTokens(l, 0), dark = colorTokens(l, 1);
        if (l.corners && l.corners !== 'soft') { ['--r-sm', '--r-md', '--r-lg', '--r-xl', '--r-pill'].forEach(function (n, i) { r[n] = spec.radii[l.corners][i] + 'px'; }); }
        if (l.bodyFont || l.headingFont) { r['--font-body'] = spec.stacks[l.bodyFont || spec.bodyFont]; r['--font-display'] = spec.stacks[l.headingFont || spec.headingFont]; }
        if (l.textSize && l.textSize !== 'normal') { r['font-size'] = spec.sizes[l.textSize]; }
        var css = (Object.keys(r).length || Object.keys(light).length) ? ':root{' + block(r) + block(light) + '}' : '';
        if (Object.keys(dark).length) { css += 'html[data-theme="dark"]{' + block(dark) + '}@media (prefers-color-scheme: dark){html:not([data-theme]){' + block(dark) + '}}'; }
        return css;
    }

    // One Google Fonts stylesheet for the web fonts the look uses (none when only system fonts are chosen).
    function applyFonts(l) {
        var families = [];
        [l.headingFont || spec.headingFont, l.bodyFont || spec.bodyFont].forEach(function (id) { var g = spec.google[id]; if (g && families.indexOf(g) < 0) { families.push(g); } });
        var link = document.getElementById('look-fonts');
        if (!families.length) { if (link) { link.parentNode.removeChild(link); } return; }
        var href = spec.fontsUrl + families.join('&family=') + '&display=swap';
        if (!link) {
            [['https://fonts.googleapis.com', false], ['https://fonts.gstatic.com', true]].forEach(function (o) {
                if (!document.querySelector('link[rel="preconnect"][href="' + o[0] + '"]')) { var c = document.createElement('link'); c.rel = 'preconnect'; c.href = o[0]; if (o[1]) { c.crossOrigin = ''; } document.head.appendChild(c); }
            });
            link = document.createElement('link'); link.rel = 'stylesheet'; link.id = 'look-fonts'; document.head.appendChild(link);
        }
        if (link.getAttribute('href') !== href) { link.setAttribute('href', href); }
    }

    function off(el, hide) { if (el) { if (hide) { el.setAttribute('data-off', ''); } else { el.removeAttribute('data-off'); } } }
    function all(sel) { return Array.prototype.slice.call(document.querySelectorAll(sel)); }
    function reload() { if (window.parent !== window) { window.parent.postMessage({ type: 'clinic-preview-reload' }, location.origin); } }

    function applyTheme(mode) {
        var next = mode === 'light' || mode === 'dark' ? mode : (window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
        if (window.clinicTheme) { window.clinicTheme(next); }
        var btn = document.getElementById('themeBtn');
        if (btn) { btn.setAttribute('aria-pressed', next === 'dark' ? 'true' : 'false'); }
    }
    function snippet(text) { var t = text.replace(/\s+/g, ' ').trim(); return t.length > LIMIT ? t.slice(0, LIMIT).replace(/\s+$/, '') + '...' : t; }
    function contact() {
        var visible = !!words.about || hasFacts || (!!document.querySelector('[data-section="hours"]') && sections.hours);
        off(document.getElementById('contact'), !visible);
        all('[data-nav="contact"]').forEach(function (a) { off(a, !visible); });
        var title = document.getElementById('contact-title');
        if (title && title.dataset.tAbout) { title.textContent = words.about ? title.dataset.tAbout : title.dataset.tContact; }
    }
    function applyWords() {
        all('[data-edit="headline"]').forEach(function (el) { el.textContent = words.headline || d.name; });
        all('[data-edit="cta"]').forEach(function (el) { el.textContent = words.ctaLabel || d.bookLabel; });
        var lead = document.querySelector('[data-edit="tagline"]'), intro = words.tagline || d.defaultTagline || (words.about ? snippet(words.about) : '');
        if (lead) { lead.textContent = intro; off(lead, intro === ''); } else if (intro) { reload(); }
        var about = document.querySelector('[data-edit="about"]');
        if (about) { about.textContent = words.about || ''; off(about, !words.about); } else if (words.about) { reload(); }
        contact();
    }
    function applySections() {
        ['services', 'doctors'].forEach(function (s) {
            all('[data-section="' + s + '"], [data-nav="' + s + '"], [data-section-stat="' + s + '"]').forEach(function (el) { off(el, !sections[s]); });
        });
        all('[data-section="search"], [data-section="hours"]').forEach(function (el) { off(el, !sections[el.getAttribute('data-section')]); });
        contact();
    }

    words.name = d.name; words.book = d.bookLabel;
    window.addEventListener('message', function (e) {
        if (e.origin !== location.origin || !e.data || e.data.type !== 'clinic-studio' || !e.data.patch) { return; }
        var p = e.data.patch;
        if (p.look && typeof p.look === 'object') {
            look = p.look;
            var style = document.getElementById('look-override');
            if (style) { style.textContent = build(look); }
            applyFonts(look);
            applyTheme(look.theme);
        }
        if (p.words && typeof p.words === 'object') {
            ['headline', 'tagline', 'about', 'ctaLabel'].forEach(function (k) { if (k in p.words) { words[k] = p.words[k] ? String(p.words[k]) : ''; } });
            applyWords();
        }
        if (p.sections && typeof p.sections === 'object') {
            Object.keys(sections).forEach(function (k) { if (k in p.sections) { sections[k] = !!p.sections[k]; } });
            applySections();
        }
    });
    if (window.parent !== window) { window.parent.postMessage({ type: 'clinic-preview-ready' }, location.origin); }
})();
</script>
@endverbatim
