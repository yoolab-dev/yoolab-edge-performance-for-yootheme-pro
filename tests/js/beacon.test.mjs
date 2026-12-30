// Unit tests for modules/edgeperf/assets/beacon.js with a minimal fake DOM (no browser needed).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import vm from 'node:vm';

const source = readFileSync(new URL('../../modules/edgeperf/assets/beacon.js', import.meta.url), 'utf8');

function run({ width = 412, needs = 'lcp:m', lcpUrl = '/c/hero-1.webp', style = null, stored = false, code = source, fonts = null } = {}) {
  const sent = [];
  const timers = [];
  const listeners = {};
  const store = new Map(stored ? [['edgeperf:/news/:' + (width >= 960 ? 'd' : 'm'), '1']] : []);
  let observer = null;
  const script = { getAttribute: (k) => ({ 'data-needs': needs, 'data-endpoint': '/wp-json/edgeperf/v1/beacon' })[k] ?? null };
  const ctx = {
    document: {
      currentScript: script,
      readyState: 'complete',
      querySelectorAll: () => (style === null ? [] : [{ getAttribute: () => style }]),
      fonts: fonts && { forEach: (fn) => fonts.forEach(fn) },
      createElement: () => ({
        getContext: () => {
          const ctx = { font: '' };
          // Fake metrics: the web font is 60% as wide as Arial and has ascent 90 / descent 30 at 100px.
          ctx.measureText = () => {
            if (ctx.font.includes('Arial')) return { width: 1000, fontBoundingBoxAscent: 91, fontBoundingBoxDescent: 21 };
            const [width, ascent, descent] = fonts.find((f) => f.metrics && ctx.font.includes(`"${f.family}"`))?.metrics ?? [600, 90, 30];
            return { width, fontBoundingBoxAscent: ascent, fontBoundingBoxDescent: descent };
          };
          return ctx;
        },
      }),
    },
    window: { innerWidth: width, JSON, PerformanceObserver: true, addEventListener: (t, fn) => { listeners[t] = fn; } },
    navigator: { sendBeacon: (url, blob) => { sent.push({ url, blob }); return true; } },
    location: { pathname: '/news/', href: 'http://site.test/news/' },
    sessionStorage: { getItem: (k) => store.get(k) ?? null, setItem: (k, v) => store.set(k, v) },
    setTimeout: (fn) => timers.push(fn),
    URL,
    Blob,
    PerformanceObserver: class {
      constructor(cb) { observer = cb; }
      observe() { if (lcpUrl !== undefined) observer({ getEntries: () => [{ url: lcpUrl }] }); }
    },
  };
  ctx.window.PerformanceObserver = ctx.PerformanceObserver;
  vm.runInNewContext(code, ctx);
  timers.forEach((fn) => fn());
  return { sent, listeners, store };
}

const body = async (s) => JSON.parse(await s.blob.text());

test('reports the LCP image file name for the requested viewport class', async () => {
  const { sent, store } = run();
  assert.equal(sent.length, 1);
  assert.equal(sent[0].url, '/wp-json/edgeperf/v1/beacon');
  assert.deepEqual(await body(sent[0]), { v: 1, path: '/news/', vc: 'm', lcp: 'hero-1.webp' });
  assert.equal(store.get('edgeperf:/news/:m'), '1');
});

test('reads the file name from YOOtheme\'s image proxy URL', async () => {
  const { sent } = run({ lcpUrl: 'http://site.test/index.php?yootheme=cache/62/products-619e6701.webp&x=1' });
  assert.equal((await body(sent[0])).lcp, 'products-619e6701.webp');
  const joomla = run({ lcpUrl: 'http://site.test/index.php/component/ajax?p=cache/20/s1-20cce7c3.webp&src=images/s1.png&hash=ac5ae360' });
  assert.equal((await body(joomla.sent[0])).lcp, 's1-20cce7c3.webp');
  assert.equal((await body(run({ lcpUrl: 'http://site.test/a/hero.jpg?p=5' }).sent[0])).lcp, 'hero.jpg');
});

