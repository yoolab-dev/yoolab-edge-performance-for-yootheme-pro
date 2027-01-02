# Changelog

## [Unreleased]

### Added

- **The administration in Brazilian Portuguese, Spanish and German.** *Settings → Edge Performance* on WordPress, the plugin's
  options on Joomla, the plugin's messages, the suggested text for the privacy policy and the installer's messages now follow
  the administrator's language. Other kinds of Portuguese, Spanish and German use the same texts where the plugin reads them
  itself; every other language stays in English, and so does the log. Visitors' pages do not change and read no language file.

### Changed

- The column *Path* of the learned pages is now called *Page path*.

## 0.3.2 — 2026-12-31

### Changed

- **Joomla 5.4.12 is accepted again.** The minimum is now the latest patch of every line that Joomla still maintains: today
  5.4.12 on Joomla 5 and 6.2.2 on Joomla 6. WordPress stays at 7.2. Version 0.3.1 asked for Joomla 6.2.2 and so left every
  Joomla 5 site without updates. A site below the minimum of its line keeps the plugin it has and gets no more updates, security
  fixes included, until it updates Joomla; the installer says which version the site runs and which one it needs.
- The code is now checked against WordPress's and Joomla's own code, on both Joomla lines, and for functions they have
  deprecated; it was checked against signatures written by hand. Where Joomla promises less than those signatures did, the
  code now checks what it gets. Nothing changes on your site.
- Development: the unit tests are now tested themselves. `composer mutate` puts some 2300 small faults into the core and the
  update notice, one at a time, and fails when the tests notice fewer than 91 % of them. Nothing changes on your site.
- Development: a deprecation or a notice now fails the unit tests on every PHP, not only on the newest one, and the images of
  the test lab get their updates like every other dependency. Nothing changes on your site.

### Fixed

- **The largest image of a page could load late when it was also a link to its own file** (a lightbox, a download link). The
  plugin took the link for the image, so the image itself got `loading="lazy"`. The image now gets the priority hint, and only
  the images after it load lazily.
- WordPress: a report without a body, which another plugin can send from PHP, is refused like any empty report (status 400). It
  ended in status 500 and an error in the PHP log.
- **A screen reader could name a slideshow's arrows, the menu button and other controls in English on a site in another
  language.** YOOtheme gives UIkit the site's words for them when UIkit starts. With the scripts deferred, UIkit sometimes
  started first, always so when the theme's script arrived late, and kept its own English names. The names are now the
  theme's, however the scripts arrive.
- **The Tab key stopped on links that were not there yet**: a slideshow's arrows and the menu button, in the moment before
  UIkit draws their icon. Nothing showed where the focus was, and a screen reader read a link without a name. Until they are
  drawn, these links are now out of reach of the keyboard and of screen readers. Nothing moves on the page.

## 0.3.1 — 2026-12-30

### Changed

- **WordPress 7.2 or Joomla 6.2.2 is now required**, the latest versions today (it was WordPress 6.7 and Joomla 5.4). A site on an
  older version keeps the plugin it has and gets no more updates, security fixes included, until it updates its CMS. Neither CMS
  installs this version on an older one.

### Fixed

An update that stops halfway can leave the plugin with a file missing or cut short. Visitors were meant to notice nothing, but
some files did more damage. Installing the plugin again repairs all of these cases.

- **Joomla: the plugin's options ended in an error 500**, so its switches could not be reached. They open and can be saved now.
- **Joomla: the whole site ended in an error 500**, the administrator area too, when the plugin's main file was the damaged one. The
  site now goes on without the plugin.
- **WordPress: the whole site went down**, the dashboard too, when the file that looks for updates was cut short. The site now goes on,
  and the dashboard says that the plugin could not start and what repairs it.
- **WordPress: the settings screen stopped halfway** without a reason. The dashboard now shows a notice instead.
- Joomla: the line in the PHP error log names the damaged file.

## 0.3.0 — 2026-12-30

### Changed

- **WordPress 6.7 or newer is required** (it was 6.4).
- **Joomla 5.4 or newer is required.** Older versions no longer get security fixes; the installer now refuses them.
- WordPress suggests a text about the plugin for your privacy policy (*Settings → Privacy → Policy Guide*), and the README says
  what is measured, what is kept and for how long.
