// The life of a page in a browser: first visits teach the plugin, the next ones get the faster page.
// run.sh fills SITE, URL and WANTED. Each visit has its own context (own storage).
async main => {
  const site = 'SITE', url = 'URL';
  const results = [];
  const check = (name, pass, detail = '') => results.push({ name: `${site} ${name}`, pass: !!pass, detail: pass ? '' : JSON.stringify(detail) });
  const browser = main.context().browser();
  // A runner that quietly falls back to Chrome would record a test that never ran.
  const agent = await main.evaluate(() => navigator.userAgent);
  const name = /Firefox\//.test(agent) ? 'firefox' : /Chrome\//.test(agent) ? 'chrome' : 'webkit';
  check('runs in WANTED', name === 'WANTED', agent);
  const sizes = { desktop: { width: 1280, height: 800 }, mobile: { width: 390, height: 800 } };
  const mark = ' (theme)'; // on every label the theme hands UIkit, as in a11y.e2e.js: it never reads like UIkit's own

  // late: the theme's script arrives that many ms after it was asked for, when UIkit has long started without it.
  async function visit(name, viewport, wait = 0, late = 0) {
    const context = await browser.newContext({ viewport });
    const page = await context.newPage();
    await page.addInitScript(mark => {
      let theme;
      const marked = data => { for (const labels of Object.values(data?.i18n ?? {})) for (const key in labels) if (typeof labels[key] === 'string') labels[key] += mark; return data; };
      window.yootheme = { get theme() { return theme; }, set theme(data) { theme = marked(data); } };
    }, mark);
    if (late) await page.route(/\/theme\.js/, async route => { await main.waitForTimeout(late); await route.continue().catch(() => {}); });
    // One font of the site is far wider than Arial: the server refuses its measures, and must still get the others.
    await page.addInitScript(() => addEventListener('DOMContentLoaded', () => {
      const sheet = new CSSStyleSheet();
      sheet.replaceSync('@font-face { font-family: "Odd font"; src: local("Arial"), local("Liberation Sans"), local("DejaVu Sans"); size-adjust: 200% }');
      document.adoptedStyleSheets = [...document.adoptedStyleSheets, sheet];
      // Text uses it, as on a real site: Firefox drops loaded fonts early in its first visit after a start, and loads only used ones again.
      const text = document.body.appendChild(document.createElement('p'));
      text.textContent = 'Odd font';
      text.style.cssText = 'position: absolute; top: 0; opacity: 0; font-family: "Odd font"';
    }));
    const errors = [], beacons = [];
    page.on('pageerror', e => errors.push(e.message));
    page.on('response', r => { if (/edgeperf/.test(r.url()) && r.request().method() === 'POST') beacons.push(r.status()); });
    const response = await page.goto(url, { waitUntil: 'load' });
    await page.waitForFunction(() => window.UIkit && window.UIkit._initialized !== false && document.querySelector('.uk-slideshow-items .uk-active'), null, { timeout: 8000 }).catch(() => {});
    await page.waitForTimeout(500 + wait);
    const seen = await page.evaluate(() => {
      const uikit = [...document.scripts].find(s => /\/uikit(\.min)?\.js/.test(s.src));
      const images = [...document.querySelectorAll('.tm-page img')];
      const box = document.querySelector('.uk-slideshow-items').getBoundingClientRect();
      return {
        defer: uikit.defer, beacon: !!document.getElementById('edgeperf-beacon'), preinit: !!document.getElementById('edgeperf-preinit')?.sheet, // no sheet when a Content-Security-Policy blocks it
        odd: [...document.fonts].some(f => /Odd font/.test(f.family) && f.status === 'loaded'),
        first: images[0].getAttribute('fetchpriority'), firstLazy: images[0].loading, last: images[images.length - 1].loading,
        slide: !!document.querySelector('.uk-slideshow-items .uk-active'), height: Math.round(box.height), loaded: images[0].naturalWidth > 0,
        label: document.querySelector('.uk-slideshow-items > *').getAttribute('aria-label'), // "1 of 3", in the theme's words or in UIkit's
      };
    });
    check(`${name}: page answers 200`, response.status() === 200, response.status());
    check(`${name}: no script error`, errors.length === 0, errors);
    check(`${name}: slideshow works`, seen.slide && seen.height > 100 && seen.loaded, seen);
    // The slideshow must still answer to the visitor.
    await page.evaluate(() => window.UIkit.slideshow('.uk-slideshow').show(1));
    await page.waitForTimeout(900);
    check(`${name}: slideshow moves`, await page.evaluate(() => document.querySelector('.uk-slideshow-items').children[1].classList.contains('uk-active')));
    await context.close();
    return { seen, beacons };
  }

  for (const [size, viewport] of Object.entries(sizes)) {
    const first = await visit(`first visit, ${size}`, viewport, 3500);
    check(`first visit, ${size}: measures`, first.seen.beacon && first.seen.odd, first.seen);
    check(`first visit, ${size}: report stored`, first.beacons.length === 1 && first.beacons[0] === 204, first.beacons);
  }
  for (const [size, viewport] of Object.entries(sizes)) {
    const { seen, beacons } = await visit(`next visit, ${size}`, viewport, 0, 300);
    check(`next visit, ${size}: scripts deferred, layout prepared`, seen.defer && seen.preinit, seen);
    // Under a Content-Security-Policy this also shows that the plugin's listener for the labels was let run.
    check(`next visit, ${size}: UIkit has the theme's labels, though the theme's script came 300 ms late`, seen.label?.endsWith(mark), seen);
    check(`next visit, ${size}: largest image first, last one lazy`, seen.first === 'high' && seen.firstLazy !== 'lazy' && seen.last === 'lazy', seen);
    check(`next visit, ${size}: nothing left to report`, beacons.length === 0, beacons);
  }
  return JSON.stringify(results);
}
