<?php

declare(strict_types=1);

use EdgePerf\InlineScript;
use EdgePerf\Optimizer;
use EdgePerf\Profile\BeaconReport;
use EdgePerf\Profile\Profile;
use EdgePerf\Settings;
use EdgePerf\Transform\PreinitLayout;

// What the Optimizer does with each switch, and what it reports: the report is the one log line a page leaves.

describe('Optimizer', function () {
    $page = fn(string $main, string $head = ''): string => '<html><head>' . $head . '<script src="/t/uikit.min.js"></script><script src="/t/theme.js"></script></head>'
        . '<body><div class="tm-page">' . $main . '</div></body></html>';
    $themeLink = '<link rel="stylesheet" href="/t/css/theme.1.css?ver=5">';
    $measured = function (array $lcp): Profile {
        $profile = Profile::empty();
        foreach ($lcp as $viewport => $file) {
            $profile->record(BeaconReport::fromArray(['v' => 1, 'path' => '/', 'vc' => $viewport, 'lcp' => $file]), 0);
        }

        return $profile;
    };
    $keep = '<script defer data-edgeperf data-no-defer="1" data-no-optimize="1" data-cfasync="false" src="/t/theme.js"></script>';
    $offsetCss = ':root{--edgeperf-offset:0px}@media (min-width:960px){:root{--edgeperf-offset:0px}}';
    $noPublish = static fn(string $hash, string $css): ?string => null;
    // The listener that gives UIkit the theme's labels: the code of assets/theme-labels.js, left alone by cache plugins.
    $labels = static fn(string $nonce = ''): string => '<script id="edgeperf-theme-labels"' . $nonce . ' data-edgeperf data-no-defer="1" data-no-optimize="1" data-cfasync="false">'
        . InlineScript::code('theme-labels') . "</script>\n";

    it('reports what it did to a page, switch by switch', function () use ($page) {
        $optimizer = new Optimizer(new Settings(), Profile::empty(), '/b');
        $optimizer->process($page('<div uk-grid></div>'), '/', 0);

        expect($optimizer->report)->toBe([
            'defer' => true,
            'lcp' => false,
            'reordered' => false,
            'preinit' => ['grid' => 1, 'grid_stack' => 0, 'slideshow' => 0, 'height_viewport' => 0],
            'lazied' => 0,
            'beacon' => ['lcp:m', 'lcp:d', 'font:d'],
        ]);
    });

    it('reports two plain noes with every switch off', function () use ($page) {
        $optimizer = new Optimizer(new Settings(defer: false, lcp: false, beacon: false, fontFallback: false), Profile::empty(), '/b');
        $html = $page('<div uk-grid></div>');

        expect($optimizer->process($html, '/', 0))->toBe($html)
            ->and($optimizer->report)->toBe(['defer' => false, 'lcp' => false]);
    });

    it('says why it skipped a page that is not from YOOtheme', function () {
        $optimizer = new Optimizer(new Settings(), Profile::empty(), '/b');
        $optimizer->process('<html><head></head><body>x</body></html>', '/', 0);

        expect($optimizer->report)->toBe(['skipped' => 'not a YOOtheme page']);
    });

    it('ends the head of a page it defers with its style, the fixed rules first and then a header offset of zero, and with the listener for the theme\'s labels', function () use ($page, $keep, $offsetCss, $labels) {
        $out = (new Optimizer(new Settings(beacon: false), Profile::empty(), '/b'))->process($page('<p>Text</p>'), '/', 0);

        expect($out)->toBe('<html><head>' . str_replace('/t/theme.js', '/t/uikit.min.js', $keep) . $keep
            . '<style id="edgeperf-preinit">' . PreinitLayout::CSS . $offsetCss . "</style>\n" . $labels()
            . '</head><body><div class="tm-page"><p>Text</p></div></body></html>')
            ->toContain('<style id="edgeperf-preinit">[uk-drop]:not(.uk-drop),')
            ->and($labels())->toContain(">document.addEventListener('uikit:init', function () {\n");
    });

    it('gives the style and the listener the nonce of the site\'s Content-Security-Policy, escaped', function () use ($page, $offsetCss, $labels) {
        $out = (new Optimizer(new Settings(beacon: false), Profile::empty(), '/b', nonce: 'r4nd"om'))->process($page('<p>Text</p>'), '/', 0);

        expect($out)->toContain('<style id="edgeperf-preinit" nonce="r4nd&quot;om">' . PreinitLayout::CSS . $offsetCss . "</style>\n" . $labels(' nonce="r4nd&quot;om"') . '</head>');
    });

    it('leaves the theme\'s labels to the theme on a page it does not defer', function () use ($page) {
        $process = static fn(Settings $settings, string $html): string => (new Optimizer($settings, Profile::empty(), '/b'))->process($html, '/', 0);
        $alreadyDeferred = '<html><head><script defer src="/t/uikit.min.js"></script><script defer src="/t/theme.js"></script></head><body><div class="tm-page"></div></body></html>';

        expect($process(new Settings(defer: false), $page('<p>Text</p>')))->not->toContain('theme-labels')->not->toContain('uikit:init')
            ->and($process(new Settings(), $page('<div uk-height-viewport="offset-top: true;"></div>')))->not->toContain('theme-labels')->not->toContain('uikit:init')
            ->and($process(new Settings(), $alreadyDeferred))->not->toContain('theme-labels')->not->toContain('uikit:init');
    });

    it('adds no style and reports no deferral when no script blocks the page', function () {
        $html = '<html><head><script defer src="/t/uikit.min.js"></script></head><body><div class="tm-page"><div uk-grid></div></div></body></html>';
        $optimizer = new Optimizer(new Settings(beacon: false), Profile::empty(), '/b');

        expect($optimizer->process($html, '/', 0))->toBe($html)
            ->and($optimizer->report)->toBe(['defer' => false, 'lcp' => false, 'lazied' => 0]);
    });

    it('adds the row gap of the theme when it can read the theme stylesheet', function () use ($page, $themeLink, $offsetCss, $labels) {
        $asked = [];
        $readCss = function (string $path) use (&$asked): string {
            $asked[] = $path;

            return '.uk-margin-small-top{margin-top:10px}';
        };
        $out = (new Optimizer(new Settings(beacon: false, fontFallback: false), Profile::empty(), '/b', $readCss))->process($page('<div uk-grid></div>', $themeLink), '/', 0);

        expect($out)->toContain($offsetCss . ':where([uk-margin=""]:not(:has(>.uk-first-column))){row-gap:10px}' . "</style>\n" . $labels() . '</head>')
            ->and($asked)->toBe(['/t/css/theme.1.css']);
    });

    it('adds no row gap without a reader, without a theme stylesheet, or when the file cannot be read', function () use ($page, $themeLink, $offsetCss, $labels) {
        $settings = new Settings(beacon: false, fontFallback: false);
        $grid = '<div uk-grid></div>';
        $asked = 0;
        $readCss = function (string $path) use (&$asked): ?string {
            $asked++;

            return null;
        };
        $end = $offsetCss . "</style>\n" . $labels() . '</head>';

        expect((new Optimizer($settings, Profile::empty(), '/b'))->process($page($grid, $themeLink), '/', 0))->toContain($end)
            ->and((new Optimizer($settings, Profile::empty(), '/b', $readCss))->process($page($grid), '/', 0))->toContain($end)
            ->and($asked)->toBe(0)
            ->and((new Optimizer($settings, Profile::empty(), '/b', $readCss))->process($page($grid, $themeLink), '/', 0))->toContain($end)
            ->and($asked)->toBe(1);
    });

    it('matches fallback fonts only with the switch, a reader and a publisher', function (bool $switch, bool $reader, bool $publisher, bool $runs) use ($page, $noPublish) {
        $optimizer = new Optimizer(
            new Settings(defer: false, lcp: false, beacon: false, fontFallback: $switch),
            Profile::empty(),
            '/b',
            $reader ? static fn(string $path): ?string => null : null,
            $publisher ? $noPublish : null,
        );
        $optimizer->process($page('<div uk-grid></div>'), '/', 0);

        expect($optimizer->report)->toBe($runs ? ['defer' => false, 'lcp' => false, 'font_fallback' => 0] : ['defer' => false, 'lcp' => false]);
    })->with([
        'all three' => [true, true, true, true],
        'switch off' => [false, true, true, false],
        'no reader' => [true, false, true, false],
        'no publisher' => [true, true, false, false],
        'only the publisher' => [false, false, true, false],
    ]);

    it('preloads fonts only with the switch and a reader', function (bool $switch, bool $reader, bool $runs) use ($page) {
        $optimizer = new Optimizer(
            new Settings(defer: false, lcp: false, beacon: false, fontPreload: $switch, fontFallback: false),
            Profile::empty(),
            '/b',
            $reader ? static fn(string $path): ?string => null : null,
        );
        $optimizer->process($page('<div uk-grid></div>'), '/', 0);

        expect($optimizer->report)->toBe($runs ? ['defer' => false, 'lcp' => false, 'fonts' => 0] : ['defer' => false, 'lcp' => false]);
    })->with([
        'both' => [true, true, true],
        'switch off' => [false, true, false],
        'no reader' => [true, false, false],
    ]);

    it('holds the first paint only with its switch', function () use ($page) {
        $optimizer = new Optimizer(new Settings(defer: false, lcp: false, beacon: false, fontFallback: false, holdPaint: true), Profile::empty(), '/b');
        $optimizer->process($page('<div uk-grid></div>'), '/', 0);

        expect($optimizer->report)->toBe(['defer' => false, 'lcp' => false, 'hold_paint' => false]);
    });

    it('asks for the open measurements as a plain list, without the fonts when their switch is off', function () use ($page) {
        $optimizer = new Optimizer(new Settings(fontFallback: false), Profile::empty(), '/b');
        $out = $optimizer->process($page('<div uk-height-viewport="offset-top: true;"></div>'), '/', 0);

        expect($optimizer->report['beacon'])->toBe(['lcp:m', 'lcp:d', 'off:m', 'off:d'])
            ->and($out)->toContain(' data-needs="lcp:m lcp:d off:m off:d">');
    });

    describe('a slideshow further down the page', function () use ($page, $measured) {
        $below = '<div id="tm-main"><div class="uk-section"><p>Intro</p></div><div class="uk-section"><div uk-slideshow><div class="uk-slideshow-items">'
            . '<div><img src="/c/a.webp"></div><div><img src="/c/b.webp"></div></div></div></div></div>';
        $settings = new Settings(defer: false, lcp: false, beacon: false, fontFallback: false, holdSlideshow: true);

        it('is held when it shows the largest image measured for one kind of screen', function (array $lcp) use ($page, $measured, $below, $settings) {
            $optimizer = new Optimizer($settings, $measured($lcp), '/b');
            $out = $optimizer->process($page($below), '/', 0);

            expect($optimizer->report)->toBe(['defer' => false, 'lcp' => false, 'hold_slideshow' => 1])
                ->and($out)->toContain('<div data-edgeperf-hold uk-slideshow>');
        })->with([
            'small screens only' => [['m' => 'b.webp']],
            'large screens only' => [['d' => 'b.webp']],
            'text on small screens, the image on large ones' => [['m' => '', 'd' => 'a.webp']],
        ]);

        it('is left alone when nothing is measured, or when the largest element is not an image', function (array $lcp) use ($page, $measured, $below, $settings) {
            $optimizer = new Optimizer($settings, $measured($lcp), '/b');
            $html = $page($below);

            expect($optimizer->process($html, '/', 0))->toBe($html)
                ->and($optimizer->report)->toBe(['defer' => false, 'lcp' => false, 'hold_slideshow' => 0]);
        })->with([
            'nothing measured' => [[]],
            'text on both kinds of screen' => [['m' => '', 'd' => '']],
            'an image of another element' => [['m' => 'c.webp', 'd' => 'c.webp']],
        ]);
    });
});
