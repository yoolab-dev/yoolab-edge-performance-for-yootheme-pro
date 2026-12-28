<?php

declare(strict_types=1);

use EdgePerf\Html;
use EdgePerf\Optimizer;
use EdgePerf\Profile\Profile;
use EdgePerf\Settings;
use EdgePerf\Transform\DeferScripts;
use EdgePerf\Transform\FontFallback;
use EdgePerf\Transform\FontPreload;
use EdgePerf\Transform\HoldFirstPaint;
use EdgePerf\Transform\HoldSlideshow;
use EdgePerf\Transform\LcpImages;
use EdgePerf\Transform\PreinitLayout;

// Markup shapes below are reduced from real YOOtheme 5.0.x pages in perf-lab (wp-woolberry, wp-greenfield,
// jm-woolberry). Each case is a behaviour the experiments needed.

describe('Html', function () {
    it('leaves script blocks untouched', function () {
        $html = '<p>a</p><script>var t = "<img width=\"600\">";</script><p>b</p>';
        $out = Html::outsideScripts($html, fn(string $s): string => str_replace(['<p>', '<img'], ['<p class="x">', '<img loading="lazy"'], $s));
        expect($out)->toBe('<p class="x">a</p><script>var t = "<img width=\"600\">";</script><p class="x">b</p>');
    });

    it('parses UIkit options', function () {
        expect(Html::ukOptions('ratio: 660:882; minHeight: 360;  autoplayInterval: 5000;'))
            ->toBe(['ratio' => '660:882', 'minheight' => '360', 'autoplayinterval' => '5000']);
    });

    it('appends to or creates the style attribute', function () {
        expect(Html::addStyle('<div class="a" style="color:red;">', 'height:1px'))->toBe('<div class="a" style="color:red;height:1px">');
        expect(Html::addStyle('<div class="a">', 'height:1px'))->toBe('<div style="height:1px" class="a">');
    });
});

