<?php

declare(strict_types=1);

use EdgePerf\Transform\FontPreload;

// Where the font preloads go, which URL each one carries, and when the page stays as it was.

describe('FontPreload', function () {
    $face = fn(string $src, string $more = ''): string => '@font-face{font-family:A;' . $more . 'src:' . $src . ' format("woff2")}';
    $link = fn(string $href): string => '<link rel="preload" href="' . $href . '" as="font" type="font/woff2" crossorigin>';

    it('writes one link per font file, each on its own line, right before the stylesheet', function () use ($face, $link) {
        $css = $face('url(../fonts/a-400.woff2)') . 'body{color:#111}' . $face('url(../fonts/b.woff2)', 'font-weight:400;')
            . $face('url(../fonts/b.woff2)', 'font-weight:700;'); // a variable font: two faces, one file
        $t = new FontPreload();
        $out = $t->apply('<head><meta charset="utf-8"><link rel="stylesheet" href="/t/css/theme.css?ver=1"><title>t</title></head>', fn(string $path): ?string => $path === '/t/css/theme.css' ? $css : null);

        expect($out)->toBe('<head><meta charset="utf-8">' . $link('/t/fonts/a-400.woff2') . "\n" . $link('/t/fonts/b.woff2') . "\n"
            . '<link rel="stylesheet" href="/t/css/theme.css?ver=1"><title>t</title></head>');
        expect($t->count)->toBe(2);
    });

    it('resolves the font URL against the folder of the stylesheet', function (string $url, string $href) use ($face, $link) {
        $t = new FontPreload();
        $out = $t->apply('<link rel="stylesheet" href="/a/b/css/theme.css">', fn(): string => $face($url));

        expect($out)->toBe($link($href) . "\n" . '<link rel="stylesheet" href="/a/b/css/theme.css">');
        expect($t->count)->toBe(1);
    })->with([
        'one folder up' => ['url(../fonts/x.woff2)', '/a/b/fonts/x.woff2'],
        'two folders up' => ['url(../../fonts/x.woff2)', '/a/fonts/x.woff2'],
        'same folder' => ['url(x.woff2)', '/a/b/css/x.woff2'],
        'same folder with ./' => ['url(./fonts/x.woff2)', '/a/b/css/fonts/x.woff2'],
        'quoted' => ['url("../fonts/x.woff2")', '/a/b/fonts/x.woff2'],
        'absolute path kept' => ['url(/fonts/x.woff2)', '/fonts/x.woff2'],
        'full URL kept' => ['url(https://cdn.test/fonts/x.woff2)', 'https://cdn.test/fonts/x.woff2'],
    ]);

    it('goes on to the next face after one without a woff2 file', function () use ($link) {
        $css = '@font-face{font-family:A;src:url(../fonts/old.woff) format("woff")}@font-face{font-family:B;src:url(../fonts/b.woff2) format("woff2")}';
        $t = new FontPreload();
        $out = $t->apply('<link rel="stylesheet" href="/t/css/theme.css">', fn(): string => $css);

        expect($out)->toBe($link('/t/fonts/b.woff2') . "\n" . '<link rel="stylesheet" href="/t/css/theme.css">');
        expect($t->count)->toBe(1);
    });

    it('reads the stylesheet path the way a browser does and escapes the font URL', function () use ($face, $link) {
        $read = [];
        $out = (new FontPreload())->apply('<link rel="stylesheet" href="/sites/a&amp;b/css/theme.css?ver=1">', function (string $path) use (&$read, $face): string {
            $read[] = $path;

            return $face('url(../fonts/x.woff2)');
        });

        expect($read)->toBe(['/sites/a&b/css/theme.css']);
        expect($out)->toStartWith($link('/sites/a&amp;b/fonts/x.woff2') . "\n");
    });

    it('leaves the page alone', function (string $html, ?string $css) {
        $t = new FontPreload();

        expect($t->apply($html, fn(string $path): ?string => $css))->toBe($html);
        expect($t->count)->toBe(0);
    })->with([
        'no theme stylesheet' => ['<head><link rel="stylesheet" href="/t/css/custom.css"></head>', '@font-face{font-family:A;src:url(a.woff2)}'],
        'a stylesheet that cannot be read' => ['<head><link rel="stylesheet" href="/t/css/theme.css"></head>', null],
        'a URL that cannot be parsed' => ['<head><link rel="stylesheet" href="http:///css/theme.css"></head>', null],
        'no @font-face' => ['<head><link rel="stylesheet" href="/t/css/theme.css"></head>', 'body{font-family:Arial}'],
        'only other scripts' => ['<head><link rel="stylesheet" href="/t/css/theme.css"></head>', '@font-face{font-family:A;unicode-range:u+0400-045f;src:url(a-cyr.woff2)}'],
        'no woff2 file' => ['<head><link rel="stylesheet" href="/t/css/theme.css"></head>', '@font-face{font-family:A;src:url(a.ttf)}'],
    ]);
});
