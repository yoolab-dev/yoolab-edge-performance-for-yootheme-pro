<?php

declare(strict_types=1);

use EdgePerf\Transform\FontFallback;

// The exact stylesheet copy and link the fallback fonts leave behind, and when the page stays as it was.

describe('FontFallback: the stylesheet copy', function () {
    $metric = fn(string $family, float $size = 90.0, float $ascent = 100.0, float $descent = 30.0, string $weight = '400'): array
        => ['family' => $family, 'weight' => $weight, 'style' => 'normal', 'size' => $size, 'ascent' => $ascent, 'descent' => $descent];
    $face = fn(string $family, string $numbers = 'size-adjust:90%;ascent-override:100%;descent-override:30%', string $weight = '400'): string
        => '@font-face{font-family:"' . $family . ' Fallback";font-weight:' . $weight . ';font-style:normal;src:local("Arial"),local("Liberation Sans");' . $numbers . ';line-gap-override:0%}';

    it('puts the fallback faces first and changes nothing else but font stacks and relative URLs', function () use ($metric, $face) {
        $t = new FontFallback();
        $out = $t->rewrite(
            '@font-face{font-family:"PT Serif";src:url("../fonts/pt.woff2") format("woff2")}body{font-family:"PT Serif",serif;color:#111}'
            . '@font-face{font-family:Montserrat;font-weight:700;src:url(../fonts/m.woff2)}.h{font-family:Montserrat}.i{color:red}',
            [$metric('PT Serif'), $metric('Montserrat', weight: '700')],
            '/t/css',
        );

        expect($out)->toBe($face('PT Serif') . $face('Montserrat', weight: '700')
            . '@font-face{font-family:"PT Serif";src:url("/t/fonts/pt.woff2") format("woff2")}body{font-family:"PT Serif","PT Serif Fallback",serif;color:#111}'
            . '@font-face{font-family:Montserrat;font-weight:700;src:url(/t/fonts/m.woff2)}.h{font-family:Montserrat,"Montserrat Fallback"}.i{color:red}');
        expect($t->faces)->toBe(2);
    });

    it('rounds each metric to the nearest whole percent', function () use ($metric, $face) {
        $css = '@font-face{font-family:Montserrat;src:url(/m.woff2)}';

        expect((new FontFallback())->rewrite($css, [$metric('Montserrat', 96.86, 107.5, 29.4)], '/t/css'))
            ->toBe($face('Montserrat', 'size-adjust:97%;ascent-override:108%;descent-override:29%') . $css);
        expect((new FontFallback())->rewrite($css, [$metric('Montserrat', 60.33, 149.18, 49.73)], '/t/css'))
            ->toBe($face('Montserrat', 'size-adjust:60%;ascent-override:149%;descent-override:50%') . $css);
    });

    it('goes on to the next measured family after one the stylesheet does not declare', function () use ($metric, $face) {
        $css = '@font-face{font-family:Montserrat;src:url(/m.woff2)}h1{font-family:Montserrat}';
        $t = new FontFallback();

        expect($t->rewrite($css, [$metric('Not In Theme'), $metric('Montserrat')], '/t/css'))
            ->toBe($face('Montserrat') . '@font-face{font-family:Montserrat;src:url(/m.woff2)}h1{font-family:Montserrat,"Montserrat Fallback"}');
        expect($t->faces)->toBe(1);
    });

    it('finds a declared family in hand-formatted CSS', function () use ($metric, $face) {
        $out = (new FontFallback())->rewrite('@font-face { src: url(/m.woff2); font-family: Montserrat } h1 { font-family: Montserrat, sans-serif; }', [$metric('Montserrat')], '/t/css');

        expect($out)->toBe($face('Montserrat') . '@font-face { src: url(/m.woff2); font-family: Montserrat } h1 { font-family: Montserrat,"Montserrat Fallback", sans-serif; }');
    });

    it('resolves a relative url() against the folder of the original stylesheet', function (string $url, string $baseDir, string $expected) use ($metric) {
        $css = '@font-face{font-family:Montserrat;src:url(/m.woff2)}';
        $out = (string) (new FontFallback())->rewrite($css . '.a{background:' . $url . '}', [$metric('Montserrat')], $baseDir);

        expect($out)->toEndWith($css . '.a{background:' . $expected . '}');
    })->with([
        'one folder up' => ['url(../images/x.svg)', '/t/css', 'url(/t/images/x.svg)'],
        'two folders up' => ['url(../../images/x.svg)', '/a/b/css', 'url(/a/images/x.svg)'],
        'same folder' => ['url(x.svg)', '/t/css', 'url(/t/css/x.svg)'],
        'same folder with ./' => ['url(./images/x.svg)', '/t/css', 'url(/t/css/images/x.svg)'],
        'double quotes kept' => ['url("../images/x.svg")', '/t/css', 'url("/t/images/x.svg")'],
        'single quotes kept' => ["url('../images/a b.svg')", '/t/css', "url('/t/images/a b.svg')"],
        'base folder with a trailing slash' => ['url(../images/x.svg)', '/t/css/', 'url(/t/images/x.svg)'],
        'absolute path untouched' => ['url(/images/x.svg)', '/t/css', 'url(/images/x.svg)'],
        'full URL untouched' => ['url(https://cdn.test/x.svg)', '/t/css', 'url(https://cdn.test/x.svg)'],
        'fragment untouched' => ['url(#gradient)', '/t/css', 'url(#gradient)'],
    ]);
});

