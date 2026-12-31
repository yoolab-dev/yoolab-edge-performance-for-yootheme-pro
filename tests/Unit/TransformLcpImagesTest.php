<?php

declare(strict_types=1);

use EdgePerf\Transform\LcpImages;

// Edge cases of the LCP hints: what stays byte for byte, where the search stops, what a preload carries.
// Markup is reduced from YOOtheme 5.0.x pages, like in TransformTest.php.

describe('LcpImages: the measured image', function () {
    it('changes only the wrong guess, the measured image and the images after it', function () {
        $head = '<!doctype html><html><head><title>t</title><link rel="preload" as="image" href="/c/hero.webp" fetchpriority="high"></head>';
        $t = new LcpImages();
        $out = $t->apply($head . '<body class="x">'
            . '<img src="/c/guess.webp" fetchpriority="high">'
            . '<img class="el-image" src="/c/hero.webp" fetchpriority="low" alt="" loading="lazy">'
            . '<img src="/c/already.webp" loading="lazy">'
            . '<iframe src="https://v.test/1" loading="lazy"></iframe>'
            . '<img src="/c/last.webp" fetchpriority="low" loading="auto"></body></html>', 'hero.webp', null);

        expect($out)->toBe($head . '<body class="x">'
            . '<img src="/c/guess.webp">'
            . '<img fetchpriority="high" loading="eager" data-no-lazy="1" class="el-image" src="/c/hero.webp" alt="">'
            . '<img src="/c/already.webp" loading="lazy">'
            . '<iframe src="https://v.test/1" loading="lazy"></iframe>'
            . '<img loading="lazy" src="/c/last.webp"></body></html>');
        expect($t->hinted)->toBeTrue()
            ->and($t->yoothemeHintsDropped)->toBe(1)
            ->and($t->lazied)->toBe(1) // the image that was lazy already is not counted
            ->and($t->preload)->toBe('');
    });

    it('hints the image itself when its file name comes first elsewhere', function (string $before) {
        $t = new LcpImages();
        $out = $t->apply('<head></head><body>' . $before . '<img src="/c/hero.webp"><img src="/c/below.webp"></body>', 'hero.webp', null);

        expect($out)->toBe('<head></head><body>' . $before
            . '<img fetchpriority="high" loading="eager" data-no-lazy="1" src="/c/hero.webp"><img loading="lazy" src="/c/below.webp"></body>');
        expect($t->hinted)->toBeTrue()->and($t->lazied)->toBe(1);
    })->with([
        'in a script' => ['<script>var gallery = "<img src=\"/c/hero.webp\">";</script>'],
        'in text' => ['<p>Download: /c/hero.webp</p>'],
        'in a script, then in text' => ['<script>var first = "/c/hero.webp";</script><p><a href="#">/c/hero.webp</a></p>'],
    ]);

    it('leaves the page alone', function (string $html) {
        $t = new LcpImages();

        expect($t->apply($html, 'hero.webp', 'hero.webp'))->toBe($html);
        expect($t->hinted)->toBeFalse()
            ->and($t->yoothemeHintsDropped)->toBe(0)
            ->and($t->lazied)->toBe(0)
            ->and($t->preload)->toBe('');
    })->with([
        'a fragment without <body>' => ['<div><img src="/c/guess.webp" fetchpriority="high"><img src="/c/hero.webp"><img src="/c/below.webp"></div>'],
        'the tag never closes' => ['<body><img src="/c/guess.webp" fetchpriority="high"><img src="/c/hero.webp"'],
        'only in a script' => ['<body><img src="/c/guess.webp" fetchpriority="high"><script>var s = "<img src=\"/c/hero.webp\">";</script><img src="/c/below.webp"></body>'],
        'a <source> whose picture has no image' => ['<body><img src="/c/guess.webp" fetchpriority="high"><picture><source srcset="/c/hero.webp 640w"></picture><img src="/c/other.jpg"></body>'],
        'a <source> with no image after it' => ['<body><img src="/c/guess.webp" fetchpriority="high"><video><source src="/c/hero.webp"></video></body>'],
    ]);
});

describe('LcpImages: <picture>', function () {
    it('hints the picture\'s image and keeps the hints of everything after it', function () {
        $t = new LcpImages();
        $out = $t->apply('<body><picture><source type="image/webp" srcset="/c/lcp-640.webp 640w"><img src="/c/lcp.jpg" loading="lazy"></picture>'
            . '<img src="/c/already.webp" loading="lazy"><iframe src="https://v.test/1" loading="lazy"></iframe></body>', 'lcp-640.webp', null);

        expect($out)->toBe('<body><picture><source type="image/webp" srcset="/c/lcp-640.webp 640w"><img fetchpriority="high" loading="eager" data-no-lazy="1" src="/c/lcp.jpg"></picture>'
            . '<img src="/c/already.webp" loading="lazy"><iframe src="https://v.test/1" loading="lazy"></iframe></body>');
        expect($t->hinted)->toBeTrue()->and($t->lazied)->toBe(0);
    });

    // A browser closes the picture itself at the end of the page, so the next image still belongs to it.
    it('hints the next image when the picture is never closed, and lazy-loads the one right after', function () {
        $t = new LcpImages();
        $out = $t->apply('<body><picture><source srcset="/c/lcp-640.webp 640w"><img src="/c/lcp.jpg"><img src="/c/below.webp"></body>', 'lcp-640.webp', null);

        expect($out)->toBe('<body><picture><source srcset="/c/lcp-640.webp 640w"><img fetchpriority="high" loading="eager" data-no-lazy="1" src="/c/lcp.jpg">'
            . '<img loading="lazy" src="/c/below.webp"></body>');
        expect($t->hinted)->toBeTrue()->and($t->lazied)->toBe(1);
    });
});