describe('PreinitLayout', function () {
    it('adds the uk-grid class, but not to uk-grid-* attributes or classes', function () {
        $t = new PreinitLayout();
        $out = $t->apply('<div class="tm-grid" uk-grid><div uk-grid-match></div><ul uk-grid="masonry: true"></ul><div class="uk-grid" uk-grid></div>');
        expect($out)->toBe('<div class="uk-grid tm-grid" uk-grid><div uk-grid-match></div><ul class="uk-grid" uk-grid="masonry: true"></ul><div class="uk-grid" uk-grid></div>');
        expect($t->stats['grid'])->toBe(2);
    });

    it('pre-stacks grids whose items are full width at every viewport', function () {
        $t = new PreinitLayout();
        $html = '<div class="uk-child-width-1-1 uk-grid-medium" uk-grid><div><p>a<br></p></div><!-- <div> --><img src="x"><div class="x"><div>n</div></div></div>';
        expect($t->apply($html))->toBe('<div class="uk-grid uk-child-width-1-1 uk-grid-medium uk-grid-stack" uk-grid>'
            . '<div class="uk-first-column"><p>a<br></p></div><!-- <div> --><img class="uk-first-column uk-grid-margin" src="x">'
            . '<div class="x uk-first-column uk-grid-margin"><div>n</div></div></div>');
        expect($t->stats['grid_stack'])->toBe(1);
        $custom = '<ul class="uk-child-width-1-1" uk-grid="margin: tm-gap; firstColumn: tm-first"><li></li><li></li></ul>';
        expect((new PreinitLayout())->apply($custom))->toContain('<li class="tm-first"></li><li class="tm-first tm-gap"></li>');
    });

    it('leaves grids alone when UIkit decides the rows from measured positions', function (string $html) {
        $t = new PreinitLayout();
        $t->apply($html);
        expect($t->stats['grid_stack'])->toBe(0);
    })->with([
        'responsive widths' => '<div class="uk-child-width-1-1 uk-child-width-1-2@m" uk-grid><div></div><div></div></div>',
        'breakpoint suffix only' => '<div class="uk-child-width-1-1@s" uk-grid><div></div><div></div></div>',
        'item with own width' => '<div class="uk-child-width-1-1" uk-grid><div></div><div class="uk-width-1-2@m"></div></div>',
        'hidden item' => '<div class="uk-child-width-1-1" uk-grid><div></div><div class="uk-hidden@m"></div></div>',
        'hidden attribute' => '<div class="uk-child-width-1-1" uk-grid><div></div><div hidden></div></div>',
        'masonry' => '<div class="uk-child-width-1-1" uk-grid="masonry: true"><div></div><div></div></div>',
        'parallax' => '<div class="uk-child-width-1-1" uk-grid="parallax: 150"><div></div><div></div></div>',
        'single item' => '<div class="uk-child-width-1-1" uk-grid><div></div></div>',
        'not closed in chunk' => '<div class="uk-child-width-1-1" uk-grid><div></div><div>',
    ]);

    it('accepts item visibility classes that repeat the grid ones (builder columns)', function () {
        $html = '<div class="uk-grid tm-grid-expand uk-child-width-1-1 uk-visible@s" uk-grid>'
            . '<div class="uk-grid-item-match uk-width-1-1 uk-visible@s"></div><div class="uk-grid-item-match uk-width-1-1 uk-visible@s"></div></div>';
        expect((new PreinitLayout())->apply($html))->toContain('uk-visible@s uk-grid-stack"')
            ->toContain('<div class="uk-grid-item-match uk-width-1-1 uk-visible@s uk-first-column uk-grid-margin"></div></div>');
        $mixed = '<div class="uk-child-width-1-1 uk-visible@s" uk-grid><div class="uk-visible@s"></div><div class="uk-visible@m"></div></div>';
        expect((new PreinitLayout())->apply($mixed))->not->toContain('uk-grid-stack');
    });

    it('nests: a stacked grid inside another grid item keeps its own children', function () {
        $html = '<div class="uk-child-width-1-1" uk-grid><div><div class="uk-child-width-1-1" uk-grid><span></span><span></span></div></div><div></div></div>';
        $out = (new PreinitLayout())->apply($html);
        expect(substr_count($out, 'uk-grid-stack'))->toBe(2);
        expect($out)->toContain('<span class="uk-first-column"></span><span class="uk-first-column uk-grid-margin"></span>');
    });

    it('turns the theme uk-margin size into a row gap until UIkit marks the rows', function () {
        expect(PreinitLayout::marginGapCss('a{}.uk-margin-small-top{margin-top:10px!important}b{}'))
            ->toBe(':where([uk-margin=""]:not(:has(>.uk-first-column))){row-gap:10px}');
        expect(PreinitLayout::marginGapCss(".x,\n.uk-margin-small-top { margin-top: 0.5rem; }"))->toContain('row-gap:0.5rem');
        expect(PreinitLayout::marginGapCss('.uk-margin-small-top{margin-top:10px}@media(min-width:960px){.uk-margin-small-top{margin-top:15px}}'))->toBe('');
        expect(PreinitLayout::marginGapCss('.tm-x .uk-margin-small-top{margin-top:4px}'))->toBe('');
        expect(PreinitLayout::marginGapCss('.uk-margin-small-top{margin-top:calc(1px + 1vw)}'))->toBe('');
        expect(PreinitLayout::marginGapCss(''))->toBe('');
    });

    it('sizes slideshow items from ratio and min/max height, defaulting to 16:9', function () {
        $html = '<div uk-slideshow="ratio: 660:882;"><div class="uk-slideshow-items"></div></div>'
            . '<div uk-slideshow="minHeight: 360; maxHeight: 900; autoplay: 1;"><ul class="uk-slideshow-items" style="x:y"></ul></div>'
            . '<div uk-slideshow="ratio: false"><div class="uk-slideshow-items"></div></div>';
        $out = (new PreinitLayout())->apply($html);
        expect($out)->toContain('<div style="aspect-ratio:660/882" class="uk-slideshow-items">')
            ->toContain('<ul class="uk-slideshow-items" style="x:y;aspect-ratio:16/9;min-height:360px;max-height:900px">')
            ->toContain('<div uk-slideshow="ratio: false"><div class="uk-slideshow-items"></div>');
    });

    it('ignores uk-slideshow-item navigation attributes', function () {
        $html = '<a uk-slideshow-item="next"></a><div class="uk-slideshow-items"></div>';
        expect((new PreinitLayout())->apply($html))->toBe($html);
    });

    it('computes viewport heights like UIkit', function (string $options, ?string $css) {
        $out = (new PreinitLayout())->apply('<div uk-height-viewport="' . $options . '">');
        if ($css === null) {
            expect($out)->not->toContain('style=');
        } else {
            expect($out)->toContain('style="' . $css . '"');
        }
    })->with([
        'plain' => ['', 'min-height:100vh'],
        'offset-top' => ['offset-top: true;', 'min-height:calc(100vh - var(--edgeperf-offset))'],
        'property height' => ['property: height; offset-top: true;', 'height:calc(100vh - var(--edgeperf-offset))'],
        'offset-bottom percent' => ['offset-top: true; offset-bottom: 20;', 'min-height:calc(100vh - var(--edgeperf-offset) - 20vh)'],
        'offset-bottom px' => ['offset-bottom: 50px', 'min-height:calc(100vh - 50px)'],
        'offset-bottom true' => ['offset-bottom: true', null],
        'offset-bottom selector' => ['offset-bottom: !.uk-section', null],
        'expand' => ['expand: true', null],
    ]);

    it('detects pages that need the header offset', function () {
        expect(PreinitLayout::needsOffset('<div uk-height-viewport="offset-top: true;">'))->toBeTrue();
        expect(PreinitLayout::needsOffset('<div uk-height-viewport="">'))->toBeFalse();
    });

    it('writes the offset per breakpoint', function () {
        expect(PreinitLayout::offsetCss(86, 98))->toBe(':root{--edgeperf-offset:86px}@media (min-width:960px){:root{--edgeperf-offset:98px}}');
    });

    it('does not rewrite markup inside scripts', function () {
        $html = '<script>x = "<div uk-grid>";</script>';
        expect((new PreinitLayout())->apply($html))->toBe($html);
    });
});

