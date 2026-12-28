<?php

declare(strict_types=1);

namespace EdgePerf\Transform;

use EdgePerf\Html;
use EdgePerf\InlineScript;

/**
 * Opt-in: gives the first image of a slideshow the connection to itself. UIkit asks for the neighbouring
 * slides as soon as it starts, and autoplay moves on after its interval even when the first image is still
 * downloading (perf-lab 2026-12-28, full-screen slideshow on a slow connection).
 *
 * UIkit finds those images by `[loading="lazy"]`, which is case-sensitive in a selector, while browsers read
 * the attribute's value in any case. `loading="LAZY"` therefore stays lazy in the browser, and a hidden slide
 * downloads nothing, until assets/hold-slideshow.js releases it. The URLs stay in the HTML. Should UIkit ever
 * match it, the slides just load as early as they do without this option.
 *
 * Every image of a held slideshow opts out of lazy-load plugins (`data-no-lazy`): they swap the URL for a
 * placeholder that is "loaded" at once, which ended the hold (LiteSpeed Cache 7.9.5, 2026-12-28).
 */
final class HoldSlideshow
{
    /** A tag with `uk-slideshow` (group 1 = options), never inside scripts or comments (those are skipped whole). */
    private const SLIDESHOW = '#(?:<script\b.*?</script>|<!--.*?-->)(*SKIP)(*FAIL)|<[a-z][a-z0-9-]*\b[^>]*\suk-slideshow(?:="([^"]*)")?(?=[\s>/])[^>]*>#is';

    private const ITEMS = '/<[a-z][a-z0-9-]*\b[^>]*\sclass="(?:[^"]*\s)?uk-slideshow-items(?:\s[^"]*)?"[^>]*>/i';

    /** Loading hints of YOOtheme and of LcpImages. */
    private const HINTS = '/\s(?:loading|fetchpriority|data-no-lazy)="[^"]*"/i';

    public int $held = 0;

    /**
     * Only slideshows a visitor meets first: in the first section of the content, or holding a measured LCP image. Position
     * matters because Chrome does not report an image that covers the whole viewport as the LCP.
     *
     * @param list<string> $lcpFiles measured LCP file names of this page
     */
    public function apply(string $html, array $lcpFiles = []): string
    {
        $body = stripos($html, '<body');
        if ($body === false || !preg_match_all(self::SLIDESHOW, $html, $shows, PREG_OFFSET_CAPTURE | PREG_SET_ORDER, $body)) {
            return $html;
        }
        $sections = Html::mainSections($html);
        $top = $sections[0][1] ?? PHP_INT_MAX; // later than a slideshow in the header's menu
        $fold = $sections[1][1] ?? PHP_INT_MAX;
        // From the last slideshow back, so earlier offsets stay valid.
        foreach (array_reverse($shows) as $show) {
            $html = $this->hold($html, $show[0][0], $show[0][1], Html::ukOptions($show[1][0] ?? ''), $show[0][1] > $top && $show[0][1] < $fold, $lcpFiles);
        }

        return $this->held === 0 ? $html : Html::beforeBodyEnd($html, '<script id="edgeperf-hold-slideshow"' . Html::KEEP_SCRIPT . '>'
            . InlineScript::code('hold-slideshow') . "</script>\n");
    }

    /**
     * @param array<string, string> $options
     * @param list<string> $lcpFiles
     */
    private function hold(string $html, string $tag, int $at, array $options, bool $first, array $lcpFiles): string
    {
        // Scrolling, not time, moves a parallax slideshow; and slide 1 must be the one shown first.
        if (!in_array(strtolower($options['parallax'] ?? 'false'), ['false', '0'], true) || !in_array($options['index'] ?? '0', ['0', ''], true)) {
            return $html;
        }
        if (!preg_match(self::ITEMS, $html, $items, PREG_OFFSET_CAPTURE, $at + strlen($tag))) {
            return $html;
        }
        $slides = Html::children($html, $items[0][1] + strlen($items[0][0]));
        if ($slides === null || count($slides['tags']) < 2) {
            return $html;
        }
        $start = $slides['tags'][0][1];
        $second = $slides['tags'][1][1];
        $slide = substr($html, $start, $second - $start);
        $others = substr($html, $second, $slides['end'] - $second);
        // A video first slide has no image to wait for (YOOtheme already leaves the other videos unloaded).
        if (!preg_match('/<(img|video|iframe)\b[^>]*>/i', $slide, $media) || strtolower($media[1]) !== 'img') {
            return $html;
        }
        if (!$first && array_filter($lcpFiles, static fn(string $file): bool => str_contains($slide . $others, '/' . $file)) === []) {
            return $html;
        }

        $hinted = false;
        $others = Html::outsideScripts($others, static function (string $chunk) use (&$hinted): string {
            return (string) preg_replace_callback('/<(?:img|iframe)\b[^>]*>/i', static function (array $m) use (&$hinted): string {
                $hinted = $hinted || preg_match('/\sfetchpriority="high"/i', $m[0]) === 1;

                return self::mark($m[0], 'loading="LAZY" data-no-lazy="1"');
            }, $chunk);
        });
        // On a slow visit the second slide can be the measured LCP; with the hold, the first one is.
        $img = match (true) {
            $hinted => self::mark($media[0], 'fetchpriority="high" loading="eager" data-no-lazy="1"'),
            stripos($media[0], ' data-no-lazy=') === false => (string) preg_replace('/^<img\b/i', '<img data-no-lazy="1"', $media[0], 1),
            default => $media[0],
        };
        $slide = substr_replace($slide, $img, (int) strpos($slide, $media[0]), strlen($media[0]));
        $this->held++;
        $html = substr_replace($html, $slide . $others, $start, $slides['end'] - $start);

        return substr_replace($html, (string) preg_replace('/^<([a-z][a-z0-9-]*)/i', '<$1 data-edgeperf-hold', $tag, 1), $at, strlen($tag));
    }

    /** Replaces the loading hints of an <img> or <iframe> tag. */
    private static function mark(string $tag, string $hints): string
    {
        return (string) preg_replace('/^<(img|iframe)\b/i', '<$1 ' . $hints, (string) preg_replace(self::HINTS, '', $tag), 1);
    }
}
