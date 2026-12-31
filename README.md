# Yoolab Edge Performance for YOOtheme Pro

Makes YOOtheme Pro sites paint sooner without breaking their layout. Open source (MIT).

**Website:** [yoolab.dev/plugins/edge-performance](https://yoolab.dev/plugins/edge-performance/) · **Guide:** [yoolab.dev/docs/edge-performance](https://yoolab.dev/docs/edge-performance/)

**Versions:** see [`CHANGELOG.md`](CHANGELOG.md). Spec: [`docs/spec.md`](docs/spec.md).
Evidence (lab measurements): [`docs/results/`](docs/results/).

## What it does

YOOtheme Pro loads UIkit and its theme scripts as render-blocking JavaScript. Deferring them naively makes
the page jump (CLS up to 0.98), because UIkit sizes many components only from JS. This plugin:

1. **Learns** from real visits: a small inline script reports the page's LCP image and the header offset
   UIkit computed, per viewport class (mobile < 960 px, desktop). No cookies, no user data.
2. **Defers** UIkit, icons, `theme.js` and `custom.js`, and writes UIkit's initial geometry into the HTML
   (slideshows, grids, viewport heights, icons, drops/modals), so the first paint already looks final.
   A page whose layout needs the header offset stays untouched until that offset is learned.
3. **Loads the LCP image first**: `fetchpriority="high"` on the measured LCP, `loading="lazy"` on every
   image after it (removing YOOtheme's own hint when it points at the wrong image).

4. **Stops font swaps from moving text**: while web fonts load, text uses Arial scaled to the web font's
   measured width and line metrics (`size-adjust`, `ascent-override`), served as a copy of theme.css in
   `uploads/edgeperf/` (WordPress) or `media/edgeperf/` (Joomla). No extra download.

Three switches are **off by default**; measure before enabling them:

- **Font preloading** helped one lab site and hurt another.
- **Wait for the first section** holds the first paint until the first section's HTML has arrived. It stops
  galleries from resizing when the browser paints a half-received page; the first paint comes a little later.
- **Slideshow waits for its first image**: the other slides and the autoplay wait until the first image has
  loaded (15 s at most), so the images do not share a slow connection. A click, a key or a drag ends the wait.
  Applies to slideshows in the first section, or holding the measured LCP image, whose first slide is an image.
  Not covered: panel and overlay sliders, slideshows driven by scrolling (parallax), and a first slide with video.

## Requirements

YOOtheme Pro 5.0.60 or newer (5.0.x) as the active theme: older versions have a known remote code
execution hole (CVE-2026-154967) in YOOtheme itself; WordPress 7.2+, or Joomla 5.4.12+ on Joomla 5 and 6.2.2+ on Joomla 6;
PHP 8.4+, MySQL/MariaDB on Joomla. Without YOOtheme Pro the plugin is inert. Each release needs the latest WordPress, or the
latest patch of a Joomla line that Joomla still maintains, on the day it came out; a site on an older CMS keeps the plugin it
has and gets no updates until the CMS is updated.

## Updates

New releases show up where the CMS lists updates. For that, the site asks this repository on GitHub for a small file
with the newest version (WordPress: together with its own update check, twice a day). GitHub sees the server's IP
address, as with any request; the site's address is not sent. The downloaded zip must match the checksum in that
file. WordPress in a network (multisite): activate the plugin for the network, or the network admin sees no notice.

## Settings

**Settings → Edge Performance** (administrators only): the feature switches, what has been learned
(header offsets, font metrics, LCP image per page) and **Reset learned data**. Saving or resetting purges
the page cache.

The filter `edgeperf_settings` receives the saved values and wins over them (for code-managed sites):

```php
add_filter('edgeperf_settings', fn (array $v) => ['font_preload' => false] + $v);
```

Stored data: options `edgeperf_profile` (not autoloaded) and `edgeperf_settings`, published stylesheets
in `uploads/edgeperf/` (deleted after 30 days unused, by a daily wp-cron task). Uninstalling the plugin
removes all of it, on every site of a network.

## Privacy

Nothing that identifies a visitor is stored: no cookie, no IP address, no browser name.

- **Sent:** while something about a page is still unknown, the visitor's browser reports once to your own site: the page's
  address without the query (`/news/`), narrow or wide window, the file name of the largest image, the header height, and the
  names and measures of the web fonts.
- **Kept on your site:** those values, for the last 1000 pages, each with the time of the measurement. They are measured again
  after 30 days, and go with *Reset learned data* or with the plugin.
- **Kept in the browser:** a note in the session storage that the page was measured (`edgeperf:/news/:m`), until the tab is closed.

*Learn from visits* off: none of this happens. WordPress shows a text for your privacy policy under **Settings → Privacy →
Policy Guide**.

## Joomla

Install `edgeperf-joomla-<version>.zip` and enable **System - Yoolab Edge Performance for YOOtheme Pro**. Its
options hold the same switches and, on the *Learned* tab, what visits taught the site and a reset (super
users only, CSRF token checked).

- Beacon endpoint: `index.php?option=com_ajax&group=system&plugin=edgeperf&format=raw` (POST only).
- Stored data: table `#__edgeperf_store` (profile, write budget, timestamps), published stylesheets in
  `media/edgeperf/` (unused copies deleted after 30 days, checked at most daily on a beacon request).
  Uninstalling drops the table and the files, and empties Joomla's page cache.
- **Content-Security-Policy:** with the nonce of *System - HTTP Headers* on, the plugin's inline scripts and style carry it.
- **System - Page Cache:** the entry of a page whose LCP changed is removed, in every language; offsets or font metrics
  changes clear the page cache (at most once per 10 minutes); saving the plugin options clears it. If
  another plugin adds parts to the page-cache key, that page's entry is not found and simply expires
  (15 minutes by default).

## Development

```bash
composer install && npm ci   # npm: the type checker and axe-core for the browser tests, nothing of it is shipped
composer check        # Pint, PHPStan level 10, TypeScript check of the scripts, Pest and node tests;
                             # a deprecation or a notice fails the unit tests, on every PHP
composer mutate              # do the unit tests notice a wrong core? About two minutes, see below
bin/build.sh all 0.0.0-dev   # dist/: both zips, their update files, SBOMs and SHA256SUMS
tests/e2e/lab/setup.sh       # WordPress, Joomla 6 and 5.4 with YOOtheme Pro (needs its zips); two more on the newest PHP
tests/e2e/run.sh             # a page's life in a browser, the keyboard and axe-core without and with the plugin, then
                             # injected faults; PHP must report nothing about the plugin
tests/e2e/caches.sh          # LiteSpeed Cache and Joomla's page cache: learning, deactivating, deleting
tests/e2e/network.sh         # WordPress network: deactivating and deleting reach every site
tests/e2e/upgrade.sh         # published release → this one → a later one, through each CMS's updater
```

All commands are pinned to CPU cores 0-7 (`taskset`). Speed measurements: see `perf-lab/`.

PHPStan checks the code against the CMSs' own code, and a call to a function they have deprecated fails the check
(`phpstan/phpstan-deprecation-rules`). Signatures written by hand exist only for YOOtheme Pro, which is proprietary
(`stubs/yootheme.stub`), and for constants that each site sets itself.

- **WordPress:** `php-stubs/wordpress-stubs`, generated from WordPress's code. Its version is the WordPress version.
- **Joomla:** `composer analyse` first runs `bin/joomla-source.sh`, which downloads the official packages once (58 MB, refused
  unless their SHA-256 is the one pinned in the script) and keeps their `libraries/` in `vendor/joomla-cms/` (70 MB).
  The Joomla code is checked twice: against the newest line (`phpstan.neon`) and against the oldest one supported
  (`phpstan.joomla5.neon`), so an API that only one of them has is found.
- **At a release:** `composer require --dev php-stubs/wordpress-stubs:<the WordPress version>`, and the version and checksum of
  each Joomla line at the top of `bin/joomla-source.sh`, which says where Joomla publishes them. That script, the mutation
  runner and the tests of the update notice are the same files in every Yoolab plugin, generated from one source.

**Mutation testing.** `composer mutate` changes the core and the update notice one detail at a time (`>` becomes `>=`, a
call is removed) and runs the unit tests against each of some 2300 changes. The score is the share the tests noticed: 91 %
today, and a run below the minimum in `tests/mutation/settings` fails. When it falls, a change came without a test that
would notice it going wrong; the run names each change that got through. How to read it, and which ones are known to
stay: [`tests/mutation/README.md`](tests/mutation/README.md). It runs before every push of plugin code, and CI runs
it in its own job.

## Compatibility notes

- **Page caches (LiteSpeed Cache, FlyingPress, WP Rocket):** detected automatically. When a visit teaches
  something new, the affected cached page is purged (its LCP image), or every page (header offset, font
  metrics). Each page is purged at most once per 10 minutes, and the whole cache at most once per 10
  minutes; a purge held back by that limit runs when the 10 minutes end (WordPress: wp-cron; Joomla: the
  next visit's beacon). Other page caches: clear them after the first days of learning.
- **Before you delete the plugin:** cached pages link its copy of theme.css, which goes with it; a page left in a cache would
  lose its style. Deactivating the plugin (WordPress) empties the three caches above, and uninstalling it (Joomla) empties
  *System - Page Cache*. Empty any other cache yourself, after deactivating and before deleting: another plugin's, your
  host's, a CDN that stores pages. In a WordPress network this includes a cache plugin that is active on single sites only.
  A cache that keeps pages for more than 30 days needs the same now and then, because unused copies are deleted after that.
- **Their JS optimisers:** our scripts carry `data-edgeperf data-no-defer="1" data-no-optimize="1"
  data-cfasync="false"`, which LiteSpeed Cache and Cloudflare Rocket Loader honour; WP Rocket's delay JS
  is told to skip `data-edgeperf`; the LCP image and the images of a waiting slideshow carry
  `data-no-lazy="1"` (LiteSpeed, WP Rocket).
- **FlyingPress** has no API for exclusions: add the keyword `edgeperf` to *Delay JavaScript* exclusions
  and the LCP image file names (shown on the settings screen) to lazy-load exclusions.
- Other optimisers that defer or delay JS: exclude `uikit*.js`, `theme.js`, `#edgeperf-theme-labels`, `#edgeperf-beacon` and
  `#edgeperf-hold-slideshow`.

## License

MIT (GPL-compatible, so it can be combined with WordPress and Joomla); see `LICENSE`. Release 0.1.0
was published under GPL-2.0-or-later and stays available under it. YOOtheme Pro and UIkit are not
included; see `NOTICE`.

YOOtheme and YOOtheme Pro are trademarks of YOOtheme GmbH. This project is not affiliated with,
endorsed by or sponsored by YOOtheme GmbH; the name is used only to say what it works with.