describe('DeferScripts', function () {
    it('defers UIkit, icons, theme.js and custom.js only', function () {
        $html = '<head><script src="/j/jquery.min.js"></script>'
            . '<script src="/t/uikit/dist/js/uikit.min.js?5.0.57"></script>'
            . '<script src="/t/uikit/dist/js/uikit-icons-woolberry.min.js?5.0.57"></script>'
            . '<script src="/t/js/theme.js?5.0.57"></script></head>';
        $t = new DeferScripts();
        $out = $t->apply($html);
        expect($t->deferred)->toBe(3);
        expect($out)->toContain('<script src="/j/jquery.min.js"></script>')
            ->toContain('<script defer data-edgeperf data-no-defer="1" data-no-optimize="1" data-cfasync="false" src="/t/uikit/dist/js/uikit.min.js?5.0.57"></script>')
            ->toContain('<script defer data-edgeperf data-no-defer="1" data-no-optimize="1" data-cfasync="false" src="/t/js/theme.js?5.0.57"></script>');
    });

    it('moves the deferred tags before an earlier module script (Joomla newsletter/search)', function () {
        $html = '<script src="/a/newsletter.js" type="module"></script><script src="/c/core.min.js"></script>'
            . '<script src="/u/uikit.min.js"></script><script src="/u/theme.js"></script>';
        $t = new DeferScripts();
        $out = $t->apply($html);
        expect($t->reordered)->toBeTrue();
        expect($out)->toBe('<script defer data-edgeperf data-no-defer="1" data-no-optimize="1" data-cfasync="false" src="/u/uikit.min.js"></script><script defer data-edgeperf data-no-defer="1" data-no-optimize="1" data-cfasync="false" src="/u/theme.js"></script>'
            . '<script src="/a/newsletter.js" type="module"></script><script src="/c/core.min.js"></script>');
    });

    it('keeps scripts that are already deferred or async', function () {
        $t = new DeferScripts();
        $t->apply('<script src="/u/uikit.min.js" defer></script>');
        expect($t->deferred)->toBe(0);
    });
});