describe('FontFallback: the page', function () {
    $css = '@font-face{font-family:Montserrat;src:url(../fonts/m.woff2)}h1{font-family:Montserrat}';
    $metrics = [['family' => 'Montserrat', 'weight' => '400', 'style' => 'normal', 'size' => 90.0, 'ascent' => 100.0, 'descent' => 30.0]];

    it('publishes the copy under a name made from its content and swaps a link without a query string', function () use ($css, $metrics) {
        $published = [];
        $t = new FontFallback();
        $out = $t->apply('<head><link rel="stylesheet" href="/t/css/theme.css"><title>t</title></head>', $metrics, fn(string $path): ?string => $path === '/t/css/theme.css' ? $css : null, function (string $hash, string $content) use (&$published): string {
            $published[] = [$hash, $content];

            return '/up/edgeperf/theme-' . $hash . '.css';
        });

        expect($published)->toHaveCount(1);
        [$hash, $content] = $published[0];
        expect($content)->toBe((new FontFallback())->rewrite($css, $metrics, '/t/css'))->toContain('url(/t/fonts/m.woff2)');
        expect($hash)->toBe(substr(hash('sha256', $content), 0, 16));
        expect($out)->toBe('<head><link rel="stylesheet" href="/up/edgeperf/theme-' . $hash . '.css"><title>t</title></head>');
        expect($t->href)->toBe('/up/edgeperf/theme-' . $hash . '.css')->and($t->faces)->toBe(1);
    });

    it('escapes the published URL in the link and keeps it as it is for the report', function () use ($css, $metrics) {
        $t = new FontFallback();
        $out = $t->apply('<link href="/t/css/theme.css?ver=17" rel="stylesheet">', $metrics, fn(): string => $css, fn(): string => '/up/theme.css?v=1&h="2"');

        expect($out)->toBe('<link href="/up/theme.css?v=1&amp;h=&quot;2&quot;" rel="stylesheet">');
        expect($t->href)->toBe('/up/theme.css?v=1&h="2"');
    });

    it('reads the stylesheet path the way a browser does, with references decoded', function () use ($css, $metrics) {
        $read = [];
        $published = '';
        (new FontFallback())->apply('<link href="/sites/a&amp;b/css/theme.css?ver=17" rel="stylesheet">', $metrics, function (string $path) use (&$read, $css): string {
            $read[] = $path;

            return $css;
        }, function (string $hash, string $content) use (&$published): string {
            $published = $content;

            return '/up/theme.css';
        });

        expect($read)->toBe(['/sites/a&b/css/theme.css']);
        expect($published)->toContain('url(/sites/a&b/fonts/m.woff2)');
    });

    it('leaves the page alone and publishes nothing when the stylesheet cannot be read', function (string $href) use ($metrics) {
        $html = '<head><link rel="stylesheet" href="' . $href . '"></head>';
        $t = new FontFallback();

        expect($t->apply($html, $metrics, fn(string $path): ?string => null, fn(): never => throw new RuntimeException('should not publish')))->toBe($html);
        expect($t->href)->toBe('')->and($t->faces)->toBe(0);
    })->with([
        'no such file' => ['/t/css/theme.css?ver=17'],
        'a URL that cannot be parsed' => ['http:///css/theme.css'],
    ]);

    it('leaves the page alone when the copy cannot be published', function () use ($css, $metrics) {
        $html = '<head><link rel="stylesheet" href="/t/css/theme.css?ver=17"></head>';
        $t = new FontFallback();

        expect($t->apply($html, $metrics, fn(): string => $css, fn(): ?string => null))->toBe($html);
        expect($t->href)->toBe('');
    });
});
