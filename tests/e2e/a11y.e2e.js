// What a visitor reaches with the keyboard and with assistive technology. The plugin changes how the page loads; that must
// add nothing to what axe finds and must leave the walk with the Tab key as it is. run.sh runs this twice on the same page:
// with the plugin off (MODE without: the measure; what is wrong there is the theme's or the content's, and is only told),
// then with it on (MODE with: compared with that measure, and looked at once more before the deferred scripts ran).
// UIkit names its elements (aria-label) with the labels the theme gives it: those must be the same ones with the plugin on.
// run.sh fills SITE, URL, WANTED, MODE and what the first run saw; axe-core is the file axe.min.js beside the runner.
async main => {
  const site = 'SITE', url = 'URL', mode = 'MODE', before = BEFORE_JSON;
  const ours = '[id^="edgeperf-"], [data-edgeperf]'; // on the page only while the plugin works
  const held = /\/(uikit[^/]*|theme|custom)\.js/; // the scripts the plugin defers: kept back, the page is as a visitor has it before they ran
  const late = /\/theme\.js/; // the theme's script: one at a time, it is let through 300 ms after the script before it ran, when UIkit has started without it
  // Known defects: a selector for their elements. What is wrong with those is told in every run and not counted.
  // None today: `:not(*)` matches nothing. Take an element out of the list when the plugin has dealt with it.
  const known = ':not(*)';
  // The theme hands UIkit its labels in window.yootheme.theme.i18n (YOOtheme Pro 5.0.60: an internal, and where the plugin
  // reads them too). Here each one gets this mark, so that in any language a label of the theme never reads like UIkit's own.
  const mark = ' (theme)';
  const sizes = { desktop: { width: 1280, height: 800 }, mobile: { width: 390, height: 800 } };
  const results = [], notes = [], seen = {};
  const check = (name, pass, detail = '') => results.push({ name: `${site} ${name}`, pass: !!pass, detail: pass ? '' : JSON.stringify(detail) });
  const browser = main.context().browser();
  // A runner that quietly falls back to Chrome would record a test that never ran.
  const agent = await main.evaluate(() => navigator.userAgent);
  check('runs in WANTED', (/Firefox\//.test(agent) ? 'firefox' : /Chrome\//.test(agent) ? 'chrome' : 'webkit') === 'WANTED', agent);
  // Asked by the clock: WebKit draws no frame, and so answers no question tied to one, while deferred scripts are kept back.
  const until = (page, timeout, test, value) => page.waitForFunction(test, value, { timeout, polling: 20 }).then(() => true, () => false);

  // A new visitor's page, with axe-core in it. Not as a script element: a Content-Security-Policy does not stop this.
  // Kept back, the deferred scripts wait for release(): all at once, or one at a time, each after the one before it ran and
  // the page had the time to draw, as on a slow connection. That order is the same in every run; left alone, chance decides.
  async function open(viewport, keep) {
    const context = await browser.newContext({ viewport });
    await context.addInitScript({ path: 'axe.min.js' });
    await context.addInitScript(mark => {
      let theme;
      const marked = data => { for (const labels of Object.values(data?.i18n ?? {})) for (const key in labels) if (typeof labels[key] === 'string') labels[key] += mark; return data; };
      window.yootheme = { get theme() { return theme; }, set theme(data) { theme = marked(data); } };
    }, mark);
    const page = await context.newPage();
    const errors = [], kept = [];
    let through = !keep;
    page.on('pageerror', e => errors.push(e.message));
    if (keep) await page.route(held, route => through ? route.continue() : kept.push(route));
    const release = async slowly => {
      through = !slowly;
      for (let ran = 0; kept.length; ran++) {
        const route = kept.shift();
        if (slowly && late.test(route.request().url())) await page.waitForTimeout(300);
        await route.continue().catch(() => {});
        if (slowly) {
          await until(page, 3000, ([source, n]) => [...document.scripts].filter(s => new RegExp(source).test(s.src) && s.dataset.e2eRan).length > n, [held.source, ran]);
          await page.evaluate(() => new Promise(done => { requestAnimationFrame(() => requestAnimationFrame(done)); setTimeout(done, 100); }));
        }
      }
      through = true;
    };
    await page.goto(url, { waitUntil: keep ? 'commit' : 'load' });
    // Parsed and styled, the deferred scripts not there yet. A page that still waits for them here does not defer them.
    const there = !keep || await until(page, 5000, () => document.readyState === 'interactive' && [...document.querySelectorAll('link[rel="stylesheet"]')].every(l => l.sheet));
    if (keep) await page.evaluate(source => { for (const s of document.scripts) if (new RegExp(source).test(s.src)) s.addEventListener('load', () => { s.dataset.e2eRan = 1; }); }, held.source);
    return { context, page, errors, release, there };
  }

  // UIkit sets its elements up over some frames: finished is the page that has not changed for a tenth of a second.
  async function finished(page) {
    await until(page, 8000, () => document.readyState === 'complete' && window.UIkit && window.UIkit._initialized !== false);
    await page.evaluate(() => new Promise(done => {
      const finish = () => { observer.disconnect(); done(); };
      const observer = new MutationObserver(() => { clearTimeout(quiet); quiet = setTimeout(finish, 100); });
      let quiet = setTimeout(finish, 100);
      observer.observe(document.documentElement, { subtree: true, childList: true, attributes: true });
      setTimeout(finish, 3000);
    }));
  }

  // The element that has the focus: its number on this page, what it is, how the focus shows on it.
  const focused = page => page.evaluate(known => {
    const el = document.activeElement;
    if (!el || el === document.body || el === document.documentElement) return null;
    const stops = window.e2eStops ??= [];
    const n = stops.includes(el) ? stops.indexOf(el) : stops.push(el) - 1;
    const style = getComputedStyle(el), box = el.getBoundingClientRect();
    const name = (el.getAttribute('aria-label') || el.textContent || el.getAttribute('title') || '').trim().replace(/\s+/g, ' ').slice(0, 40);
    return {
      n, known: el.matches(known), tag: el.localName, name, href: el.getAttribute('href') ?? '',
      ring: [style.outlineStyle, style.outlineWidth, style.outlineColor, style.outlineOffset, style.boxShadow].join(' '),
      shown: box.width > 0 && box.height > 0 && el.checkVisibility({ opacityProperty: true, visibilityProperty: true }) && style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0,
    };
  }, known);
  const what = s => `${s.tag} "${s.name}"${s.href && ` ${s.href}`}`;

  // Tab, on a page that was just loaded, until the focus leaves the page or is back at the first element. Once per page:
  // a second walk does not start at the top again in every browser.
  async function walk(page) {
    const stops = [];
    let end = 'no end after 100 elements';
    while (stops.length < 100) {
      await page.keyboard.press('Tab');
      await until(page, 500, n => (window.e2eStops ?? [])[n] !== document.activeElement, stops.at(-1)?.n ?? -1); // Firefox moves the focus a moment after the key
      const stop = await focused(page);
      if (!stop || stop.n === stops[0]?.n) { end = ''; break; }
      if (stops.some(s => s.n === stop.n)) { end = `after ${what(stops.at(-1))} the focus is on ${what(stop)} again`; break; }
      stops.push(stop);
    }
    return { stops, end };
  }

  // axe-core, every rule. A finding is named by its rule and by the place of its element: tag names from the body down, each
  // with its number among the siblings of that tag. Scripts and styles that the plugin adds do not move that place.
  const audit = page => page.evaluate(async known => {
    const place = el => {
      const steps = [];
      for (let node = el; node.parentElement && node !== document.body; node = node.parentElement) {
        steps.unshift(`${node.localName}:${[...node.parentElement.children].filter(c => c.localName === node.localName).indexOf(node) + 1}`);
      }
      return steps.join(' ');
    };
    const found = await window.axe.run(document, { resultTypes: ['violations'], elementRef: true });
    return {
      rules: found.passes.length + found.violations.length,
      violations: found.violations.flatMap(v => v.nodes.map(node => ({
        rule: v.id, impact: v.impact, help: v.help, at: node.element ? place(node.element) : node.target.join(' '), html: node.html.replace(/\s+/g, ' ').slice(0, 120),
        known: !!node.element?.matches(known),
      }))),
    };
  }, known);
  // Every label on the page, in its order: the ones UIkit gave, from the theme or its own, and the ones written in the HTML.
  const labels = page => page.evaluate(() => [...document.querySelectorAll('[aria-label]')].map(el => `${el.localName}: ${el.getAttribute('aria-label')}`));
  const alike = (now, was) => JSON.stringify(now) === JSON.stringify(was);
  const apart = (now, was) => now.length === was.length && now.every(l => was.includes(l)) ? { 'another order, without the plugin': was, 'with it': now }
    : { 'only without the plugin': was.filter(l => !now.includes(l)), 'only with it': now.filter(l => !was.includes(l)) };
  const added = (now, was) => now.filter(v => !was.some(w => w.rule === v.rule && w.at === v.at));
  const told = list => list.map(v => `${v.rule} (${v.impact}): ${v.html}`);

  for (const [size, viewport] of Object.entries(sizes)) {
    const was = before?.[size];

    if (mode === 'with' && held) {
      // Before the deferred scripts ran: the page is there and can be used, UIkit has not set anything up yet.
      const name = `with the plugin, ${size}, before its deferred scripts ran`;
      const { context, page, release, there } = await open(viewport, true);
      check(`${name}: the page is there, UIkit is not`, there && await page.evaluate(() => !window.UIkit), 'the page waits for the scripts: they are not deferred');
      if (there) {
        const { stops, end } = await walk(page);
        const hidden = stops.filter(s => !s.shown), more = added((await audit(page)).violations, was.violations);
        await release();
        await finished(page);
        // What Tab reached must still take the focus on the finished page, as a stop of Tab or, in a group, of the arrow keys:
        // a visitor never lands on something that then goes away.
        const stays = await page.evaluate(() => (window.e2eStops ?? []).map(el => {
          if (!el.isConnected || !el.checkVisibility({ visibilityProperty: true })) return false;
          el.focus({ preventScroll: true });
          return document.activeElement === el;
        }));
        check(`${name}: nothing holds the focus`, end === '', end);
        check(`${name}: the focus shows on each element`, hidden.every(s => s.known), hidden.filter(s => !s.known).map(what));
        check(`${name}: Tab reaches only what the finished page lets the keyboard reach`, stops.every(s => stays[s.n]), stops.filter(s => !stays[s.n]).map(what));
        check(`${name}: nothing more for axe than without the plugin`, more.every(v => v.known), told(more.filter(v => !v.known)));
        const named = await labels(page);
        check(`with the plugin, ${size}, its deferred scripts released together: every label is the one of the page without the plugin`, alike(named, was.labels), apart(named, was.labels));
        if (hidden.some(s => s.known) || more.some(v => v.known)) {
          const empty = hidden.filter(s => s.known).map(what).join(', ') || 'none';
          const rules = [...new Set(more.filter(v => v.known).map(v => `${v.rule} (${v.impact})`))].join(', ') || 'nothing';
          notes.push(`${name}: known, empty until UIkit ran, yet Tab reaches them and no focus shows: ${empty}; more for axe: ${rules}`);
        }
      }
      await release();
      await context.close();
    }

    // The finished page. With the plugin, its deferred scripts came one at a time.
    const name = `${mode} the plugin, ${size}`;
    const { context, page, errors, release } = await open(viewport, mode === 'with' && held);
    await release(true);
    await finished(page);
    const marks = await page.evaluate(selector => document.querySelectorAll(selector).length, ours);
    const { stops, end } = await walk(page);
    const found = await audit(page);
    const named = await labels(page);
    check(`${name}: the page ${mode === 'with' ? 'carries the plugin\'s work' : 'carries nothing of the plugin'}`, mode === 'with' ? marks > 0 : marks === 0, marks);
    check(`${name}: axe looked at the page`, found.rules > 0, found.rules);
    check(`${name}: the walk with Tab has an end, nothing holds the focus`, end === '' && stops.length > 0, end || 'no element takes the focus');
    check(`${name}: no script error`, errors.length === 0, errors);
    if (mode === 'with') {
      // The same elements: the same tag, target and name. The name of a known element is told, not counted.
      const same = stops.length === was.stops.length && stops.every((s, n) => s.tag === was.stops[n].tag && s.href === was.stops[n].href && (s.known || s.name === was.stops[n].name));
      const look = s => `${s.shown ? 'shown' : 'not shown'}, ${s.ring}`;
      const other = same ? stops.filter((s, n) => look(s) !== look(was.stops[n])) : [];
      const renamed = same ? stops.filter((s, n) => s.name !== was.stops[n].name) : [];
      check(`${name}: Tab reaches the same elements in the same order as without the plugin`, same, { without: was.stops.map(what), with: stops.map(what) });
      check(`${name}: the focus shows on each element as without the plugin`, other.length === 0, other.map(s => `${what(s)}: ${look(s)}`));
      check(`${name}: nothing more for axe than without the plugin`, added(found.violations, was.violations).length === 0, told(added(found.violations, was.violations)));
      check(`${name}: every label is the one of the page without the plugin, though the theme's script came 300 ms after UIkit's`, alike(named, was.labels), apart(named, was.labels));
      if (renamed.length) notes.push(`${name}: known, named by UIkit and not by the theme when the theme's script comes after UIkit's: ${renamed.map(s => `${what(s)} (without the plugin: "${was.stops[stops.indexOf(s)].name}")`).join(', ')}`);
    } else {
      const rules = {};
      for (const v of found.violations) rules[v.rule] = { ...v, times: (rules[v.rule]?.times ?? 0) + 1 };
      for (const v of Object.values(rules)) notes.push(`${name}: axe, ${v.rule} (${v.impact}), ${v.times} times: ${v.help}`);
      for (const s of stops.filter(s => !s.shown)) notes.push(`${name}: the focus does not show on ${what(s)}`);
      // The fix for late labels reads that internal: when YOOtheme moves it, this fails first, and the plugin must follow.
      check(`${name}: the theme's labels reach UIkit from window.yootheme.theme.i18n, where the plugin reads them`, named.some(l => l.endsWith(mark)), named);
      seen[size] = { stops: stops.map(({ tag, name, href, ring, shown }) => ({ tag, name, href, ring, shown })), violations: found.violations.map(({ rule, at }) => ({ rule, at })), labels: named };
    }
    await context.close();
  }
  return JSON.stringify({ results, notes, seen });
}
