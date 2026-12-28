// Unit tests for modules/edgeperf/assets/hold-slideshow.js with a minimal fake DOM (no browser needed).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import vm from 'node:vm';

const source = readFileSync(new URL('../../modules/edgeperf/assets/hold-slideshow.js', import.meta.url), 'utf8');

function element(extra = {}) {
  const on = {};
  return { on, addEventListener: (t, fn) => { (on[t] ??= []).push(fn); }, fire: (t, e = {}) => (on[t] ?? []).forEach((fn) => fn(e)), ...extra };
}

// Four slides; `loading` holds each slide image's attribute (null = removed). Slide 1 is not held.
function run({ complete = false, top = 0, autoplay = true, hidden = false, kit = true, src = '/a.webp', dataset = {}, code = source } = {}) {
  const loading = ['eager', 'LAZY', 'LAZY', 'LAZY'];
  const timers = [];
  let restarts = 0;
  const img = element({ complete, src, currentSrc: '', dataset, getAttribute: () => img.src });
  img.load = () => { img.complete = true; img.fire('load'); };
  const children = loading.map((_, i) => ({
    querySelectorAll: () => (loading[i] === 'LAZY' ? [{ removeAttribute: () => { loading[i] = null; }, setAttribute: (_k, v) => { loading[i] = v; } }] : []),
  }));
  const list = { children, querySelector: () => img };
  const root = element({ querySelector: () => list, getBoundingClientRect: () => ({ width: 400, top, bottom: top + 600 }) });
  const document = element({ hidden, querySelectorAll: () => [root] });
  const window = { innerHeight: 800, UIkit: kit ? { getComponent: () => ({ autoplay, startAutoplay: () => { restarts++; } }) } : undefined };
  vm.runInNewContext(code, { document, window, setTimeout: (fn, ms) => timers.push([fn, ms]) });
  // What UIkit does before it leaves a slide; true = it may.
  const leave = ({ dragging = false, target = { parentNode: list } } = {}) => {
    let ok = true;
    root.fire('beforeitemhide', { target, detail: [{ dragging }], preventDefault: () => { ok = false; } });
    return ok;
  };
  return { loading, img, root, document, timers, leave, restarts: () => restarts };
}

test('holds the autoplay and the other slides until the first image has loaded', () => {
  const r = run();
  assert.equal(r.leave(), false);
  assert.deepEqual(r.loading, ['eager', 'LAZY', 'LAZY', 'LAZY']);
  r.img.load();
  assert.deepEqual(r.loading, ['eager', null, 'lazy', null]); // both neighbours load now, as UIkit would do
  assert.equal(r.leave(), true);
  assert.equal(r.restarts(), 1);
});

test('releases on a failed image, after 15 s, and at once when the image is already there', () => {
  const failed = run();
  failed.img.fire('error');
  assert.equal(failed.leave(), true);
  const late = run();
  assert.equal(late.timers[0][1], 15000);
  late.timers[0][0]();
  assert.equal(late.leave(), true);
  assert.equal(run({ complete: true }).leave(), true);
});

test("waits for the real image behind a lazy-load plugin's placeholder", () => {
  const r = run({ complete: true, src: 'data:image/gif;base64,R0lGOD', dataset: { lazyloaded: '1', src: '/a.webp' } });
  assert.equal(r.leave(), false);
  r.img.load(); // the placeholder's own event
  assert.equal(r.leave(), false);
  r.img.src = '/a.webp';
  r.img.load();
  assert.equal(r.leave(), true);
  // A placeholder file (a3 Lazy Load); the loader may leave data-src in place.
  const file = run({ complete: true, src: '/placeholder.gif', dataset: { src: '/a.webp' } });
  assert.equal(file.leave(), false);
  file.img.src = '/a.webp';
  file.img.complete = false;
  file.img.fire('load'); // late event of the placeholder, after the swap (Firefox)
  assert.equal(file.leave(), false);
  file.img.load();
  assert.equal(file.leave(), true);
  // <picture>: the browser already shows the <source>, whatever the <img> says.
  const picture = run({ src: '/placeholder.gif', dataset: { src: '/a.jpg' } });
  picture.img.currentSrc = '/a.webp';
  picture.img.load();
  assert.equal(picture.leave(), true);
  // An image that really is inline has nothing to wait for.
  assert.equal(run({ complete: true, src: 'data:image/png;base64,iVBORw' }).leave(), true);
});

test('a visitor ends the hold: click, key or drag, without restarting the autoplay', () => {
  for (const act of [(r) => r.document.fire('click'), (r) => r.root.fire('keydown'), (r) => r.leave({ dragging: true })]) {
    const r = run();
    act(r);
    assert.equal(r.leave(), true);
    r.img.load();
    assert.equal(r.restarts(), 0);
  }
});

test('ignores events of a slideshow inside a slide', () => {
  assert.equal(run().leave({ target: { parentNode: {} } }), true);
});

test('out of view, leaves the neighbours to UIkit', () => {
  const r = run({ top: 2000 });
  r.timers[0][0]();
  assert.deepEqual(r.loading, ['eager', 'lazy', 'lazy', 'lazy']);
});

test('works without autoplay, in a background tab, and before UIkit has loaded', () => {
  for (const options of [{ autoplay: false }, { hidden: true }, { kit: false }]) {
    const r = run(options);
    r.img.load();
    assert.equal(r.restarts(), 0);
    assert.deepEqual(r.loading, ['eager', null, 'lazy', null]);
  }
});

test('the inlined (comment-stripped) script still works', () => {
  const file = (name) => new URL(`../../modules/edgeperf/src/${name}.php`, import.meta.url).pathname;
  const code = execFileSync('php', ['-r', 'require $argv[1]; echo EdgePerf\\InlineScript::code("hold-slideshow");', file('InlineScript')], { encoding: 'utf8' });
  assert.ok(code.length > 500 && !code.includes('/*') && !code.includes('// '));
  const r = run({ code });
  assert.equal(r.leave(), false);
  r.img.load();
  assert.equal(r.leave(), true);
});
