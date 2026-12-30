/* Edge Performance beacon (MIT). Measures what the server asked for in data-needs:
 * "lcp:<vc>" = the LCP image file name, "off:<vc>" = the header offset UIkit computed for
 * uk-height-viewport="offset-top: true", "font:<vc>" = each loaded web font's size/ascent/descent relative to
 * Arial (canvas), for metric-matched fallback fonts. vc = viewport class, m (< 960 px) or d. Sends once per page and
 * session with navigator.sendBeacon. No cookies, no identifiers, no user data. */
(function () {
    var s = /** @type {HTMLScriptElement} */ (document.currentScript);
    if (!s || !window.PerformanceObserver || !navigator.sendBeacon || !window.JSON) return;
    var vc = window.innerWidth >= 960 ? 'd' : 'm';
    var needs = (s.getAttribute('data-needs') || '').split(' ');
    var wantLcp = needs.indexOf('lcp:' + vc) > -1;
    var wantOff = needs.indexOf('off:' + vc) > -1;
    var wantFont = needs.indexOf('font:' + vc) > -1;
    if (!wantLcp && !wantOff && !wantFont) return;
    var key = 'edgeperf:' + location.pathname + ':' + vc;
    try { if (sessionStorage.getItem(key)) return; } catch (e) { /* storage disabled: send anyway */ }

    /** @type {any} LargestContentfulPaint, not in every type library */
    var last = null;
    try {
        new PerformanceObserver(function (list) {
            var entries = list.getEntries();
            last = entries[entries.length - 1];
        }).observe({ type: 'largest-contentful-paint', buffered: true });
    } catch (e) { return; }

    var FILE = /^[A-Za-z0-9._-]{1,150}\.(avif|webp|jpe?g|png|gif|svg)$/;

    // File name of the LCP resource. YOOtheme's image proxy carries it in the query: index.php?yootheme=cache/… on
    // WordPress, component/ajax?p=cache/… on Joomla.
    /** @param {string} url */
    function fileOf(url) {
        if (!url) return '';
        try {
            var u = new URL(url, location.href);
            var name = ([u.searchParams.get('yootheme'), u.searchParams.get('p')].filter(function (v) { return /^cache\//.test(v || ''); })[0] || u.pathname).split('/').pop() || '';
            return FILE.test(name) ? name : '';
        } catch (e) { return ''; }
    }

    // UIkit writes "min-height: max(0px, -86px + 100vh)" (or height, or "+ 80vh" with offset-bottom).
    function offset() {
        var els = document.querySelectorAll('[uk-height-viewport*="offset-top: true"]');
        for (var i = 0; i < els.length; i++) {
            var m = (els[i].getAttribute('style') || '').match(/-(\d+(?:\.\d+)?)px\s*\+\s*\d+(?:\.\d+)?vh/);
            if (m) return Math.round(parseFloat(m[1]));
        }
        return null;
    }

    /** @type {Record<string, string>} */
    var WEIGHTS = { normal: '400', bold: '700' };
    /** @param {number} n */
    function round(n) { return Math.round(n * 100) / 100; }

    // Width ratio and vertical metrics of each loaded web font against Arial, at 100px.
    function fonts() {
        /** @type {{f: string, w: string, s: string, sa: number, a: number, d: number}[]} */
        var out = [];
        /** @type {Record<string, number>} */
        var seen = {};
        var ctx = document.fonts && document.createElement('canvas').getContext('2d');
        if (!ctx) return out;
        var c = ctx;
        var sample = 'The quick brown fox jumps over the lazy dog 0123456789 THE QUICK BROWN FOX';
        document.fonts.forEach(function (f) {
            var family = f.family.replace(/["']/g, '');
            var weight = WEIGHTS[f.weight] || String(f.weight);
            var style = f.style;
            var key = family + '|' + weight + '|' + style;
            if (f.status !== 'loaded' || seen[key] || out.length >= 16) return;
            if (!/^[A-Za-z0-9 _-]{1,60}$/.test(family) || !/^[1-9]00$/.test(weight) || (style !== 'normal' && style !== 'italic')) return;
            seen[key] = 1;
            c.font = style + ' ' + weight + ' 100px "' + family + '"';
            var web = c.measureText(sample);
            c.font = style + ' ' + weight + ' 100px Arial';
            var fallback = c.measureText(sample);
            var size = fallback.width ? web.width / fallback.width : 0;
            var sa = round(size * 100), a = round(web.fontBoundingBoxAscent / size), d = round(web.fontBoundingBoxDescent / size);
            // The limits of BeaconReport.php, which refuses the whole report for one font outside them.
            if (!(sa >= 50 && sa <= 150 && a >= 60 && a <= 180 && d >= 5 && d <= 70)) return;
            out.push({ f: family, w: weight, s: style, sa: sa, a: a, d: d });
        });
        return out;
    }

    var sent = false;
    function send() {
        if (sent) return;
        sent = true;
        /** @type {{v: number, path: string, vc: string, lcp?: string, off?: number, fonts?: object[]}} */
        var r = { v: 1, path: location.pathname, vc: vc };
        if (wantLcp && last) r.lcp = fileOf(last.url);
        if (wantOff) {
            var o = offset();
            if (o !== null && o <= 400) r.off = o;
        }
        if (wantFont) {
            var f = fonts();
            if (f.length) r.fonts = f;
        }
        if (r.lcp === undefined && r.off === undefined && r.fonts === undefined) return;
        navigator.sendBeacon(s.getAttribute('data-endpoint') || '', new Blob([JSON.stringify(r)], { type: 'application/json' }));
        try { sessionStorage.setItem(key, '1'); } catch (e) { /* ignore */ }
    }

    // After load, give UIkit (possibly deferred) time to initialise; leave early on page hide.
    function arm() { setTimeout(send, 2500); }
    if (document.readyState === 'complete') arm(); else window.addEventListener('load', arm);
    window.addEventListener('pagehide', send);
})();