describe('LcpImages: uk-img background', function () {
    $sources = fn(array $list): string => htmlspecialchars(json_encode($list, JSON_THROW_ON_ERROR), ENT_QUOTES);
    $page = fn(string $attribute): string => '<html><head><title>t</title></head><body><div class="uk-background-cover" data-sources="' . $attribute . '" uk-img></div><img src="/c/below.webp"></body></html>';

    it('writes one preload link before </head>, with the type and sizes of the source', function () use ($sources, $page) {
        $html = $page($sources([['type' => 'image/webp', 'srcset' => '/c/news-768.webp 768w, /c/news-1220.webp 1220w', 'sizes' => '(max-aspect-ratio: 1220/860) 142vh']]));
        $t = new LcpImages();
        $out = $t->apply($html, 'news-1220.webp', null);
        $link = '<link rel="preload" as="image" fetchpriority="high" imagesrcset="/c/news-768.webp 768w, /c/news-1220.webp 1220w" imagesizes="(max-aspect-ratio: 1220/860) 142vh" type="image/webp">' . "\n";

        expect($t->preload)->toBe($link)->and($t->hinted)->toBeTrue();
        expect($out)->toBe(str_replace(['</head>', '<img src'], [$link . '</head>', '<img loading="lazy" src'], $html));
    });

    it('preloads at full width and without a type when the source names neither', function () use ($sources, $page) {
        $t = new LcpImages();
        $t->apply($page($sources([['srcset' => '/c/news-768.webp 768w']])), 'news-768.webp', null);

        expect($t->preload)->toBe('<link rel="preload" as="image" fetchpriority="high" imagesrcset="/c/news-768.webp 768w" imagesizes="100vw">' . "\n");
    });

    it('escapes what the source holds, so a value cannot leave its attribute', function () use ($sources, $page) {
        $t = new LcpImages();
        $t->apply($page($sources([[
            'type' => 'image/webp" onload="alert(1)',
            'srcset' => '/c/news-768.webp?w=768&q=80 768w, /c/x.webp?a="b" 2x',
            'sizes' => '(width >= 960px) 50vw, "100vw"',
        ]])), 'news-768.webp', null);

        expect($t->preload)->toBe('<link rel="preload" as="image" fetchpriority="high"'
            . ' imagesrcset="/c/news-768.webp?w=768&amp;q=80 768w, /c/x.webp?a=&quot;b&quot; 2x"'
            . ' imagesizes="(width &gt;= 960px) 50vw, &quot;100vw&quot;"'
            . ' type="image/webp&quot; onload=&quot;alert(1)">' . "\n");
    });

    it('takes the source that holds the measured file, as a path segment', function () use ($sources, $page) {
        $t = new LcpImages();
        $t->apply($page($sources([
            ['type' => 'image/avif', 'srcset' => '/c/big-news-768.webp 768w'],
            ['type' => 'image/webp', 'srcset' => '/c/news-768.webp 768w'],
        ])), 'news-768.webp', null);

        expect($t->preload)->toContain('imagesrcset="/c/news-768.webp 768w"')->toContain('type="image/webp"')->not->toContain('avif');
    });

    it('steps over entries that are not image sources', function () use ($sources, $page) {
        $t = new LcpImages();
        $t->apply($page($sources([null, 'news-768.webp', ['type' => 'image/avif'], ['srcset' => 768], ['srcset' => '/c/news-768.webp 768w']])), 'news-768.webp', null);

        expect($t->preload)->toBe('<link rel="preload" as="image" fetchpriority="high" imagesrcset="/c/news-768.webp 768w" imagesizes="100vw">' . "\n");
    });

    it('writes no preload when no source holds the measured file, but still lazy-loads what follows', function () use ($sources) {
        $html = '<head></head><body><div data-src="/c/news.jpg" data-sources="' . $sources([['type' => 'image/webp', 'srcset' => '/c/news-768.webp 768w']]) . '" uk-img></div><img src="/c/below.webp"></body>';
        $t = new LcpImages();

        expect($t->apply($html, 'news.jpg', null))->toBe(str_replace('<img src', '<img loading="lazy" src', $html));
        expect($t->preload)->toBe('')->and($t->hinted)->toBeFalse()->and($t->lazied)->toBe(1);
    });
});