- **Author:** Yoolab (https://yoolab.dev, hello@yoolab.dev) in the plugin headers and the licence. Nothing changes on your site.

### Fixed

- **Pages could lose their style after the plugin was deleted.** Pages stored by a page cache kept a link to a stylesheet that
  went with the plugin, for as long as the cache kept them. Deactivating the plugin now empties LiteSpeed Cache, FlyingPress and
  WP Rocket, and uninstalling it on Joomla empties Joomla's page cache. Another cache: empty it before you delete the plugin.
- **Joomla with a strict Content-Security-Policy:** the browser blocked the plugin's script and style, so the plugin learned
  nothing. They now carry the nonce of *System - HTTP Headers*.
- **One unusual font no longer costs the whole measurement.** On a site with a very narrow or very wide font, the
  report was refused: the page was measured again and again, and nothing was kept.
- **Joomla sites in several languages:** a stored page in another language than the default one kept its old version after a visit
  had measured it, until the page cache expired. It is now renewed at once.
- **WordPress networks (multisite):** deactivating and deleting the plugin cleaned only one site. Now every site is cleaned.
- Joomla can show when an update fixes a vulnerability.

## 0.2.0 — 2026-12-29

### Changed

- **PHP 8.4 or newer is now required** (it was 8.3). A site on PHP 8.3 keeps the version it has and gets no further
  updates: raise PHP first. Neither CMS installs this version on an older PHP.

### Added

- **Notice of new versions.** WordPress: the plugins screen shows new releases, with WordPress's own "update now" and
  automatic updates (off until you turn them on). Joomla: new releases appear under *System → Update → Extensions*.
  The downloaded file must match the checksum of the release, or nothing is installed. Versions up to 0.1.8 do not
  look for updates: install this one by hand, once.
- Each release comes with a list of what is inside it (SBOM, CycloneDX format).

### Fixed

- **A fault in the plugin no longer takes the page down.** Whatever fails (a damaged database table, an interrupted
  update, another plugin's filter), visitors get the page without the optimisations, and the PHP error log gets one
  line that names the fault. Running out of memory or time cannot be caught this way.
- **Joomla: the largest image was often taken for "not an image"** when the first visit came before YOOtheme had
  stored its resized copy, and stayed without priority for 30 days. *Reset learned data* (tab *Learned*) after the
  update measures the pages again at once.

## 0.1.8 — 2026-12-29

### Security

- **WordPress 6.4 to 6.9: an author could make a page run JavaScript** (stored cross-site scripting). The plugin
  rewrites image tags; a prepared text in an image's attributes, which these WordPress versions let contributors and
  authors save, made it turn that text into an attribute such as `onerror`. WordPress 7.0 and newer, and Joomla's text
  filter, already change such text before it reaches the plugin. The plugin now reads tags by the rules of the HTML
  standard first. Affects versions up to 0.1.7. **Update; if you cannot, update WordPress to 7.0 or newer.**

## 0.1.7 — 2026-12-28

### Fixed

- **A page could come out blank** when one tag was about 1 MB or longer, for example a picture pasted into the text
  instead of uploaded (its data then sits inside the page). PHP's pattern engine gives up on such a tag, and the plugin
  printed its empty answer. The plugin now serves such a page unchanged, without its optimisations.
- **Slideshow waits for its first image**: the wait also ended early when a lazy-load plugin's placeholder is a file
  (a3 Lazy Load), or, in Firefox, when the placeholder's load event arrived after the real URL was set.

### Security

- Anyone can send a measurement, because visitors are anonymous. A forged one could replace what the plugin had
  already learned (a page's main image, the header height, the fonts) and make the cache plugin drop that page again
  and again. Learned values now stay until they are due to be measured again, after 30 days (the header height is
  measured once); "reset" on the settings page still clears them at once: use it after changing the header.

## 0.1.6 — 2026-12-28

### Fixed

- **Slideshow waits for its first image** together with a lazy-load plugin (seen with LiteSpeed Cache): the plugin's
  placeholder counted as the first image, so the wait ended at once. The slideshow's images are now marked
  `data-no-lazy="1"`, and the script no longer takes a placeholder for the image.

## 0.1.5 — 2026-12-28

### Added

- Option **Slideshow waits for its first image** (`hold_slideshow`, off by default): in a slideshow at the top of
  the page, the other slides' images and the autoplay wait until the first image has loaded. UIkit otherwise loads
  the neighbouring slides at the same time, and the autoplay may leave the first slide before its image is there.

## 0.1.4 — 2026-12-27

### Added

- Option **Wait for the first section** (`hold_paint`, off by default): the browser paints only once the first
  section's HTML has arrived (`<link rel="expect" blocking="render">`). It removes an intermittent layout shift on
  pages with galleries that also happens without this plugin. Firefox 159 ignores it.

### Changed

- The plugin is now named **Yoolab Edge Performance for YOOtheme Pro** (Joomla: *System - Yoolab Edge Performance for
  YOOtheme Pro*). Folder, settings and learned data keep their names, so it updates in place.

## 0.1.3 — 2026-12-24

### Fixed

- WordPress in a subfolder (`example.com/blog`), in its own directory, or with a moved `wp-content`: the
  theme stylesheet was not found, so size-matched fallback fonts, font preload and the `uk-margin` row
  spacing silently did nothing. URLs are now mapped through `content_url()`.
- Right-to-left sites: the RTL theme stylesheet (`theme.N.rtl.css`) was not recognised, with the same effect.

### Changed

- **Minimum YOOtheme Pro is now 5.0.60**, the first 5.0.x without CVE-2026-154967 (remote code execution in
  YOOtheme itself). It is a declared requirement: the plugin does not refuse to run on older versions.
- **Requires PHP 8.3 or newer** (was 8.1). PHP 8.1 is out of support and 8.2 ends on 2026-12-31. WordPress refuses to activate the plugin on older PHP (`Requires PHP`); on Joomla the installer now refuses to install or update it there.
- **Author:** now stated in the WordPress plugin header and the
  Joomla manifest, which showed no author before.

## 0.1.2 — 2026-12-11

- Layout pre-initialisation for always-stacked grids (`uk-child-width-1-1`, no responsive widths, no
  masonry/parallax): the grid and item classes UIkit would add are written on the server, so the items
  no longer move down when UIkit runs. Lab: Joomla Woolberry /about/stories desktop CLS 0.039 → 0.001
  (a shift the theme had even without this plugin), Greenfield team page 0.025 → 0.009; no page worse.
- Lists with `uk-margin` that wrap (filter subnavs, button rows) keep their row spacing before UIkit runs:
  a row gap equal to the theme's `.uk-margin-small-top`, read from theme.css, until UIkit marks the rows.
  Lab: Greenfield /match/ desktop CLS 0.035 → 0.012.

## 0.1.1 — 2026-12-11

- **Licence:** MIT instead of GPL-2.0-or-later. Release 0.1.0 keeps its GPL-2.0-or-later grant.
- Purges held back by the 10-minute throttle are no longer dropped: they are queued and run once the
  window ends (WordPress: one wp-cron event, `edgeperf_purge_pending`; Joomla: the first beacon request
  after the window). The queue keeps at most 200 pages and turns into one full purge beyond that.
  Joomla now also retries a held-back full purge.
- New log event `cache.purge_deferred` (scope, count, queue size, due time) for every held-back purge.
- Reproducible packages: the same commit builds byte-identical zips (file times from the last
  commit, UTC, sorted entries).
- Verified against the real LiteSpeed Cache 7.9.4 on OpenLiteSpeed: per-page and full purge, throttle,
  wp-cron catch-up, optimiser exclusions in defer and delay modes.

## 0.1.0 — 2026-12-11 (WordPress and Joomla)

- Deferred UIkit/theme scripts with server-side pre-initialisation of UIkit geometry.
- Beacon that learns the LCP image and the header offset per viewport class; public, validated REST
  endpoint with a site-wide write budget.
- LCP image priority and lazy-loading after the LCP.
- Metric-matched fallback fonts (size-adjust / ascent / descent measured by the beacon on desktop),
  published as a content-addressed copy of theme.css; removes font-swap layout shift (on by default).
- Optional font preload (off by default).
- Settings screen (switches, learned data, reset); settings saved in an option, `edgeperf_settings`
  filter still wins.
- Page-cache integration: LiteSpeed Cache, FlyingPress and WP Rocket are purged per page when its LCP
  changes, and fully (throttled to once per 10 min) when offsets or font metrics change; our scripts and
  the LCP image are marked so their optimisers leave them alone.
- Daily cleanup of unused published stylesheets; uninstall removes all stored data.
- Joomla 5/6 system plugin: same optimisations, options screen with learned data and reset, beacon via
  com_ajax, profile in `#__edgeperf_store`, Joomla page-cache purge (per page and full).
- Hardening from the pre-release security review: report paths limited to plain URL paths (no dot or
  empty segments, query, fragment, encoded dot/slash); font metrics limited to realistic ranges and
  ignored when far from an established median; published stylesheets rounded to whole percent and
  capped at 100 copies; each page purged at most once per 10 minutes.
