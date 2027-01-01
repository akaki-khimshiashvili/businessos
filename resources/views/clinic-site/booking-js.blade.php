{{-- The booking sheet's script (included inside clinic-site's script, after the search: it reuses key(), d and reduce). --}}
@verbatim
/* Booking sheet: books on the clinic's own server (data-book-api); without it, the Book links keep leading to the booking page. */
(function () {
    var API = d.bookApi;
    if (!API || !window.fetch) { return; }
    var T = {};
    try { T = JSON.parse(d.i18n); } catch (e) {}
    var locale = d.locale || 'en';
    function t(k, v) { var s = T[k] || k; if (v) { for (var n in v) { s = s.split(':' + n).join(v[n]); } } return s; }
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function same(a, b) { return String(a) === String(b); }

    var root, sheet, head, titleEl, backBtn, bodyEl, footEl, progressEl;
    var cfg = null, cfgAt = 0, cfgPromise = null, S = null, opener = null, openHref = '', drag = null, closing = null;
    var ICON_BACK = '<svg width="10" height="18" viewBox="0 0 10 18" aria-hidden="true"><path d="M9 1L1 9l8 8" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    var ICON_X = '<svg width="16" height="16" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"/></svg>';
    var ICON_SEARCH = '<svg width="16" height="16" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7" fill="none" stroke="currentColor" stroke-width="2"/><path d="M20 20l-3.5-3.5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>';

    function mobile() { return window.matchMedia('(max-width: 719px)').matches; }

    /* Data helpers */
    function offersOf(s) { return s.offers || []; }
    function findService(id) { return cfg.services.filter(function (s) { return same(s.id, id); })[0] || null; }
    function findDoctor(id) { return cfg.doctors.filter(function (x) { return same(x.id, id); })[0] || null; }
    function doctorsFor(s) { var ids = offersOf(s).map(function (o) { return String(o.doctorId); }); return cfg.doctors.filter(function (x) { return ids.indexOf(String(x.id)) > -1; }); }
    function scoped(s, doc) { var os = offersOf(s); return doc == null ? os : os.filter(function (o) { return same(o.doctorId, doc); }); }
    function priceOf(s, doc) {
        var os = scoped(s, doc), ps = os.map(function (o) { return o.price; }).filter(function (p) { return p != null; });
        if (!ps.length) { return s.price == null ? null : { amount: s.price, from: !!s.priceFrom, was: s.wasPrice || null }; }
        var min = Math.min.apply(null, ps);
        var was = os.filter(function (o) { return o.price === min && o.wasPrice; }).map(function (o) { return o.wasPrice; });
        return { amount: min, was: was.length ? Math.min.apply(null, was) : null, from: os.some(function (o) { return o.priceFrom; }) || ps.some(function (p) { return p !== min; }) || (doc == null && !!s.priceFrom) };
    }
    function minutesOf(s, doc) {
        var m = scoped(s, doc).map(function (o) { return o.durationMinutes; }).filter(Boolean);
        return m.length ? Math.min.apply(null, m) : s.durationMinutes;
    }
    function money(minor) {
        var a = minor / 100, cur = cfg.clinic.currency, n = a.toLocaleString(locale, { minimumFractionDigits: a % 1 ? 2 : 0, maximumFractionDigits: 2 });
        if (cur === 'GEL') { return n + ' \u20BE'; }
        try { return new Intl.NumberFormat(locale, { style: 'currency', currency: cur, minimumFractionDigits: a % 1 ? 2 : 0 }).format(a); } catch (e) { return n + ' ' + cur; }
    }
    function priceText(p) { return p ? (p.amount === 0 ? t('Free') : p.from ? t('from :amount', { amount: money(p.amount) }) : money(p.amount)) : ''; }
    function priceHtml(p) { return (p && p.was ? '<s class="bk-was">' + esc(money(p.was)) + '</s> ' : '') + esc(priceText(p)); }
    function includesText(s) { return s.includes && s.includes.length ? t('Includes: :services', { services: s.includes.join(', ') }) : ''; }
    function dur(m) { if (m < 60) { return m + ' ' + t('min'); } var h = Math.floor(m / 60), r = m % 60; return r ? t(':hours h :minutes min', { hours: h, minutes: r }) : t(':hours h', { hours: h }); }
    function parse(day) { var a = day.split('-'); return new Date(Date.UTC(+a[0], a[1] - 1, +a[2])); }
    function addDays(day, n) { var x = parse(day); x.setUTCDate(x.getUTCDate() + n); return x.toISOString().slice(0, 10); }
    /* Georgian names are built in: some browsers answer a "ka" date in English. */
    var KA = {
        day: ['\u10D9\u10D5\u10D8\u10E0\u10D0', '\u10DD\u10E0\u10E8\u10D0\u10D1\u10D0\u10D7\u10D8', '\u10E1\u10D0\u10DB\u10E8\u10D0\u10D1\u10D0\u10D7\u10D8', '\u10DD\u10D7\u10EE\u10E8\u10D0\u10D1\u10D0\u10D7\u10D8', '\u10EE\u10E3\u10D7\u10E8\u10D0\u10D1\u10D0\u10D7\u10D8', '\u10DE\u10D0\u10E0\u10D0\u10E1\u10D9\u10D4\u10D5\u10D8', '\u10E8\u10D0\u10D1\u10D0\u10D7\u10D8'],
        month: ['\u10D8\u10D0\u10DC\u10D5\u10D0\u10E0\u10D8', '\u10D7\u10D4\u10D1\u10D4\u10E0\u10D5\u10D0\u10DA\u10D8', '\u10DB\u10D0\u10E0\u10E2\u10D8', '\u10D0\u10DE\u10E0\u10D8\u10DA\u10D8', '\u10DB\u10D0\u10D8\u10E1\u10D8', '\u10D8\u10D5\u10DC\u10D8\u10E1\u10D8', '\u10D8\u10D5\u10DA\u10D8\u10E1\u10D8', '\u10D0\u10D2\u10D5\u10D8\u10E1\u10E2\u10DD', '\u10E1\u10D4\u10E5\u10E2\u10D4\u10DB\u10D1\u10D4\u10E0\u10D8', '\u10DD\u10E5\u10E2\u10DD\u10DB\u10D1\u10D4\u10E0\u10D8', '\u10DC\u10DD\u10D4\u10DB\u10D1\u10D4\u10E0\u10D8', '\u10D3\u10D4\u10D9\u10D4\u10DB\u10D1\u10D4\u10E0\u10D8']
    };
    function fmt(day, opts) {
        if (locale.slice(0, 2) === 'ka') {
            var x = parse(day), w = KA.day[x.getUTCDay()], m = KA.month[x.getUTCMonth()], out = [];
            if (opts.weekday) { out.push(opts.weekday === 'long' ? w : w.slice(0, 3)); }
            if (opts.day) { out.push(x.getUTCDate() + (opts.month ? '' : '')); }
            if (opts.month) { out.push(opts.month === 'long' ? m : m.slice(0, 3)); }
            return opts.weekday && opts.day ? out[0] + ', ' + out.slice(1).join(' ') : out.join(' ');
        }
        try { return parse(day).toLocaleDateString(locale, Object.assign({ timeZone: 'UTC' }, opts)); } catch (e) { return day; } }
    function dayLabel(day) {
        if (day === cfg.today) { return t('Today'); }
        if (day === addDays(cfg.today, 1)) { return t('Tomorrow'); }
        return fmt(day, { weekday: 'short', day: 'numeric', month: 'short' });
    }
    function tzNote() {
        var mine = ''; try { mine = Intl.DateTimeFormat().resolvedOptions().timeZone; } catch (e) {}
        return mine && cfg.clinic.timezone && mine !== cfg.clinic.timezone ? '<p class="bk-note">' + esc(t('Times are in clinic time (:zone)', { zone: cfg.clinic.timezone })) + '</p>' : '';
    }
    function getJson(url, signal) {
        return fetch(url, { headers: { Accept: 'application/json' }, signal: signal }).then(function (r) {
            if (!r.ok) { var e = new Error('http'); e.status = r.status; throw e; }
            return r.json();
        });
    }
    function load() {
        if (!cfgPromise) {
            cfgPromise = getJson(API).then(function (j) { cfg = j; cfgAt = Date.now(); return j; }, function (e) { cfgPromise = null; throw e; });
        }
        return cfgPromise;
    }

    /* The sheet */
    function build() {
        root = document.createElement('div');
        root.className = 'bk';
        root.hidden = true;
        root.innerHTML = '<div class="bk-dim"></div><div class="bk-sheet" role="dialog" aria-modal="true" aria-labelledby="bk-title" tabindex="-1">'
            + '<div class="bk-head"><div class="bk-grab" aria-hidden="true"></div><div class="bk-bar">'
            + '<button type="button" class="bk-icon" data-act="back" aria-label="' + esc(t('Back')) + '">' + ICON_BACK + '</button>'
            + '<h2 class="bk-title" id="bk-title" tabindex="-1"></h2>'
            + '<button type="button" class="bk-icon" data-act="close" aria-label="' + esc(t('Close')) + '">' + ICON_X + '</button></div>'
            + '<div class="bk-progress" aria-hidden="true"><i></i></div></div>'
            + '<div class="bk-body"></div><div class="bk-foot" hidden></div></div>';
        document.body.appendChild(root);
        sheet = root.querySelector('.bk-sheet'); head = root.querySelector('.bk-head'); titleEl = root.querySelector('.bk-title');
        backBtn = root.querySelector('[data-act="back"]'); bodyEl = root.querySelector('.bk-body'); footEl = root.querySelector('.bk-foot'); progressEl = root.querySelector('.bk-progress i');
        root.querySelector('.bk-dim').addEventListener('click', function () { closeSheet(); });
        root.addEventListener('click', onClick);
        bodyEl.addEventListener('input', onInput);
        footEl.addEventListener('click', onClick);
        root.addEventListener('keydown', onKey);
        head.addEventListener('pointerdown', dragStart);
        head.addEventListener('pointermove', dragMove);
        head.addEventListener('pointerup', dragEnd);
        head.addEventListener('pointercancel', dragEnd);
    }
    function openSheet(o) {
        if (!root) { build(); }
        if (closing) { clearTimeout(closing); closing = null; }
        opener = o.opener; openHref = o.href;
        S = { step: 0, stack: [], service: null, doctor: null, doctorFixed: false, date: null, time: null, avail: null, form: {}, errors: {}, notice: '', seq: 0, ctl: null, busy: false, key: null };
        root.hidden = false;
        document.documentElement.classList.add('bk-lock');
        renderLoading();
        void root.offsetWidth;
        root.classList.add('open');
        sheet.focus({ preventScroll: true });
        load().then(function () { start(o); }, function () { hideNow(); window.location.href = o.href; });
    }
    function hideNow() {
        root.classList.remove('open'); root.hidden = true;
        document.documentElement.classList.remove('bk-lock');
        if (S && S.ctl) { S.ctl.abort(); }
    }
    function closeSheet() {
        if (!root || root.hidden || closing) { return; }
        if (S && S.ctl) { S.ctl.abort(); }
        sheet.style.transition = ''; sheet.style.transform = ''; root.querySelector('.bk-dim').style.opacity = '';
        root.classList.remove('open');
        document.documentElement.classList.remove('bk-lock');
        closing = setTimeout(function () {
            closing = null; root.hidden = true;
            if (opener && document.contains(opener)) { opener.focus({ preventScroll: true }); }
        }, reduce ? 180 : 340);
    }
    function onKey(e) {
        if (e.key === 'Escape') { e.preventDefault(); closeSheet(); return; }
        if (e.key !== 'Tab') { return; }
        var f = [].slice.call(sheet.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]):not([tabindex="-1"]), textarea, [tabindex="0"]')).filter(function (el) { return el.offsetParent !== null && !el.closest('[hidden]'); });
        if (!f.length) { e.preventDefault(); return; }
        var first = f[0], last = f[f.length - 1];
        if (e.shiftKey && (document.activeElement === first || document.activeElement === sheet || document.activeElement === titleEl)) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    }

    /* Drag the sheet down to dismiss (phones): follows the finger 1:1, resists upward, decides by projected distance */
    function dragStart(e) {
        if (!mobile() || drag || !e.isPrimary || e.target.closest('button')) { return; }
        drag = { id: e.pointerId, y0: e.clientY, last: e.clientY, lt: performance.now(), v: 0, dy: 0 };
        try { head.setPointerCapture(e.pointerId); } catch (x) {}
        sheet.style.transition = 'none';
    }
    function dragMove(e) {
        if (!drag || e.pointerId !== drag.id) { return; }
        var now = performance.now(), dy = e.clientY - drag.y0;
        drag.v = (e.clientY - drag.last) / Math.max(1, now - drag.lt); drag.last = e.clientY; drag.lt = now; drag.dy = dy;
        var off = dy >= 0 ? dy : -Math.pow(-dy, .7);
        sheet.style.transform = 'translateY(' + off + 'px)';
        root.querySelector('.bk-dim').style.opacity = String(Math.max(0, 1 - Math.max(0, dy) / sheet.offsetHeight));
    }
    function dragEnd(e) {
        if (!drag || e.pointerId !== drag.id) { return; }
        var d0 = drag; drag = null;
        if (d0.dy + d0.v * 220 > sheet.offsetHeight * .35) { closeSheet(); return; }
        sheet.style.transition = ''; sheet.style.transform = ''; root.querySelector('.bk-dim').style.opacity = '';
    }

    /* Steps */
    function setStep(n, push) {
        if (push && S.step) { S.stack.push(S.step); }
        S.step = n;
        if (n === 3) { S.time = null; }
        render();
    }
    function back() { if (S.stack.length) { S.step = S.stack.pop(); S.notice = ''; render(); } }
    function setBack(on) { backBtn.classList.toggle('off', !on); backBtn.tabIndex = on ? 0 : -1; backBtn.setAttribute('aria-hidden', on ? 'false' : 'true'); }
    function head2(title, n) {
        titleEl.textContent = title;
        setBack(S.stack.length > 0 && S.step < 5);
        progressEl.style.transform = 'scaleX(' + (n / 5) + ')';
        progressEl.parentNode.setAttribute('aria-label', t('Step :current of :total', { current: n, total: 5 }));
    }
    function put(html, foot) {
        bodyEl.innerHTML = '<div class="bk-step">' + html + '</div>';
        bodyEl.scrollTop = 0;
        if (foot) { footEl.innerHTML = foot; footEl.hidden = false; } else { footEl.hidden = true; footEl.innerHTML = ''; }
    }
    function renderLoading() {
        head2(t('Choose a service'), 1);
        setBack(false);
        put('<div class="bk-skel" style="height:48px;margin-bottom:16px"></div><div class="bk-skel" style="height:240px"></div>');
    }
    function start(o) {
        var svc = o.service ? findService(o.service) : null, doc = o.doctor ? findDoctor(o.doctor) : null;
        if (doc) { S.doctor = doc.id; S.doctorFixed = true; }
        if (svc && doc && !offersOf(svc).some(function (x) { return same(x.doctorId, doc.id); })) { S.doctor = null; S.doctorFixed = false; }
        if (!svc) { S.step = 0; setStep(1); return; }
        S.service = svc;
        S.step = 1;
        chooseDoctorStep();
    }
    /* The only doctor who offers the service (null when there are several): nobody is "any" of one. */
    function soleDoctor() { var docs = S.service ? doctorsFor(S.service) : []; return docs.length === 1 ? docs[0] : null; }
    function chooseDoctorStep() {
        var docs = doctorsFor(S.service);
        if (S.doctorFixed || docs.length < 2) {
            if (!S.doctorFixed && docs.length === 1) { S.doctor = null; }
            setStep(3, true);
        } else { setStep(2, true); }
    }
    function render() {
        S.step === 1 ? stepService() : S.step === 2 ? stepDoctor() : S.step === 3 ? stepTime() : S.step === 4 ? stepDetails() : null;
        titleEl.focus({ preventScroll: true });
    }

    function stepService() {
        head2(t('Choose a service'), 1);
        var groups = {}, order = [];
        cfg.services.forEach(function (s) {
            if (S.doctor != null && !offersOf(s).some(function (o) { return same(o.doctorId, S.doctor); })) { return; }
            var c = s.category || ''; if (!groups[c]) { groups[c] = []; order.push(c); } groups[c].push(s);
        });
        var html = '<div class="bk-search">' + ICON_SEARCH + '<input id="bk-q" type="search" inputmode="search" enterkeyhint="search" autocomplete="off" spellcheck="false" placeholder="' + esc(t('Search services')) + '" aria-label="' + esc(t('Search services')) + '"></div><div id="bk-svc">';
        order.forEach(function (c) {
            html += '<section class="bk-group" data-g>' + (c ? '<h3>' + esc(c) + '</h3>' : '') + '<ul class="bk-list">';
            groups[c].forEach(function (s) {
                var m = minutesOf(s, S.doctor), p = priceHtml(priceOf(s, S.doctor));
                html += '<li data-i data-search="' + esc((s.name + ' ' + (s.description || '') + ' ' + c).toLowerCase()) + '"><button type="button" class="bk-row" data-act="svc" data-id="' + esc(s.id) + '"><span class="bk-row-main"><span class="bk-row-title">' + esc(s.name) + '</span>'
                    + (includesText(s) ? '<span class="bk-row-sub">' + esc(includesText(s)) + '</span>' : '') + (m ? '<span class="bk-row-sub">' + esc(dur(m)) + '</span>' : '') + '</span>' + (p ? '<span class="bk-row-price">' + p + '</span>' : '') + '</button></li>';
            });
            html += '</ul></section>';
        });
        html += '</div><p class="bk-empty" id="bk-none" hidden>' + esc(t('Nothing found')) + '</p>';
        put(html);
    }
    function onInput(e) {
        if (e.target.id !== 'bk-q') { return; }
        var raw = e.target.value.toLowerCase().trim(), tokens = raw ? raw.split(/\s+/).map(function (x) { return [x, key(x)]; }) : [], shown = 0;
        bodyEl.querySelectorAll('[data-i]').forEach(function (li) {
            var text = li.dataset.search, k = key(text);
            var ok = tokens.every(function (x) { return text.indexOf(x[0]) > -1 || (x[1] !== '' && k.indexOf(x[1]) > -1); });
            li.hidden = !ok; if (ok) { shown++; }
        });
        bodyEl.querySelectorAll('[data-g]').forEach(function (g) { g.hidden = !g.querySelector('[data-i]:not([hidden])'); });
        document.getElementById('bk-none').hidden = shown > 0;
    }

    function stepDoctor() {
        head2(t('Choose a doctor'), 2);
        var s = S.service, docs = doctorsFor(s);
        var differs = docs.some(function (x) { var a = priceOf(s, x.id), b = priceOf(s, docs[0].id); return JSON.stringify(a) !== JSON.stringify(b) || minutesOf(s, x.id) !== minutesOf(s, docs[0].id); });
        var html = '<p class="bk-pick"><b>' + esc(s.name) + '</b>' + (includesText(s) ? '<span>' + esc(includesText(s)) + '</span>' : '') + '</p><ul class="bk-list">'
            + '<li><button type="button" class="bk-row" data-act="doc" data-id=""><span class="bk-avatar" aria-hidden="true">\u2726</span><span class="bk-row-main"><span class="bk-row-title">' + esc(t('Any doctor')) + '</span><span class="bk-row-sub">' + esc(t('First available doctor')) + '</span></span></button></li>';
        docs.forEach(function (x) {
            var sub = [];
            if (differs) { var p = priceText(priceOf(s, x.id)), m = minutesOf(s, x.id); if (p) { sub.push(p); } if (m) { sub.push(dur(m)); } }
            html += '<li><button type="button" class="bk-row" data-act="doc" data-id="' + esc(x.id) + '"><span class="bk-avatar" aria-hidden="true">' + (x.photoUrl ? '<img src="' + esc(x.photoUrl) + '" alt="" width="44" height="44">' : esc((x.name || '?').charAt(0).toUpperCase())) + '</span>'
                + '<span class="bk-row-main"><span class="bk-row-title">' + esc(x.name) + '</span>' + (x.specialty ? '<span class="bk-row-sub">' + esc(x.specialty) + '</span>' : '') + (sub.length ? '<span class="bk-row-sub">' + esc(sub.join(' \u00B7 ')) + '</span>' : '') + '</span></button></li>';
        });
        put(html + '</ul>');
    }

    /* Day and time */
    function summaryLine() {
        var doc = S.doctor != null ? findDoctor(S.doctor) : soleDoctor();
        return '<div class="bk-pick"><b>' + esc(S.service.name) + '</b><span>' + esc(doc ? doc.name : t('Any doctor')) + '</span></div>';
    }
    function stepTime() {
        head2(t('Pick a time'), 3);
        put((S.notice ? '<div class="bk-banner" role="alert">' + esc(S.notice) + '</div>' : '') + summaryLine()
            + '<div id="bk-dyn"><div class="bk-skel" style="height:72px;margin-bottom:16px"></div><div class="bk-skel" style="height:140px"></div></div>' + tzNote());
        S.notice = '';
        loadTimes();
    }
    function loadTimes() {
        if (S.ctl) { S.ctl.abort(); }
        var ctl = S.ctl = new AbortController(), seq = ++S.seq;
        var last = addDays(cfg.today, Math.min(Math.max(cfg.rules.daysAhead || 14, 1), 56) - 1), reqs = [];
        for (var from = cfg.today; from <= last; from = addDays(from, 14)) {
            var to = addDays(from, 13); if (to > last) { to = last; }
            reqs.push(getJson(cfg.links.availability + '?service_id=' + encodeURIComponent(S.service.id) + (S.doctor != null ? '&doctor_id=' + encodeURIComponent(S.doctor) : '') + '&from=' + from + '&to=' + to, ctl.signal));
        }
        Promise.all(reqs).then(function (parts) {
            if (seq !== S.seq || S.step !== 3) { return; }
            var days = {}, slots = {};
            parts.forEach(function (p) { Object.assign(days, p.days || {}); Object.assign(slots, p.slots || {}); });
            S.avail = { days: days, slots: slots, last: last };
            var dates = Object.keys(days).sort();
            if (!S.date || !(days[S.date] > 0)) { S.date = dates.filter(function (x) { return days[x] > 0; })[0] || null; }
            paintTimes();
        }).catch(function (e) {
            if (e && e.name === 'AbortError' || seq !== S.seq) { return; }
            var dyn = document.getElementById('bk-dyn');
            if (dyn) { dyn.innerHTML = '<p class="bk-empty">' + esc(t('Could not reach the clinic. Check your connection and try again.')) + '</p><button type="button" class="btn btn-quiet press" style="width:100%" data-act="retry">' + esc(t('Try again')) + '</button>'; }
        });
    }
    function paintTimes() {
        var dyn = document.getElementById('bk-dyn');
        if (!dyn) { return; }
        var A = S.avail, dates = [];
        for (var x = cfg.today; x <= A.last; x = addDays(x, 1)) { dates.push(x); }
        if (!dates.some(function (x2) { return A.days[x2] > 0; })) { dyn.innerHTML = '<p class="bk-empty">' + esc(t('No free times soon. Please call the clinic.')) + '</p>'; return; }
        /* The arrows sit in their own row above the days, never on top of one; a finger just swipes, so touch gets the month alone. */
        var arrow = function (dir, label, path) { return '<button type="button" class="bk-nav" data-nav="' + dir + '" aria-label="' + esc(label) + '" disabled><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' + path + '"/></svg></button>'; };
        var html = '<div class="bk-daywrap"><div class="bk-dayhead"><span class="bk-month"></span><span class="bk-navs">' + arrow(-1, t('Earlier days'), 'M15 5l-7 7 7 7') + arrow(1, t('Later days'), 'M9 5l7 7-7 7') + '</span></div><div class="bk-days" role="group" aria-label="' + esc(fmt(S.date || cfg.today, { month: 'long', year: 'numeric' })) + '">';
        dates.forEach(function (x2) {
            var n = A.days[x2] || 0;
            html += '<button type="button" class="bk-day" data-act="day" data-date="' + x2 + '" aria-pressed="' + (x2 === S.date) + '"' + (n ? '' : ' disabled') + ' aria-label="' + esc(fmt(x2, { weekday: 'long', day: 'numeric', month: 'long' })) + '"><small>' + esc(fmt(x2, { weekday: 'short' })) + '</small><b>' + parse(x2).getUTCDate() + '</b></button>';
        });
        html += '</div></div><div class="bk-times" aria-live="polite"><h3 class="bk-date" id="bk-date">' + esc(S.date ? fmt(S.date, { weekday: 'long', day: 'numeric', month: 'long' }) : '') + '</h3>';
        var list = (A.slots[S.date] || []), seen = {};
        if (S.doctor == null) { list = list.filter(function (s) { if (seen[s.time]) { return false; } seen[s.time] = 1; return true; }); }
        var parts = [[t('Morning'), 0, 12], [t('Afternoon'), 12, 17], [t('Evening'), 17, 24]];
        parts.forEach(function (g) {
            var items = list.filter(function (s) { var h = parseInt(s.time, 10); return h >= g[1] && h < g[2]; });
            if (!items.length) { return; }
            html += '<div class="bk-part"><h4>' + esc(g[0]) + '</h4><div class="bk-chips">';
            items.forEach(function (s) { html += '<button type="button" class="bk-chip" data-act="slot" data-time="' + esc(s.time) + '" data-end="' + esc(s.endTime || '') + '" data-doc="' + esc(s.doctorId == null ? '' : s.doctorId) + '" aria-pressed="false">' + esc(s.time) + '</button>'; });
            html += '</div></div>';
        });
        if (!list.length) { html += '<p class="bk-empty">' + esc(t('No free times on this day')) + '</p>'; }
        dyn.innerHTML = html + '</div>';
        var cur = dyn.querySelector('.bk-day[aria-pressed="true"]');
        if (cur) { var strip = dyn.querySelector('.bk-days'); strip.scrollLeft += cur.getBoundingClientRect().left - strip.getBoundingClientRect().left - 20; }
        wireDayNav(dyn);
    }
    function wireDayNav(dyn) {
        var strip = dyn.querySelector('.bk-days'), prev = dyn.querySelector('.bk-nav[data-nav="-1"]'), next = dyn.querySelector('.bk-nav[data-nav="1"]');
        if (!strip || !prev || !next) { return; }
        var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        var month = dyn.querySelector('.bk-month'), days = strip.querySelectorAll('.bk-day');
        function sync() {
            var max = strip.scrollWidth - strip.clientWidth, edge = strip.getBoundingClientRect().left + 20;
            prev.disabled = strip.scrollLeft <= 2;
            next.disabled = strip.scrollLeft >= max - 2;
            /* The month of the first day in view */
            for (var i = 0; i < days.length; i++) {
                if (days[i].getBoundingClientRect().right > edge) {
                    var day = days[i].getAttribute('data-date');
                    month.textContent = fmt(day, { month: 'long' }) + ' ' + day.slice(0, 4);
                    break;
                }
            }
        }
        [prev, next].forEach(function (b) {
            b.addEventListener('click', function () {
                strip.scrollBy({ left: parseInt(b.getAttribute('data-nav'), 10) * strip.clientWidth * 0.8, behavior: reduce ? 'auto' : 'smooth' });
            });
        });
        strip.addEventListener('scroll', sync, { passive: true });
        sync();
        setTimeout(sync, 60);
    }
    function pickSlot(time, end, doc) {
        S.time = time; S.end = end; S.slotDoctor = doc;
        setStep(4, true);
    }

    /* Cloudflare Turnstile: only while the clinic's app has it switched on (cfg.turnstileSiteKey); the token works once. */
    var tsLoad = null, tsWidget = null;
    function needCaptcha() { return !!(cfg && cfg.turnstileSiteKey); }
    function loadTurnstile() {
        if (window.turnstile) { return Promise.resolve(); }
        if (!tsLoad) {
            tsLoad = new Promise(function (ok, no) {
                var sc = document.createElement('script');
                sc.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit'; sc.async = true;
                sc.onload = function () { ok(); };
                sc.onerror = function () { sc.remove(); tsLoad = null; no(new Error('turnstile')); };
                document.head.appendChild(sc);
            });
        }
        return tsLoad;
    }
    function captchaButton() { var b = document.getElementById('bk-submit'); if (b) { b.disabled = !!S.busy || (needCaptcha() && !S.cf); } }
    function mountCaptcha() {
        var box = document.getElementById('bk-captcha');
        if (!box || !needCaptcha()) { return; }
        box.innerHTML = ''; S.cf = null; tsWidget = null; captchaButton();
        loadTurnstile().then(function () {
            if (!document.body.contains(box)) { return; }
            tsWidget = window.turnstile.render(box, {
                sitekey: cfg.turnstileSiteKey, theme: 'auto', size: 'flexible', language: locale,
                callback: function (tok) { S.cf = tok; captchaButton(); },
                'expired-callback': function () { S.cf = null; captchaButton(); },
                'timeout-callback': function () { S.cf = null; captchaButton(); },
                'error-callback': function () { S.cf = null; captchaButton(); }
            });
        }, function () {
            box.innerHTML = '<p class="bk-fe" role="alert">' + esc(t('Could not load the security check. Check your connection and try again.')) + '</p><button type="button" class="btn btn-quiet press" data-act="captcha-retry">' + esc(t('Try the security check again')) + '</button>';
        });
    }
    function resetCaptcha() {
        S.cf = null; captchaButton();
        if (tsWidget !== null && window.turnstile) { try { window.turnstile.reset(tsWidget); } catch (e) {} }
    }

    /* Details and sending */
    function visitLine() {
        var doc = S.doctor != null ? findDoctor(S.doctor) : (S.slotDoctor ? findDoctor(S.slotDoctor) : soleDoctor());
        return (doc ? esc(doc.name) + ' \u00B7 ' : '') + esc(dayLabel(S.date)) + ' \u00B7 ' + esc(S.time + (S.end ? '\u2013' + S.end : ''));
    }
    function field(name, label, attrs, tag) {
        var v = esc(S.form[name] || ''), err = S.errors[name] ? esc(S.errors[name][0]) : '';
        return '<div class="bk-field"><label for="bk-f-' + name + '">' + esc(label) + '</label>'
            + (tag === 'textarea' ? '<textarea class="bk-input" id="bk-f-' + name + '" name="' + name + '" maxlength="100" rows="3"' + (err ? ' aria-invalid="true"' : '') + ' aria-describedby="bk-e-' + name + '">' + v + '</textarea>'
                : '<input class="bk-input" id="bk-f-' + name + '" name="' + name + '" ' + attrs + ' value="' + v + '"' + (err ? ' aria-invalid="true"' : '') + ' aria-describedby="bk-e-' + name + '">')
            + '<p class="bk-fe" id="bk-e-' + name + '">' + err + '</p></div>';
    }
    function stepDetails() {
        head2(t('Your details'), 4);
        var p = priceHtml(priceOf(S.service, S.doctor));
        var links = cfg.links;
        put('<div class="bk-ticket"><b>' + esc(S.service.name) + '</b>' + (includesText(S.service) ? '<span>' + esc(includesText(S.service)) + '</span>' : '') + '<span>' + visitLine() + '</span>' + (p ? '<span>' + p + '</span>' : '') + '</div>'
            + '<div class="bk-banner" id="bk-err" role="alert" hidden></div>'
            + '<form id="bk-form" novalidate>'
            + field('name', t('Full name'), 'type="text" autocomplete="name" maxlength="120"')
            + field('phone', t('Phone'), 'type="tel" inputmode="tel" autocomplete="tel" placeholder="555 12 34 56"')
            + field('email', t('Email (optional)'), 'type="email" inputmode="email" autocomplete="email"')
            + field('note', t('Note for the clinic (optional)'), '', 'textarea')
            + '<div class="bk-hp" aria-hidden="true"><label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>'
            + '<label class="bk-consent"><input type="checkbox" name="consent" id="bk-f-consent"' + (S.form.consent ? ' checked' : '') + '><span>' + esc(t('I agree to the')) + ' <a href="' + esc(links.terms) + '" target="_blank" rel="noopener">' + esc(t('Terms of Service')) + '</a> ' + esc(t('and')) + ' <a href="' + esc(links.privacy) + '" target="_blank" rel="noopener">' + esc(t('Privacy Policy')) + '</a></span></label>'
            + '<p class="bk-fe" id="bk-e-consent"></p>' + (cfg.clinic.businessType === 'clinic' ? '<p class="bk-note">' + esc(t('After the visit, the clinic keeps the service, date and doctor in your history. You can ask it to delete this at any time.')) + '</p>' : '') + (needCaptcha() ? '<div class="bk-captcha" id="bk-captcha"></div>' : '') + tzNote() + '</form>',
            '<button type="button" class="btn btn-lg press" data-act="submit" id="bk-submit">' + esc(t('Confirm booking')) + '</button>');
        if (S.errors._banner) { showBanner(S.errors._banner); }
        mountCaptcha();
    }
    function readForm() {
        var f = document.getElementById('bk-form');
        ['name', 'phone', 'email', 'note'].forEach(function (n) { S.form[n] = f.elements[n].value; });
        S.form.consent = f.elements.consent.checked;
        S.form.website = f.elements.website.value;
    }
    function showBanner(msg, html) { var b = document.getElementById('bk-err'); if (b) { b.innerHTML = html || esc(msg); b.hidden = false; b.scrollIntoView({ block: 'nearest' }); } }
    function setBusy(on) {
        S.busy = on;
        var b = document.getElementById('bk-submit');
        if (!b) { return; }
        b.disabled = on || (needCaptcha() && !S.cf);
        b.innerHTML = on ? '<span class="bk-spin" aria-hidden="true"></span>' + esc(t('Booking…')) : esc(t('Confirm booking'));
    }
    function showErrors(errors) {
        S.errors = errors;
        ['name', 'phone', 'email', 'note', 'consent'].forEach(function (n) {
            var el = document.getElementById('bk-e-' + n), inp = document.getElementById('bk-f-' + n);
            if (el) { el.textContent = errors[n] ? errors[n][0] : ''; }
            if (inp) { errors[n] ? inp.setAttribute('aria-invalid', 'true') : inp.removeAttribute('aria-invalid'); }
        });
    }
    function newKey() {
        var a = new Uint8Array(18); (window.crypto || window.msCrypto).getRandomValues(a);
        return [].map.call(a, function (b) { return 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789'.charAt(b % 62); }).join('');
    }
    function submit() {
        if (S.busy || (needCaptcha() && !S.cf)) { return; }
        readForm();
        var errors = {};
        if (!S.form.consent) { errors.consent = [t('Please accept to continue')]; }
        showErrors(errors);
        document.getElementById('bk-err').hidden = true;
        if (errors.consent) { document.getElementById('bk-f-consent').focus(); return; }
        setBusy(true);
        if (!S.key) { S.key = newKey(); }
        var wait = Math.max(0, 3300 - (Date.now() - cfgAt));
        var payload = { service_id: S.service.id, doctor_id: S.doctor != null ? S.doctor : null, date: S.date, time: S.time, name: S.form.name, phone: S.form.phone, email: S.form.email || null, note: S.form.note || null, consent: true, website: S.form.website || '', form_token: cfg.formToken, idempotency_key: S.key };
        if (needCaptcha()) { payload.cf_turnstile_response = S.cf; }
        setTimeout(function () {
            fetch(cfg.links.store, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(payload) })
                .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { return { status: r.status, json: j }; }); })
                .then(handleReply, function () { resetCaptcha(); setBusy(false); showBanner(t('Could not reach the clinic. Check your connection and try again.')); });
        }, wait);
    }
    function handleReply(r) {
        var j = r.json || {};
        if ((r.status === 201 || r.status === 200) && j.awaitingVerification && j.manageUrl) { window.location.assign(j.manageUrl); return; }
        if (r.status === 201 || r.status === 200) { S.key = null; S.done = j; S.step = 5; S.stack = []; render5(); return; }
        resetCaptcha();
        setBusy(false);
        if (r.status === 429) { showBanner(t('Too many attempts. Please try again later.')); return; }
        S.key = null;
        if (r.status === 409) {
            if (j.refresh) { S.notice = t('That time was just taken. Please pick another.'); S.time = null; S.stack = S.stack.filter(function (x) { return x < 3; }); S.step = 3; render(); return; }
            var tel = cfg.clinic.phone && String(j.message || '').indexOf(cfg.clinic.phone) < 0 ? ' <a href="tel:' + esc(String(cfg.clinic.phone).replace(/[^0-9+]/g, '')) + '">' + esc(t('Call :phone', { phone: cfg.clinic.phone })) + '</a>' : '';
            showBanner('', esc(j.message || t('Booking is not available right now.')) + tel);
            return;
        }
        if (r.status === 422 && j.errors) {
            var known = ['name', 'phone', 'email', 'note', 'consent'], other = [];
            Object.keys(j.errors).forEach(function (k) { if (known.indexOf(k) < 0) { other.push(j.errors[k][0]); } });
            showErrors(j.errors);
            showBanner(other.length ? other[0] : (j.message || t('Please check the highlighted fields.')));
            var first = known.filter(function (k) { return j.errors[k]; })[0];
            if (first) { var el = document.getElementById('bk-f-' + first); if (el) { el.focus(); } }
            return;
        }
        showBanner(j.message || t('Could not reach the clinic. Check your connection and try again.'));
    }
    function render5() {
        var v = (S.done && S.done.visit) || {}, conf = S.done && S.done.needsConfirmation;
        head2(t('Booked'), 5);
        setBack(false);
        var p = typeof v.price === 'number' ? (v.price === 0 ? t('Free') : money(v.price)) : '';
        var html = '<div class="bk-done"><svg class="bk-check" viewBox="0 0 72 72" aria-hidden="true"><circle cx="36" cy="36" r="34"/><path d="M22 37l10 10 18-22"/></svg>'
            + '<h3>' + esc(conf ? t('Your request is sent') : t('Your visit is booked')) + '</h3>' + (conf ? '<p>' + esc(t('The clinic will confirm your visit shortly.')) + '</p>' : '')
            + '<div class="bk-ticket"><b>' + esc(v.serviceName || S.service.name) + '</b><span>' + ((v.doctor && v.doctor.name) ? esc(v.doctor.name) + ' \u00B7 ' : '') + esc(dayLabel(v.date || S.date)) + ' \u00B7 ' + esc((v.time || S.time) + (v.endTime ? '\u2013' + v.endTime : '')) + '</span>' + (p ? '<span>' + esc(p) + '</span>' : '') + '</div>'
            + '<div class="bk-actions">' + (S.done.icsUrl ? '<a class="btn btn-quiet press" href="' + esc(S.done.icsUrl) + '">' + esc(t('Add to calendar')) + '</a>' : '')
            + (S.done.manageUrl ? '<a class="btn btn-quiet press" href="' + esc(S.done.manageUrl) + '" target="_blank" rel="noopener">' + esc(t('Manage your visit')) + '</a>' : '')
            + '<button type="button" class="btn press" data-act="close">' + esc(t('Close')) + '</button></div></div>';
        put(html);
        titleEl.focus({ preventScroll: true });
    }

    /* Clicks */
    function onClick(e) {
        var el = e.target.closest('[data-act]');
        if (!el || !root.contains(el)) { return; }
        var act = el.dataset.act;
        if (act === 'close') { closeSheet(); }
        else if (act === 'back') { back(); }
        else if (act === 'svc') { S.service = findService(el.dataset.id); S.doctor = S.doctorFixed ? S.doctor : null; chooseDoctorStep(); }
        else if (act === 'doc') { S.doctor = el.dataset.id === '' ? null : el.dataset.id; setStep(3, true); }
        else if (act === 'day') { S.date = el.dataset.date; paintTimes(); }
        else if (act === 'slot') { pickSlot(el.dataset.time, el.dataset.end, el.dataset.doc || null); }
        else if (act === 'retry') { stepTime(); }
        else if (act === 'submit') { submit(); }
        else if (act === 'captcha-retry') { mountCaptcha(); }
    }
    document.addEventListener('click', function (e) {
        var a = e.target.closest ? e.target.closest('[data-book]') : null;
        if (!a || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
        e.preventDefault();
        openSheet({ service: a.dataset.service || null, doctor: a.dataset.doctor || null, href: a.href, opener: a });
    });
    /* A link to the site that ends in #book (sent in chats) opens the form right away. */
    function openFromLink() {
        var a = document.querySelector('[data-book]');
        if (location.hash !== '#book' || !a || document.documentElement.classList.contains('no-book') || (root && !root.hidden)) { return; }
        if (window.history && history.replaceState) { history.replaceState(null, '', location.pathname + location.search); }
        openSheet({ service: null, doctor: null, href: a.href, opener: a });
    }
    window.addEventListener('hashchange', openFromLink);
    openFromLink();
})();
@endverbatim