describe('LcpImages', function () {
    $page = '<head><title>t</title></head><body>'
        . '<img src="/c/hero-1.webp" fetchpriority="high">'
        . '<picture><source type="image/webp" srcset="/c/lcp-640.webp 640w, /c/lcp-1280.webp 1280w"><img src="/c/lcp.jpg" loading="lazy"></picture>'
        . '<img src="/c/below-1.webp">'
        . '<script>var g = "<img src=\"/c/in-script.webp\">";</script>'
        . '<img src="/c/below-2.webp" loading="eager"></body>';

    it('hints the measured LCP, drops YOOtheme\'s wrong guess and lazy-loads what follows', function () use ($page) {
        $t = new LcpImages();
        $out = $t->apply($page, 'lcp-640.webp', null);
        expect($t->hinted)->toBeTrue();
        expect($t->yoothemeHintsDropped)->toBe(1);
        expect($out)->toContain('<img src="/c/hero-1.webp">')
            ->toContain('<img fetchpriority="high" loading="eager" data-no-lazy="1" src="/c/lcp.jpg">')
            ->toContain('<img loading="lazy" src="/c/below-1.webp">')
            ->toContain('<img loading="lazy" src="/c/below-2.webp">')
            ->toContain('"<img src=\"/c/in-script.webp\">"');
        expect($t->lazied)->toBe(2);
    });

    it('starts lazy-loading after the later of the mobile and desktop LCP', function () use ($page) {
        $t = new LcpImages();
        $out = $t->apply($page, 'hero-1.webp', 'below-1.webp');
        expect($out)->toContain('<img src="/c/lcp.jpg" loading="lazy">') // untouched: already lazy, between the two
            ->toContain('<img src="/c/below-1.webp">')
            ->toContain('<img loading="lazy" src="/c/below-2.webp">');
    });

    it('preloads a uk-img background whose URL is only in data-sources', function () {
        $sources = htmlspecialchars(json_encode([['type' => 'image/webp', 'srcset' => '/c/news-768.webp 768w, /c/news-1220.webp 1220w', 'sizes' => '(max-aspect-ratio: 1220/860) 142vh']]) ?: '', ENT_QUOTES);
        $html = '<head></head><body><div data-sources="' . $sources . '" uk-img></div><img src="/c/x.webp"></body>';
        $t = new LcpImages();
        $out = $t->apply($html, 'news-1220.webp', null);
        expect($t->preload)->toContain('imagesrcset="/c/news-768.webp 768w, /c/news-1220.webp 1220w"')
            ->toContain('imagesizes="(max-aspect-ratio: 1220/860) 142vh"')
            ->toContain('type="image/webp"');
        expect($out)->toContain($t->preload . '</head>')
            ->toContain('<img loading="lazy" src="/c/x.webp">');
    });

    it('does nothing for an unknown or missing LCP', function () use ($page) {
        $t = new LcpImages();
        expect($t->apply($page, 'not-on-page.webp', null))->toBe($page);
        expect($t->apply($page, null, null))->toBe($page);
    });

    it('matches a file name only as a path segment', function () {
        $html = '<body><img src="/c/big-hero.webp"><img src="/c/z.webp"></body>';
        expect((new LcpImages())->apply($html, 'hero.webp', null))->toBe($html);
    });
});

