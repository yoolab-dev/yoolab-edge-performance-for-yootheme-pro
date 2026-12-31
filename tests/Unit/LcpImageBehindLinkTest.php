<?php

declare(strict_types=1);

use EdgePerf\Transform\LcpImages;

// A link to the measured file paints nothing. Taken for the LCP element, it made the image itself load lazily:
// the opposite of what the measurement was for.

describe('LcpImages: a link to the measured file', function () {
    it('hints the image, not the link around it that opens the same file', function (?string $mobile, ?string $desktop, string $image) {
        $t = new LcpImages();
        $out = $t->apply('<head></head><body><a class="el-link" href="/c/hero.webp" data-type="image"><img src="/c/hero.webp"></a><img src="/c/below.webp"></body>', $mobile, $desktop);

        expect($out)->toBe('<head></head><body><a class="el-link" href="/c/hero.webp" data-type="image">' . $image . '</a><img loading="lazy" src="/c/below.webp"></body>');
    })->with([
        'measured on small screens' => ['hero.webp', null, '<img fetchpriority="high" loading="eager" data-no-lazy="1" src="/c/hero.webp">'],
        'measured on large screens only' => [null, 'hero.webp', '<img src="/c/hero.webp">'],
    ]);

    it('steps over a link before the image', function (string $link) {
        $t = new LcpImages();
        $out = $t->apply('<head></head><body>' . $link . '<img src="/c/above.webp"><img src="/c/hero.webp"><img src="/c/below.webp"></body>', 'hero.webp', 'hero.webp');

        expect($out)->toBe('<head></head><body>' . $link
            . '<img src="/c/above.webp"><img fetchpriority="high" loading="eager" data-no-lazy="1" src="/c/hero.webp"><img loading="lazy" src="/c/below.webp"></body>');
        expect($t->hinted)->toBeTrue()->and($t->lazied)->toBe(1);
    })->with([
        'a text link' => ['<a href="/c/hero.webp">Full size</a>'],
        'single quotes, a full address' => ["<a href='https://site.test/c/hero.webp' download>Download</a>"],
        'no quotes' => ['<a href=/c/hero.webp>Full size</a>'],
        'capitals, a folder with a space' => ['<A HREF="/my files/c/hero.webp">Full size</A>'],
        'a preload in the body' => ['<link rel="preload" as="image" href="/c/hero.webp">'],
        'an image map' => ['<map name="m"><area shape="rect" coords="0,0,1,1" href="/c/hero.webp"></map>'],
    ]);

    it('still takes a link that shows the file as its own background', function () {
        $t = new LcpImages();
        $html = '<head></head><body><a class="uk-background-cover" href="/c/hero.webp" data-src="/c/hero.webp" uk-img></a><img src="/c/below.webp"></body>';

        expect($t->apply($html, 'hero.webp', null))->toBe(str_replace('<img src', '<img loading="lazy" src', $html));
        expect($t->hinted)->toBeFalse()->and($t->lazied)->toBe(1);
    });

    it('leaves every image alone when only links hold the file', function () {
        $t = new LcpImages();
        $html = '<head></head><body><a href="/c/hero.webp">Full size</a><img src="/c/other.webp"></body>';

        expect($t->apply($html, 'hero.webp', 'hero.webp'))->toBe($html);
        expect($t->hinted)->toBeFalse()->and($t->lazied)->toBe(0);
    });
});