test('reports a video or text LCP as not an image', async () => {
  assert.equal((await body(run({ lcpUrl: '/v/hero.mp4' }).sent[0])).lcp, '');
  assert.equal((await body(run({ lcpUrl: '' }).sent[0])).lcp, '');
});

test('parses the header offset UIkit wrote', async () => {
  const { sent } = run({ needs: 'off:m', style: 'min-height: max(0px, -86px + 80vh); background-image: url("x")' });
  assert.deepEqual(await body(sent[0]), { v: 1, path: '/news/', vc: 'm', off: 86 });
});

test('stays silent when its viewport class is not needed, or already reported this session', () => {
  assert.equal(run({ width: 1440, needs: 'lcp:m off:m' }).sent.length, 0);
  assert.equal(run({ stored: true }).sent.length, 0);
});

test('sends at most once (timer and pagehide)', () => {
  const { sent, listeners } = run();
  listeners.pagehide();
  assert.equal(sent.length, 1);
});

test('the inlined (comment-stripped) script still works', async () => {
  const tag = execFileSync('php', ['-r', 'require "vendor/autoload.php"; echo EdgePerf\\Beacon::tag("/e", ["lcp:m"]);'], {
    cwd: new URL('../..', import.meta.url).pathname,
    encoding: 'utf8',
  });
  const code = tag.replace(/^<script[^>]*>/, '').replace(/<\/script>\s*$/, '');
  assert.ok(!code.includes('/*'), 'comments stripped');
  assert.deepEqual(await body(run({ code }).sent[0]), { v: 1, path: '/news/', vc: 'm', lcp: 'hero-1.webp' });
});

test('measures loaded web fonts against Arial, skipping unsafe or unloaded faces', async () => {
  const fonts = [
    { family: '"Sofia Sans"', weight: 'bold', style: 'normal', status: 'loaded' },
    { family: 'Sofia Sans', weight: '700', style: 'normal', status: 'loaded' }, // duplicate of the first
    { family: 'Not Yet', weight: '400', style: 'normal', status: 'unloaded' },
    { family: 'Evil";}', weight: '400', style: 'normal', status: 'loaded' },
  ];
  const { sent } = run({ width: 1440, needs: 'font:d', fonts });
  assert.deepEqual(await body(sent[0]), { v: 1, path: '/news/', vc: 'd', fonts: [{ f: 'Sofia Sans', w: '700', s: 'normal', sa: 60, a: 150, d: 50 }] });
});

test('one odd font does not cost the report: the server takes what is left', async () => {
  const face = (family, metrics) => ({ family, weight: '400', style: 'normal', status: 'loaded', metrics });
  // Width, ascent and descent at 100px; Arial is 1000 wide. The server's limits: size 50-150, ascent 60-180, descent 5-70.
  const fonts = [
    face('Narrowest', [500, 30, 2.5]), face('Widest', [1500, 270, 105]),
    face('Too narrow', [490, 60, 15]), face('Too wide', [1510, 150, 40]),
    face('Flat', [1000, 59, 20]), face('Tall', [1000, 181, 20]), face('No descent', [1000, 90, 4]), face('Deep', [1000, 90, 71]),
  ];
  const { sent } = run({ width: 1440, needs: 'font:d', fonts });
  const report = await sent[0].blob.text();
  assert.deepEqual(JSON.parse(report).fonts.map((f) => f.f), ['Narrowest', 'Widest']);
  const accepted = execFileSync('php', ['-r', 'require "vendor/autoload.php"; echo count(EdgePerf\\Profile\\BeaconReport::fromArray(json_decode($argv[1], true))->fonts);', '--', report], {
    cwd: new URL('../..', import.meta.url).pathname,
    encoding: 'utf8',
  });
  assert.equal(accepted, '2');
});