describe('FontPreload', function () {
    it('preloads the Latin woff2 subset of each face, before the stylesheet', function () {
        $css = '@font-face{font-family:A;unicode-range:u+460-52f;src:url(../fonts/a-cyr.woff2) format("woff2")}'
            . '@font-face{font-family:A;unicode-range:u+??,u+131;src:url(../fonts/a-latin.woff2) format("woff2")}'
            . '@font-face{font-family:B;src:url("../fonts/b.woff2") format("woff2")}';
        $html = '<head><link href="/wp-content/themes/yootheme/css/theme.css?ver=1" rel="stylesheet"></head>';
        $t = new FontPreload();
        $out = $t->apply($html, fn(string $path): ?string => $path === '/wp-content/themes/yootheme/css/theme.css' ? $css : null);
        expect($t->count)->toBe(2);
        expect($out)->toContain('href="/wp-content/themes/yootheme/fonts/a-latin.woff2"')
            ->toContain('href="/wp-content/themes/yootheme/fonts/b.woff2"')
            ->not->toContain('a-cyr');
        expect(strpos($out, 'a-latin'))->toBeLessThan((int) strpos($out, 'theme.css'));
    });
});

describe('FontFallback', function () {
    $css = '@font-face{font-family:Sofia Sans Extra Condensed;font-weight:700;src:url(../fonts/sofia-700.woff2) format("woff2")}'
        . "@font-face{font-family:'PT Serif';src:url(../fonts/pt.woff2)}"
        . 'h1{font-family:Sofia Sans Extra Condensed}.b{font-family:\'PT Serif\',serif;font-weight:700}'
        . '.c{font-family:Sofia Sans Extra Condensed!important}.d{font-family:Arial}.e{background:url(../images/x.svg)}'
        . '.f{background:url(data:image/png;base64,AA)}.g{-webkit-font-family:x}';
    $metrics = [
        ['family' => 'Sofia Sans Extra Condensed', 'weight' => '700', 'style' => 'normal', 'size' => 60.33, 'ascent' => 149.18, 'descent' => 49.73],
        ['family' => 'PT Serif', 'weight' => '400', 'style' => 'normal', 'size' => 96.86, 'ascent' => 107.37, 'descent' => 29.94],
        ['family' => 'Not In Theme', 'weight' => '400', 'style' => 'normal', 'size' => 90.0, 'ascent' => 100.0, 'descent' => 30.0],
    ];

    it('adds metric-matched fallback faces and stacks, leaving @font-face blocks intact', function () use ($css, $metrics) {
        $t = new FontFallback();
        $out = (string) $t->rewrite($css, $metrics, '/wp-content/themes/yootheme/css');
        expect($t->faces)->toBe(2);
        expect($out)->toStartWith('@font-face{font-family:"Sofia Sans Extra Condensed Fallback";font-weight:700;font-style:normal;src:local("Arial"),local("Liberation Sans");size-adjust:60%;ascent-override:149%;descent-override:50%;line-gap-override:0%}')
            ->toContain('@font-face{font-family:Sofia Sans Extra Condensed;font-weight:700;src:url(/wp-content/themes/yootheme/fonts/sofia-700.woff2)')
            ->toContain('h1{font-family:Sofia Sans Extra Condensed,"Sofia Sans Extra Condensed Fallback"}')
            ->toContain(".b{font-family:'PT Serif',\"PT Serif Fallback\",serif;")
            ->toContain('.c{font-family:Sofia Sans Extra Condensed,"Sofia Sans Extra Condensed Fallback"!important}')
            ->toContain('.d{font-family:Arial}')
            ->toContain('.e{background:url(/wp-content/themes/yootheme/images/x.svg)}')
            ->toContain('url(data:image/png;base64,AA)')
            ->not->toContain('Not In Theme');
    });

    it('publishes the copy and swaps the stylesheet link', function () use ($css, $metrics) {
        $html = '<head><link href="http://site.test/wp-content/themes/yootheme/css/theme.css?ver=17" rel="stylesheet"></head>';
        $published = [];
        $t = new FontFallback();
        $out = $t->apply($html, $metrics, fn(string $p): ?string => $p === '/wp-content/themes/yootheme/css/theme.css' ? $css : null, function (string $hash, string $content) use (&$published): string {
            $published[$hash] = $content;

            return '/up/edgeperf/theme-' . $hash . '.css';
        });
        expect($published)->toHaveCount(1);
        expect(array_key_first($published))->toMatch('/^[0-9a-f]{16}$/');
        expect($out)->toBe('<head><link href="' . $t->href . '" rel="stylesheet"></head>');
    });

    it('changes nothing without metrics, or when nothing matches the theme', function () use ($css) {
        $html = '<link href="/css/theme.css" rel="stylesheet">';
        $never = fn(): never => throw new RuntimeException('should not publish');
        expect((new FontFallback())->apply($html, [], fn(): string => $css, $never))->toBe($html);
        $other = [['family' => 'X', 'weight' => '400', 'style' => 'normal', 'size' => 90.0, 'ascent' => 100.0, 'descent' => 30.0]];
        expect((new FontFallback())->apply($html, $other, fn(): string => $css, $never))->toBe($html);
    });
});

