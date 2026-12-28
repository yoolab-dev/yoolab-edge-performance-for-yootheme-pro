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

## How it differs from the first prototype

The prototype moved the URLs to `data-*` attributes and turned `autoplay` off in the markup. Turning it back on made
UIkit reset the slideshow: a visitor who had already moved on was thrown back to the first slide. Now the URLs stay
(`loading="LAZY"`, see `HoldSlideshow`) and the autoplay is stopped by cancelling `beforeitemhide`.

## Not covered

Safari, real devices, screen readers, right-to-left sites, YOOtheme 5.1, page-cache and optimiser plugins with this option
on, custom code that calls `UIkit.slideshow(el).show()` during the wait (ignored until the first image is there).
