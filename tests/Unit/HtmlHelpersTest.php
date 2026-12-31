<?php

declare(strict_types=1);

use EdgePerf\Html;

// The string helpers every transform stands on, at their edges: a wrong answer here is wrong on every page.

describe('Html::themeCssPath', function () {
    it('reads the path of the theme stylesheet, without host and query string', function (string $link, string $path) {
        expect(Html::themeCssPath('<head>' . $link . '</head>'))->toBe($path);
    })->with([
        'plain' => ['<link rel="stylesheet" href="/t/css/theme.css">', '/t/css/theme.css'],
        'numbered, right to left, with a version' => ['<link rel="stylesheet" href="/t/css/theme.1.rtl.css?ver=3">', '/t/css/theme.1.rtl.css'],
        'full address, upper-case tag' => ['<LINK href="https://example.com/wp-content/themes/yootheme/css/theme.css" rel="stylesheet">', '/wp-content/themes/yootheme/css/theme.css'],
        'a reference in the folder name' => ['<link rel="stylesheet" href="/t/a&amp;b/css/theme.css">', '/t/a&b/css/theme.css'],
    ]);

    it('answers null when the page links no theme stylesheet', function () {
        expect(Html::themeCssPath('<link rel="stylesheet" href="/css/theme.min.css">'))->toBeNull()
            ->and(Html::themeCssPath('<p>/css/theme.css</p>'))->toBeNull();
    });

    it('answers an empty path, not an error, for an address that cannot be parsed', function () {
        expect(Html::themeCssPath('<link rel="stylesheet" href="http:///css/theme.css">'))->toBe('');
    });
});

describe('Html::unambiguous', function () {
    it('writes a value again when it holds a quote, an angle bracket or a final equals sign', function () {
        expect(Html::unambiguous("<img alt='a\"b' title=\"x>y\" data-x='a=' hidden>"))
            ->toBe('<img alt="a&quot;b" title="x&gt;y" data-x="a&#61;" hidden>');
    });

    it('reads a value without quotes whole, also when it ends in a quote', function () {
        expect(Html::unambiguous('<img alt=x">'))->toBe('<img alt="x&quot;">')
            ->and(Html::unambiguous("<img alt=a<b'>"))->toBe('<img alt="a&lt;b\'">');
    });

    it('keeps every byte of a tag that needs no change', function () {
        $tag = "<img  src='/a.webp'\n alt=plain data-x=\"1 = 2\" hidden / >";

        expect(Html::unambiguous($tag))->toBe($tag);
    });
});

describe('Html::outsideScripts', function () {
    it('changes the markup between the scripts and leaves the scripts alone', function () {
        expect(Html::outsideScripts('<p>a</p><SCRIPT type="x">var p = "<p>";</SCRIPT><p>b</p><script>c</script>', 'strtoupper'))
            ->toBe('<P>A</P><SCRIPT type="x">var p = "<p>";</SCRIPT><P>B</P><script>c</script>');
    });

    it('returns the page as it was when the pattern engine gives up', function () {
        $html = '<p>a</p><script>' . str_repeat('x', 5000) . '</script><p>b</p>';
        $limit = ini_set('pcre.backtrack_limit', '100');
        try {
            expect(Html::outsideScripts($html, 'strtoupper'))->toBe($html);
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
        }
    });
});

describe('Html::mainSections', function () {
    it('lists the sections after the start of the main content, with their positions', function () {
        $html = '<div class="uk-section"></div><main id="tm-main"><!-- <div class="uk-section"> -->'
            . '<script>var a = \'<div class="uk-section">\';</script>'
            . '<div class="uk-section uk-section-default" uk-x><section class="a uk-section"></section></div><div class="uk-sectionx"></div></main>';

        expect(Html::mainSections($html))->toBe([
            ['<div class="uk-section uk-section-default" uk-x>', 134],
            ['<section class="a uk-section">', 182],
        ]);
    });

    it('lists nothing without a main content, or without a section in it', function () {
        expect(Html::mainSections('<main><div class="uk-section"></div></main>'))->toBe([])
            ->and(Html::mainSections('<main id="tm-main"><p>x</p></main>'))->toBe([]);
    });
});

describe('Html::children', function () {
    it('lists the direct children and where their parent closes', function () {
        expect(Html::children('<ul><li>a<b>x</b></li><!-- <li> --><li>b</li></ul><p>', 4))->toBe([
            'tags' => [['<li>', 4], ['<li>', 35]],
            'end' => 45,
        ]);
    });

    it('does not go a level down after an element that closes itself', function () {
        expect(Html::children('<ul><li>a</li><x-icon/><li>b</li></ul><p>', 4))->toBe([
            'tags' => [['<li>', 4], ['<x-icon/>', 14], ['<li>', 23]],
            'end' => 33,
        ]);
    });

    it('knows an element without a closing tag in capitals too', function () {
        expect(Html::children('<ul><li>a<BR>b</li><li>c</li></ul>', 4))->toBe([
            'tags' => [['<li>', 4], ['<li>', 19]],
            'end' => 29,
        ]);
    });

    it('answers null when the parent does not close in the page', function () {
        expect(Html::children('<ul><li>a</li>', 4))->toBeNull();
    });
});

describe('Html::ukOptions', function () {
    it('reads the references of the attribute before it splits the options', function () {
        expect(Html::ukOptions('offset-bottom: &#039;!.uk-section +&#039;; cls: &quot;a&quot;'))
            ->toBe(['offset-bottom' => "'!.uk-section +'", 'cls' => '"a"']);
    });

    it('skips what is not an option and goes on with the next one', function () {
        expect(Html::ukOptions('; Ratio: 16:9; junk; : 5; minHeight : 300 ;'))->toBe(['ratio' => '16:9', 'minheight' => '300']);
    });
});

describe('Html::addStyle', function () {
    it('appends to the declarations that are there', function () {
        expect(Html::addStyle('<div class="a" STYLE="color:red; ">', 'x:1'))->toBe('<div class="a" style="color:red;x:1">');
    });

    it('starts without a semicolon in an empty style attribute', function (string $tag, string $styled) {
        expect(Html::addStyle($tag, 'x:1'))->toBe($styled);
    })->with([
        'empty' => ['<div style="">', '<div style="x:1">'],
        'only a semicolon' => ['<div class="a" style="; ">', '<div class="a" style="x:1">'],
    ]);

    it('creates the attribute right after the tag name', function () {
        expect(Html::addStyle('<DIV class="a">', 'x:1'))->toBe('<DIV style="x:1" class="a">');
    });
});

describe('Html::beforeHeadEnd and Html::beforeBodyEnd', function () {
    it('insert right before the closing tag, the last one for the body', function () {
        expect(Html::beforeHeadEnd('<head><title>a</title></HEAD><body></body>', '<x>'))->toBe('<head><title>a</title><x></HEAD><body></body>')
            ->and(Html::beforeBodyEnd('<body><pre></body></pre></BODY></html>', '<x>'))->toBe('<body><pre></body></pre><x></BODY></html>');
    });

    it('leave a page without that closing tag as it is', function () {
        expect(Html::beforeHeadEnd('<body>a</body>', '<x>'))->toBe('<body>a</body>')
            ->and(Html::beforeBodyEnd('<head></head><p>a', '<x>'))->toBe('<head></head><p>a');
    });
});