describe('Html::themeCssPath', function () {
    it('finds the theme stylesheet, including the RTL one', function (string $href, ?string $path) {
        expect(Html::themeCssPath('<link rel="stylesheet" href="' . $href . '">'))->toBe($path);
    })->with([
        ['/t/css/theme.css?ver=1', '/t/css/theme.css'],
        ['https://e.test/t/css/theme.1.css', '/t/css/theme.1.css'],
        ['/t/css/theme.1.rtl.css?ver=1', '/t/css/theme.1.rtl.css'],
        ['/t/css/theme.rtl.css', '/t/css/theme.rtl.css'],
        ['/m/darkmode/css/theme.1.alt.css', null],
        ['/t/css/custom.css', null],
    ]);
});

describe('HoldFirstPaint', function () {
    $page = fn(string $body): string => '<html><head><title>x</title></head><body><div class="uk-section">header</div><main id="tm-main">' . $body . '</main></body></html>';

    it('makes the browser wait for the second section after #tm-main', function () use ($page) {
        $t = new HoldFirstPaint();
        $out = $t->apply($page('<div class="uk-section-default uk-section">a</div><div class="uk-section-muted uk-section uk-section-large">b</div><div class="uk-section">c</div>'));
        expect($t->held)->toBeTrue();
        expect($out)->toContain('<link rel="expect" href="#edgeperf-fold" blocking="render">' . "\n</head>")
            ->toContain('<div id="edgeperf-fold" class="uk-section-muted uk-section uk-section-large">b')
            ->and(substr_count($out, 'id="edgeperf-fold"'))->toBe(1);
    });

    it('uses the section\'s own id, encoded for a URL fragment', function () use ($page) {
        $out = (new HoldFirstPaint())->apply($page('<div class="uk-section">a</div><div id="template-3Yq#1" class="uk-section">b</div>'));
        expect($out)->toContain('href="#template-3Yq%231"')->not->toContain('edgeperf-fold');
    });

    it('leaves the page alone without a second section', function (string $body) use ($page) {
        $t = new HoldFirstPaint();
        expect($t->apply($page($body)))->toBe($page($body))->and($t->held)->toBeFalse();
    })->with([
        'one section' => ['<div class="uk-section">a</div>'],
        'similar class names' => ['<div class="uk-section">a</div><div class="uk-section-default">b</div><div class="my-uk-section">c</div>'],
        'in a script' => ['<div class="uk-section">a</div><script>var s = \'<div class="uk-section">\';</script>'],
        'in a comment' => ['<div class="uk-section">a</div><!-- <div class="uk-section">b</div> -->'],
    ]);

    it('is off by default', function () {
        expect(EdgePerf\Settings::fromArray([])->holdPaint)->toBeFalse()
            ->and(EdgePerf\Settings::fromArray(['hold_paint' => true])->holdPaint)->toBeTrue();
    });
});

