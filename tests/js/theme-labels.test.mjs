// Unit tests for modules/edgeperf/assets/theme-labels.js with a minimal fake page (no browser needed).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import vm from 'node:vm';

const source = readFileSync(new URL('../../modules/edgeperf/assets/theme-labels.js', import.meta.url), 'utf8');
// The shape YOOtheme Pro 5.0 prints: component name → labels.
const theme = { navbarToggleIcon: { label: 'Menü öffnen' }, slideshow: { next: 'Nächste Folie', previous: 'Vorherige Folie' } };

// `page` is what the window holds: `yootheme` and `UIkit`, or less. start() is UIkit starting; it answers what UIkit was given.
function run(page, code = source) {
  const listeners = [], given = [];
  // Copied: an object made by the script belongs to the script's own world, and would never equal one made here.
  const kit = page.UIkit === true ? { mixin: (options, name) => given.push([name, JSON.parse(JSON.stringify(options))]) } : page.UIkit;
  const window = { ...page, UIkit: kit };
  const document = { addEventListener: (type, fn, options) => listeners.push({ type, fn, options }) };
  vm.runInNewContext(code, { document, window });
  return { listeners, window, start: () => { listeners.forEach((l) => l.fn({ type: 'uikit:init' })); return given; } };
}

test('waits for UIkit to start, then gives each component the labels of the theme', () => {
  const r = run({ UIkit: true, yootheme: { theme: { i18n: theme } } });
  assert.deepEqual(r.listeners.map((l) => [l.type, l.options]), [['uikit:init', undefined]]);
  assert.deepEqual(r.start(), [['navbarToggleIcon', { i18n: { label: 'Menü öffnen' } }], ['slideshow', { i18n: { next: 'Nächste Folie', previous: 'Vorherige Folie' } }]]);
});

test('reads the page when UIkit starts, not before: the labels may be printed after this script', () => {
  const r = run({ UIkit: true });
  r.window.yootheme = { theme: { i18n: { totop: { label: 'Nach oben' } } } };
  assert.deepEqual(r.start(), [['totop', { i18n: { label: 'Nach oben' } }]]);
});

test('gives the labels again when a second UIkit starts', () => {
  const r = run({ UIkit: true, yootheme: { theme: { i18n: { close: { label: 'Schließen' } } } } });
  r.start();
  assert.equal(r.start().length, 2);
});

test('does nothing, and does not fail, on a page without the labels of the theme or without UIkit', () => {
  const pages = {
    'no yootheme': { UIkit: true },
    'yootheme without theme': { UIkit: true, yootheme: {} },
    'theme without labels': { UIkit: true, yootheme: { theme: {} } },
    'labels are null': { UIkit: true, yootheme: { theme: { i18n: null } } },
    'no labels in the list': { UIkit: true, yootheme: { theme: { i18n: {} } } },
    'no UIkit': { yootheme: { theme: { i18n: theme } } },
    'UIkit without mixin': { UIkit: {}, yootheme: { theme: { i18n: theme } } },
  };
  for (const [name, page] of Object.entries(pages)) {
    const r = run(page);
    assert.doesNotThrow(() => r.start(), name);
    assert.deepEqual(r.start(), [], name);
  }
});

test('does not fail when UIkit refuses a label', () => {
  const given = [];
  const r = run({ UIkit: { mixin: (options, name) => { given.push(name); throw new Error('no such component'); } }, yootheme: { theme: { i18n: theme } } });
  assert.doesNotThrow(() => r.start());
  assert.deepEqual(given, ['navbarToggleIcon']);
});

test('the inlined (comment-stripped) script still works', () => {
  const file = (name) => new URL(`../../modules/edgeperf/src/${name}.php`, import.meta.url).pathname;
  const code = execFileSync('php', ['-r', 'require $argv[1]; echo EdgePerf\\InlineScript::code("theme-labels");', file('InlineScript')], { encoding: 'utf8' });
  assert.ok(code.length > 100 && code.length < 250 && !code.includes('/*') && !code.includes('// '), `${code.length} bytes`);
  assert.deepEqual(run({ UIkit: true, yootheme: { theme: { i18n: { marker: { label: 'Öffnen' } } } } }, code).start(), [['marker', { i18n: { label: 'Öffnen' } }]]);
});
