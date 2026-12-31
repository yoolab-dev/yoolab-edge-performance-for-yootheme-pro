<?php

declare(strict_types=1);

use EdgePerf\InlineScript;
use EdgePerf\Transform\HoldSlideshow;

// The exact page a held slideshow leaves behind, and the cases at the edge of "hold" and "leave alone".

describe('HoldSlideshow', function () {
    $slide = fn(string $file, string $attrs = ' loading="lazy"'): string => '<div class="el-item"><img src="/c/' . $file . '.jpg"' . $attrs . '></div>';
    $show = fn(array $slides, string $options = ''): string => '<div' . ($options === '' ? ' uk-slideshow' : ' uk-slideshow="' . $options . '"') . '>'
        . '<div class="uk-slideshow-items">' . implode('', $slides) . '</div></div>';
    $page = fn(string $first, string $second = '<p>text</p>'): string => '<html><head></head><body><main id="tm-main">'
        . '<div class="uk-section">' . $first . '</div><div class="uk-section">' . $second . '</div></main></body></html>';
    // What every cache plugin's optimiser needs to leave the script alone, then the code of assets/hold-slideshow.js.
    $script = fn(string $nonce = ''): string => '<script id="edgeperf-hold-slideshow"' . $nonce . ' data-edgeperf data-no-defer="1" data-no-optimize="1" data-cfasync="false">'
        . InlineScript::code('hold-slideshow') . "</script>\n";

    it('changes only the slideshows it holds and adds one script before </body>', function () use ($slide, $show, $page, $script) {
        $t = new HoldSlideshow();
        $out = $t->apply($page($show([$slide('a'), $slide('b')]) . '<p>between</p>' . $show([$slide('c'), $slide('d', '')], 'autoplay: 1')));

        expect($out)->toBe('<html><head></head><body><main id="tm-main"><div class="uk-section">'
            . '<div data-edgeperf-hold uk-slideshow><div class="uk-slideshow-items">'
            . '<div class="el-item"><img data-no-lazy="1" src="/c/a.jpg" loading="lazy"></div>'
            . '<div class="el-item"><img loading="LAZY" data-no-lazy="1" src="/c/b.jpg"></div></div></div>'
            . '<p>between</p>'
            . '<div data-edgeperf-hold uk-slideshow="autoplay: 1"><div class="uk-slideshow-items">'
            . '<div class="el-item"><img data-no-lazy="1" src="/c/c.jpg" loading="lazy"></div>'
            . '<div class="el-item"><img loading="LAZY" data-no-lazy="1" src="/c/d.jpg"></div></div></div>'
            . '</div><div class="uk-section"><p>text</p></div></main>' . $script() . '</body></html>');
        expect($t->held)->toBe(2);
        expect(InlineScript::code('hold-slideshow'))->toContain("querySelectorAll('[data-edgeperf-hold]')");
    });

    it('gives the script the page\'s nonce, escaped', function () use ($slide, $show, $page, $script) {
        $out = (new HoldSlideshow())->apply($page($show([$slide('a'), $slide('b')])), [], 'r4nd"om');

        expect($out)->toContain('</main>' . $script(' nonce="r4nd&quot;om"') . '</body>');
    });

    it('holds an iframe in a later slide like an image', function () use ($slide, $show, $page) {
        $out = (new HoldSlideshow())->apply($page($show([$slide('a'), '<div class="el-item"><iframe src="https://v.test/1" loading="lazy"></iframe></div>'])));

        expect($out)->toContain('<div class="el-item"><iframe loading="LAZY" data-no-lazy="1" src="https://v.test/1"></iframe></div>');
    });

    it('keeps the first image as LcpImages hinted it', function () use ($slide, $show, $page) {
        $first = $slide('a', ' fetchpriority="high" loading="eager" data-no-lazy="1"');
        $t = new HoldSlideshow();
        $out = $t->apply($page($show([$first, $slide('b')])), ['a.jpg']);

        expect($out)->toContain('<div class="uk-slideshow-items">' . $first . '<div class="el-item"><img loading="LAZY" data-no-lazy="1" src="/c/b.jpg"></div></div>');
        expect($t->held)->toBe(1);
    });

    it('holds a slideshow that shows slide 1 first and has no parallax, however that is written', function (string $options) use ($slide, $show, $page) {
        $t = new HoldSlideshow();
        $out = $t->apply($page($show([$slide('a'), $slide('b')], $options)));

        expect($out)->toContain('<div data-edgeperf-hold uk-slideshow="' . $options . '">');
        expect($t->held)->toBe(1);
    })->with([
        'parallax: false',
        'parallax: 0',
        'index: 0',
        'index: ;', // UIkit reads an empty number as 0
    ]);

    it('reads tag names in any case', function () use ($show, $page) {
        $t = new HoldSlideshow();
        $out = $t->apply($page($show(['<DIV><IMG SRC="/c/a.jpg"></DIV>', '<DIV><IMG SRC="/c/b.jpg" LOADING="lazy"></DIV>'])));

        expect($out)->toContain('<div class="uk-slideshow-items"><DIV><img data-no-lazy="1" SRC="/c/a.jpg"></DIV><DIV><IMG loading="LAZY" data-no-lazy="1" SRC="/c/b.jpg"></DIV></div>');
        expect($t->held)->toBe(1);
    });

    it('holds a slideshow below the first section when a later slide has the measured LCP', function () use ($slide, $show, $page) {
        $t = new HoldSlideshow();
        $out = $t->apply($page('<p>text</p>', $show([$slide('a'), $slide('hero')])), ['other.jpg', 'hero.jpg']);

        expect($out)->toContain('<img loading="LAZY" data-no-lazy="1" src="/c/hero.jpg">');
        expect($t->held)->toBe(1);
    });

    it('matches the measured file only as a path segment', function () use ($slide, $show, $page) {
        $html = $page('<p>text</p>', $show([$slide('a'), $slide('big-hero')]));
        $t = new HoldSlideshow();

        expect($t->apply($html, ['hero.jpg']))->toBe($html);
        expect($t->held)->toBe(0);
    });

    it('does not count the second section itself as part of the first', function () use ($slide) {
        $html = '<html><head></head><body><main id="tm-main"><div class="uk-section"><p>text</p></div>'
            . '<div class="uk-section" uk-slideshow><div class="uk-slideshow-items">' . $slide('a') . $slide('b') . '</div></div></main></body></html>';
        $t = new HoldSlideshow();

        expect($t->apply($html))->toBe($html);
        expect($t->held)->toBe(0);
    });

    it('leaves a fragment without <body> alone', function () use ($slide, $show) {
        $html = '<main id="tm-main"><div class="uk-section">' . $show([$slide('a'), $slide('b')]) . '</div></main>';
        $t = new HoldSlideshow();

        expect($t->apply($html))->toBe($html);
        expect($t->held)->toBe(0);
    });
});