describe('HoldSlideshow', function () {
    $img = fn(string $file, string $attrs = ' loading="lazy"'): string => '<picture><source type="image/webp" srcset="/c/' . $file . '.webp 768w"><img class="el-image" src="/c/' . $file . '.jpg"' . $attrs . ' uk-cover></picture>';
    $show = fn(array $slides, string $options = 'autoplay: 1;', string $after = ''): string => '<div class="uk-margin" uk-slideshow="' . $options . '"><div class="uk-position-relative">'
        . '<div class="uk-slideshow-items" style="min-height: 100vh;"><div class="el-item">' . implode('</div><div class="el-item">', $slides) . '</div></div>' . $after . '</div></div>';
    $page = fn(string $first, string $second = ''): string => '<html><head></head><body class="x"><main id="tm-main"><div class="uk-section">' . $first . '</div><div class="uk-section">' . $second . '</div></main></body></html>';

    it('holds every slide but the first, and nothing outside the slideshow', function () use ($img, $show, $page) {
        $t = new HoldSlideshow();
        // No slidenav after the slides; a thumbnail nav and a later image must keep their attributes.
        $out = $t->apply($page($show([$img('a'), $img('b'), $img('c', '')], after: '<ul class="uk-slideshow-nav"><li><img src="/c/thumb.jpg" loading="lazy"></li></ul>') . $img('after')));
        expect($t->held)->toBe(1);
        expect($out)->toContain('<div data-edgeperf-hold class="uk-margin" uk-slideshow="autoplay: 1;">')
            ->toContain('<img data-no-lazy="1" class="el-image" src="/c/a.jpg" loading="lazy" uk-cover>')
            ->toContain('<img loading="LAZY" data-no-lazy="1" class="el-image" src="/c/b.jpg" uk-cover>')
            ->toContain('<img loading="LAZY" data-no-lazy="1" class="el-image" src="/c/c.jpg" uk-cover>')
            ->toContain('srcset="/c/b.webp 768w"')
            ->toContain('<img src="/c/thumb.jpg" loading="lazy">')
            ->toContain('src="/c/after.jpg" loading="lazy"')
            ->and(substr_count($out, 'id="edgeperf-hold-slideshow"'))->toBe(1);
    });

    it('moves the priority to the first slide when a later one was measured as the LCP', function () use ($img, $show, $page) {
        $html = (new LcpImages())->apply($page($show([$img('a'), $img('b')])), 'b.webp', null);
        expect($html)->toContain('fetchpriority="high" loading="eager" data-no-lazy="1" class="el-image" src="/c/b.jpg"');
        $out = (new HoldSlideshow())->apply($html, ['b.webp']);
        expect($out)->toContain('<img fetchpriority="high" loading="eager" data-no-lazy="1" class="el-image" src="/c/a.jpg"')
            ->toContain('<img loading="LAZY" data-no-lazy="1" class="el-image" src="/c/b.jpg"')
            ->and(substr_count($out, 'fetchpriority'))->toBe(1);
    });

    it('holds a slideshow below the first section only when it has the measured LCP', function () use ($img, $show, $page) {
        $html = $page('<p>text</p>', $show([$img('a'), $img('b')]));
        expect((new HoldSlideshow())->apply($html, ['other.webp']))->toBe($html);
        $t = new HoldSlideshow();
        $t->apply($html, ['a.webp']);
        expect($t->held)->toBe(1);
    });

    it('ignores a slideshow in the header menu', function () use ($img, $show, $page) {
        $html = str_replace('<main', '<header>' . $show([$img('a'), $img('b')]) . '</header><main', $page('<p>text</p>'));
        expect((new HoldSlideshow())->apply($html))->toBe($html);
    });

    it('holds each slideshow of the first section, with one script', function () use ($img, $show, $page) {
        $t = new HoldSlideshow();
        $out = $t->apply($page($show([$img('a'), $img('b')]) . $show([$img('c'), $img('d')])));
        expect($t->held)->toBe(2);
        expect($out)->toContain('src="/c/a.jpg" loading="lazy"')->toContain('src="/c/c.jpg" loading="lazy"')
            ->and(substr_count($out, '<img loading="LAZY"'))->toBe(2)
            ->and(substr_count($out, 'id="edgeperf-hold-slideshow"'))->toBe(1);
    });

    it('steps over scripts and comments inside slides', function () use ($img, $show, $page) {
        $script = '<script>var s = \'</div><img loading="lazy" src="x">\';</script><!-- </div> -->';
        $t = new HoldSlideshow();
        $out = $t->apply($page($show([$img('a') . $script, $img('b') . $script])));
        expect($t->held)->toBe(1);
        expect(substr_count($out, $script))->toBe(2)->and($out)->toContain('<img loading="LAZY" data-no-lazy="1" class="el-image" src="/c/b.jpg"');
    });

    it('leaves the page alone', function (string $body) use ($page) {
        $t = new HoldSlideshow();
        expect($t->apply($page($body)))->toBe($page($body))->and($t->held)->toBe(0);
    })->with([
        'video first' => [$show(['<video src="/v.mp4" uk-cover></video>', $img('b')])],
        'text over a video first' => [$show(['<iframe src="https://v.test/1"></iframe>' . $img('logo'), $img('b')])],
        'no image first' => [$show(['<h2>Title</h2>', $img('b')])],
        'one slide' => [$show([$img('a')])],
        'parallax' => [$show([$img('a'), $img('b')], 'parallax: true; parallax-target: !.uk-section')],
        'another slide first' => [$show([$img('a'), $img('b')], 'index: 1')],
        'slider' => ['<div uk-slider><div class="uk-slider-items"><div>' . $img('a') . '</div><div>' . $img('b') . '</div></div></div>'],
        'in a script' => ['<script>var s = \'' . $show([$img('a'), $img('b')]) . '\';</script>'],
        'not closed' => ['<div uk-slideshow><div class="uk-slideshow-items"><div>' . $img('a') . '<div>' . $img('b')],
    ]);

    it('is off by default', function () {
        expect(EdgePerf\Settings::fromArray([])->holdSlideshow)->toBeFalse()
            ->and(EdgePerf\Settings::fromArray(['hold_slideshow' => true])->holdSlideshow)->toBeTrue();
    });
});

/*
 * PCRE gives up on a tag of about 1 MB (an image pasted into the text as base64) and returns null, which a
 * (string) cast turned into an empty page.
 */
it('leaves a page alone when a tag is too long for the patterns', function (string $body) {
    $page = '<!doctype html><html><head><script src="/t/uikit.min.js"></script></head><body><div class="tm-page"><div uk-grid></div>'
        . '<img src="/hero.webp">' . $body . '</div></body></html>';
    $profile = Profile::fromArray(['pages' => ['/' => ['m' => ['lcp' => 'hero.webp', 't' => 0], 'd' => ['lcp' => 'hero.webp', 't' => 0]]]]);
    $optimizer = new Optimizer(new Settings(holdSlideshow: true), $profile, '/b');

    expect($optimizer->process($page, '/', 0) === $page)->toBeTrue()
        ->and($optimizer->report)->toBe(['skipped' => 'a tag is too long for the patterns']);
})->with([
    'pasted image' => ['<img alt="" src="data:image/png;base64,' . str_repeat('iVBORw0K', 150000) . '">'],
    'inline background' => ['<div style="background:url(data:image/png;base64,' . str_repeat('iVBORw0K', 150000) . ')"></div>'],
]);
