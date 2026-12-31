<?php

declare(strict_types=1);

use EdgePerf\Transform\PreinitLayout;

// Limits and "leave it alone" cases of the pre-initialised layout. Option spellings are the ones YOOtheme 5.0.x
// prints (`minHeight: 360;`, `offset-top: true;`) or UIkit 3.25 documents (`first-column`).

describe('PreinitLayout: stacked grids', function () {
    it('reads the first-column class in UIkit\'s hyphenated spelling', function () {
        $html = '<ul class="uk-child-width-1-1" uk-grid="first-column: tm-first"><li></li><li></li></ul>';

        expect((new PreinitLayout())->apply($html))
            ->toBe('<ul class="uk-grid uk-child-width-1-1 uk-grid-stack" uk-grid="first-column: tm-first"><li class="tm-first"></li><li class="tm-first uk-grid-margin"></li></ul>');
    });

    it('keeps looking after a grid it leaves alone', function (string $left) {
        $t = new PreinitLayout();
        $out = $t->apply($left . '<div class="uk-child-width-1-1" uk-grid><p></p><p></p></div>');

        expect($out)->toEndWith('<div class="uk-grid uk-child-width-1-1 uk-grid-stack" uk-grid><p class="uk-first-column"></p><p class="uk-first-column uk-grid-margin"></p></div>')
            ->and(substr_count($out, 'uk-grid-stack'))->toBe(1)
            ->and($t->stats['grid_stack'])->toBe(1);
    })->with([
        'responsive widths' => ['<div class="uk-child-width-1-1 uk-child-width-1-2@m" uk-grid><div></div><div></div></div>'],
        'single item' => ['<div class="uk-child-width-1-1" uk-grid><div></div></div>'],
        'item with its own width' => ['<div class="uk-child-width-1-1" uk-grid><div></div><div class="uk-width-1-2@m"></div></div>'],
    ]);

    it('adds only the classes an item does not have yet', function () {
        $t = new PreinitLayout();
        $out = $t->apply('<div class="uk-grid uk-child-width-1-1" uk-grid><div class="uk-first-column"></div>'
            . '<div class="uk-grid-margin uk-first-column"></div><div class="uk-grid-margin"></div></div>');

        expect($out)->toBe('<div class="uk-grid uk-child-width-1-1 uk-grid-stack" uk-grid><div class="uk-first-column"></div>'
            . '<div class="uk-grid-margin uk-first-column"></div><div class="uk-grid-margin uk-first-column"></div></div>');
        expect($t->stats)->toBe(['grid' => 0, 'grid_stack' => 1, 'slideshow' => 0, 'height_viewport' => 0]);
    });

    // UIkit reads the parallax option as a length: `0`, `false` in any case and an empty value are all no parallax.
    it('stacks a grid whose masonry and parallax options are switched off', function (string $options) {
        $t = new PreinitLayout();
        $out = $t->apply('<div class="uk-child-width-1-1" uk-grid="' . $options . '"><div></div><div></div></div>');

        expect($out)->toBe('<div class="uk-grid uk-child-width-1-1 uk-grid-stack" uk-grid="' . $options . '">'
            . '<div class="uk-first-column"></div><div class="uk-first-column uk-grid-margin"></div></div>');
        expect($t->stats['grid_stack'])->toBe(1);
    })->with([
        'both off' => ['masonry: false; parallax: 0'],
        'upper case' => ['parallax: FALSE'],
        'empty value' => ['parallax: ;'],
    ]);
});

describe('PreinitLayout: links that hold only an icon', function () {
    it('hides a slideshow\'s arrows and the menu button until UIkit drew their icon', function () {
        expect(PreinitLayout::CSS)->toEndWith('{position:relative}'
            . '[uk-slidenav-previous]:not(.uk-icon),[uk-slidenav-next]:not(.uk-icon){visibility:hidden}'
            . ':has(>[uk-navbar-toggle-icon]:only-child:not(.uk-icon)){visibility:hidden}');
    });

    // A browser drops a whole rule when it does not know one of its selectors.
    it('keeps :has() out of the rule for the arrows', function () {
        preg_match_all('/([^{}]+)\{[^{}]*\}/', PreinitLayout::CSS, $rules);
        $arrows = array_values(array_filter($rules[1], static fn(string $selectors): bool => str_contains($selectors, 'uk-slidenav')));

        expect($arrows)->toBe(['[uk-slidenav-previous]:not(.uk-icon),[uk-slidenav-next]:not(.uk-icon)']);
    });
});

