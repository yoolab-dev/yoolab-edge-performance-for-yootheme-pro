# Slideshow waits for its first image (`hold_slideshow`)

YOOtheme Pro 5.0.60 (UIkit 3.25.34) on WordPress 7.2 / PHP 8.4, Joomla 6.2.2, and Joomla 5.4.12 / PHP 8.3. Chrome 159 and
Playwright's Firefox 159, headless, local labs over plain HTTP. Development build after 0.1.4, option off and on; the
release checks below ran on the 0.1.5 packages.

## Speed

Lighthouse, mobile, `--throttling-method=devtools`, five interleaved off/on rounds, medians. Full-screen slideshow, five
photos, autoplay every 4 s. The lab connection is slow on purpose: the ratio matters, not the seconds.

| Page | LCP off | LCP on | Score off | Score on |
|---|---|---|---|---|
| WordPress, slide animation | 10.4 s | **5.3 s** | 64 | 71 |
| WordPress, push + Ken Burns, thumbnails, no arrows | 10.4 s | **5.3 s** | 69 | 75 |
| Joomla 6, no LCP learned for the page | 15.0 s | **6.5 s** | 64 | 67 |

LCP varied by at most 0.13 s within a column. FCP, CLS (at most 0.001) and TBT (at most 11 ms apart) did not move.

## Behaviour (`perf-lab/scripts/slideshow-hold.mjs`, first image delayed by 5 s)

| Case | Result, Chrome and Firefox |
|---|---|
| No interaction (three sites) | other slides requested at 5 s, second slide shown 4 s after that |
| Next slide clicked at 1.5 s | moves at once, never jumps back to the first slide |
| Dragged at 1.5 s | the next slide follows and its image loads |
| First image fails | hold ends at once, autoplay goes on |
| JavaScript off | first slide visible; the others are hidden without UIkit, as before |
| Autoplay off | only the images wait |
| Video in the second slide | held; the video itself is left to YOOtheme (`preload="none"`) |
| Video in the first slide, slideshow below the first section, slideshow in the header menu | page unchanged |
| Two slideshows in the first section | each waits for its own first image |

No script errors in any run, no PHP warnings in the logs.

## Release 0.1.5 packages

| Check | Result |
|---|---|
| 0.1.4 to 0.1.5 on WordPress 7.2, Joomla 6.2.2 and Joomla 5.4.12 + PHP 8.3 | still active, settings kept, new option off |
| Uninstall, same three sites | options or table and folders removed |
| Clean install on WordPress | active, page 200, new option off |
| Slideshow without interaction and with a click, Chrome and Firefox, WordPress and Joomla 6 | as in the table above |

## With LiteSpeed Cache's optimiser (after 0.1.5)

LiteSpeed Cache 7.9.5 on WordPress 7.2, CSS/JS combined and minified, image lazy load on. The lab server is Apache, so
the optimiser ran and LiteSpeed's server page cache did not.

**Defect in 0.1.5:** lazy load replaces an `<img>`'s URL with an inline placeholder, which is complete at once, so the
hold ended immediately and the slideshow left its first slide before the image was there. Slideshows with `<picture>`
(YOOtheme's default for JPEG and PNG) were not affected: the browser takes the URL from `<source>`. Those with a plain
`<img>` (for example WebP originals) were.

**Fix, two independent layers:** all images of a held slideshow carry `data-no-lazy="1"`, and the script ignores a
`data:` image whose real URL still waits in a `data-*src*` attribute.

| Check, Chrome and Firefox, `<picture>` and `<img>` pages | Result |
|---|---|
| JS delayed, deferred, or neither; lazy load on. JS delayed; lazy load off | other slides requested at 5 s, second slide 4 s after that |
| Click, drag, failed image, JavaScript off (JS delayed, lazy load on) | as in the table above |
| Second layer alone (`data-no-lazy` removed before LiteSpeed reads the page) | held until the real image has loaded or failed |

Lighthouse, same method, LiteSpeed on, option off and on, five interleaved rounds, medians:

| Page | LCP off | LCP on | Score off | Score on |
|---|---|---|---|---|
| `<picture>` | 14.0 s | **5.7 s** | 62 | 69 |
| `<img>` | 5.9 s | **5.3 s** | 70 | 75 |

The `<img>` page gains less because LiteSpeed's lazy load already keeps the neighbouring slides back. CLS stayed at 0.001.

With "JS delayed" or "deferred", YOOtheme's `consent.js` logs `Cannot read properties of undefined (reading 'consent')`.
It does so without this plugin too.

## Release 0.1.6 packages

| Check | Result |
|---|---|
| 0.1.5 to 0.1.6 on WordPress 7.2 and Joomla 6.2.2 | still active, settings kept |
| All five behaviour cases on Joomla 6, Chrome and Firefox | as in the first behaviour table |

## WebKit (0.1.6)

WebKitGTK 2.54.5, the Linux port of Safari's engine, in a virtual screen with real mouse drags
(`perf-lab/scripts/slideshow-hold-webkit.py`): WordPress with LiteSpeed's optimiser (`<picture>` and `<img>` pages) and
Joomla 6. All five cases behave as in Chrome and Firefox; with the option off, the slideshow leaves its first slide
after 4 s, before the image is there. This is an approximation: Safari has its own network, media and touch layers.

## Other lazy-load plugins (after 0.1.6)

Free plugins from WordPress.org with their image lazy load on, one at a time, `<picture>` and `<img>` pages, on the
LiteSpeed lab's copy (WordPress 7.2, YOOtheme Pro 5.0.60):

| Plugin | What it does to a waiting slideshow | 0.1.6 | Now |
|---|---|---|---|
| LiteSpeed Cache 7.9.5, Autoptimize 3.1.18, W3 Total Cache 2.11.1, Smush 4.4.1, EWWW Image Optimizer 8.9.4 | honour `data-no-lazy="1"` | held | held |
| SiteGround Speed Optimizer 7.8.7 | works before this plugin, inline placeholder | held | held |
| a3 Lazy Load 2.8.2 | works before this plugin, placeholder is a file | **ended early** | held |

Two defects in the script's own check, both seen with a3 Lazy Load: it knew inline placeholders only, and in Firefox the
placeholder's load event can arrive after the real URL is set (11 of 12 loads ended early, 0 of 12 now). Final build:
90 runs (no plugin, the seven plugins, and LiteSpeed Cache with `data-no-lazy` removed; no interaction and failed image
in Chrome 159 and Firefox 159, no interaction in WebKitGTK 2.54.5), no early release.

a3 Lazy Load leaves the later slides on its placeholder until the visitor scrolls, also without this plugin: it does not
suit YOOtheme slideshows. WP Rocket and FlyingPress are paid and were not tested.

## How it differs from the first prototype

The prototype moved the URLs to `data-*` attributes and turned `autoplay` off in the markup. Turning it back on made
UIkit reset the slideshow: a visitor who had already moved on was thrown back to the first slide. Now the URLs stay
(`loading="LAZY"`, see `HoldSlideshow`) and the autoplay is stopped by cancelling `beforeitemhide`.

## Not covered

Safari itself, real devices, screen readers, right-to-left sites, YOOtheme 5.1, LiteSpeed's server page cache, WP
Rocket and FlyingPress with this option on, custom code that calls `UIkit.slideshow(el).show()` during the wait
(ignored until the first image is there).