describe('PreinitLayout: uk-margin row gap', function () {
    it('accepts a size that the theme states again with the same value', function () {
        expect(PreinitLayout::marginGapCss('.uk-margin-small-top{margin-top:10px!important}@media (min-width:1200px){.uk-margin-small-top{margin-top:10px!important}}'))
            ->toBe(':where([uk-margin=""]:not(:has(>.uk-first-column))){row-gap:10px}');
    });
});

describe('PreinitLayout: slideshow height', function () {
    $show = fn(string $options, string $list = '<div class="uk-slideshow-items">'): string => '<div uk-slideshow="' . $options . '">' . $list . '</div></div>';

    it('leaves a slideshow alone when a side of its ratio is zero', function (string $ratio) use ($show) {
        $t = new PreinitLayout();

        expect($t->apply($show('ratio: ' . $ratio)))->toBe($show('ratio: ' . $ratio));
        expect($t->stats['slideshow'])->toBe(0);
    })->with(['0:9', '16:0', '0.0:9', '16:0.0']);

    it('takes any ratio above zero, decimals included', function (string $ratio, string $css) use ($show) {
        $t = new PreinitLayout();

        expect($t->apply($show('ratio: ' . $ratio)))->toBe($show('ratio: ' . $ratio, '<div style="aspect-ratio:' . $css . '" class="uk-slideshow-items">'));
        expect($t->stats['slideshow'])->toBe(1);
    })->with([
        'square' => ['1:1', '1/1'],
        'cinema' => ['2.35:1', '2.35/1'],
        'portrait' => ['1:2', '1/2'],
        'below one' => ['0.5:0.25', '0.5/0.25'],
    ]);

    it('sizes a slideshow that comes after one without a ratio', function () use ($show) {
        $t = new PreinitLayout();
        $out = $t->apply($show('ratio: false') . $show('ratio: 4:3', '<ul class="uk-slideshow-items">'));

        expect($out)->toBe($show('ratio: false') . $show('ratio: 4:3', '<ul style="aspect-ratio:4/3" class="uk-slideshow-items">'));
        expect($t->stats['slideshow'])->toBe(1);
    });

    it('writes a minimum or maximum height from one pixel up', function () use ($show) {
        $t = new PreinitLayout();
        $out = $t->apply($show('minHeight: 1; maxHeight: 0') . $show('minHeight: 0; maxHeight: 1'));

        expect($out)->toBe($show('minHeight: 1; maxHeight: 0', '<div style="aspect-ratio:16/9;min-height:1px" class="uk-slideshow-items">')
            . $show('minHeight: 0; maxHeight: 1', '<div style="aspect-ratio:16/9;max-height:1px" class="uk-slideshow-items">'));
        expect($t->stats['slideshow'])->toBe(2);
    });

    it('writes no height for a value that is not a number', function () use ($show) {
        expect((new PreinitLayout())->apply($show('minHeight: auto; maxHeight: none')))
            ->toBe($show('minHeight: auto; maxHeight: none', '<div style="aspect-ratio:16/9" class="uk-slideshow-items">'));
    });
});

describe('PreinitLayout: viewport height', function () {
    it('returns the tag as it was when the height depends on other elements', function (string $options) {
        $html = '<div class="uk-section" uk-height-viewport="' . $options . '"><p>text</p></div>';
        $t = new PreinitLayout();

        expect($t->apply($html))->toBe($html);
        expect($t->stats['height_viewport'])->toBe(0);
    })->with([
        'offset-bottom true' => ['offset-bottom: true'],
        'offset-bottom selector' => ['offset-top: true; offset-bottom: !.uk-section +'],
        'expand' => ['expand: true'],
    ]);

    it('counts the elements it sized', function () {
        $t = new PreinitLayout();
        $out = $t->apply('<div uk-height-viewport></div><div uk-height-viewport="expand: true"></div><div class="x" uk-height-viewport="offset-bottom: 20"></div>');

        expect($out)->toBe('<div style="min-height:100vh" uk-height-viewport></div><div uk-height-viewport="expand: true"></div>'
            . '<div style="min-height:calc(100vh - 20vh)" class="x" uk-height-viewport="offset-bottom: 20"></div>');
        expect($t->stats)->toBe(['grid' => 0, 'grid_stack' => 0, 'slideshow' => 0, 'height_viewport' => 2]);
    });
});
