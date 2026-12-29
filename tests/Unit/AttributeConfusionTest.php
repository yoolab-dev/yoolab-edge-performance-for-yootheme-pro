<?php

declare(strict_types=1);

use EdgePerf\Html;
use EdgePerf\Optimizer;
use EdgePerf\Profile\Profile;
use EdgePerf\Settings;

/** What a browser reads: every element with its attributes. */
function elements(string $html): array
{
    $out = [];
    foreach (Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('*') as $node) {
        $attributes = [];
        foreach ($node->attributes as $attribute) {
            $attributes[$attribute->name] = $attribute->value;
        }
        $out[] = [$node->localName, $attributes];
    }

    return $out;
}

/** The whole plugin on a page, with everything on and everything learned. */
function optimized(string $html): string
{
    $settings = Settings::fromArray(['hold_paint' => true, 'hold_slideshow' => true]);
    $page = ['m' => ['lcp' => 'hero.webp', 't' => 1], 'd' => ['lcp' => 'hero.webp', 't' => 1]];

    return (new Optimizer($settings, Profile::fromArray(['offsets' => ['m' => [80], 'd' => [80]], 'pages' => ['/' => $page]]), '/beacon'))->process($html, '/', 2);
}

function page(string $content, string $slide = '<img src="/1.png">', string $section = '<div class="uk-section">'): string
{
    return '<html><head><script src="/uikit.min.js"></script></head><body><div class="tm-page"><div id="tm-main"><div class="uk-section">'
        . '<div uk-slideshow><div class="uk-slideshow-items"><div>' . $slide . '</div><div><img src="/x/hero.webp"></div></div></div></div>'
        . $section . '<div uk-grid><div>' . $content . '</div></div></div></div></div><p>It\'s "over"</p></body></html>';
}

// What an author may write: text in attributes, no event handler. WordPress up to 6.9 keeps these quotes.
it('never turns text in an attribute into attributes', function (string $img) {
    foreach ([page($img), page('', $img), page('', str_replace('/a.png', '/x/hero.webp', $img))] as $page) {
        $out = array_values(array_filter(elements(optimized($page)), static fn(array $e): bool => str_contains($e[1]['title'] ?? '', 'onerror')));
        expect($out)->toHaveCount(1, $page);
        expect($out[0][1])->not->toHaveKey('onerror')->toHaveKey('alt', elements($img)[3][1]['alt']);
    }
})->with([
    'loading' => ['<img src="/a.png" alt=\' loading="\' title="\' onerror=alert(1) x=\'">'],
    'fetchpriority' => ['<img src="/a.png" alt=\' fetchpriority="\' title="\' onerror=alert(1) x=\'">'],
    'style, double quotes' => ['<img src="/a.png" alt=" style=" title=" onerror=alert(1) " uk-height-viewport>'],
    'after a >' => ['<img src="/a.png" alt=\'> loading="\' title="\' onerror=alert(1) x=\'">'],
    'a whole tag' => ['<img src="/a.png" alt="<div uk-grid x" title=" onerror=alert(1) ">'],
]);

it('changes only values that patterns could misread', function (string $html, ?string $expected = null) {
    expect(Html::unambiguous($html))->toBe($expected ?? $html);
    expect(elements(Html::unambiguous($html)))->toBe(elements($html));
})->with([
    'ordinary markup' => ['<a href="/?a=b&amp;c=d" title="It\'s fine" data-x=\'y\' hidden class=z>1 < 2 > 0</a>'],
    'single quotes with double inside' => ['<i data-a=\'{"b":1}\'></i>', '<i data-a="{&quot;b&quot;:1}"></i>'],
    'UIkit selector' => ['<i uk-x="target: > div"></i>', '<i uk-x="target: &gt; div"></i>'],
    'unquoted, ending in =' => ['<i a=b= c></i>', '<i a="b&#61;" c></i>'],
    'raw text' => ['<script>if (a<b) x=\'<i c=">">\'</script><style>a>b{}</style><textarea><i a=">"></textarea><!-- <i a=">"> -->'],
    'an unfinished tag' => ['<p>x</p><i a="b>'],
]);

it('adds nothing but its own attributes to random markup', function () {
    mt_srand(20261229);
    $pieces = [' loading="', ' fetchpriority="high"', ' class="', ' style="', ' id="', ' uk-grid ', ' uk-slideshow="ratio: 1:1"', ' onerror=alert(1) ', '>', '<', '"', '\'', '=', ' data-sources="', '/hero.webp', 'x', ' / ',
        '<div uk-grid ', '<img ', '<!--', '-->', '</div>', ' style=', ' class=', ' uk-height-viewport="offset-top: true"'];
    $names = ['alt', 'title', 'class', 'style', 'id', 'loading', 'uk-grid', 'uk-height-viewport', 'uk-slideshow', 'data-x'];
    $element = static function (string $tag, string $fixed) use ($names, $pieces): string {
        foreach ((array) array_rand(array_flip($names), 3) as $name) {
            $text = implode('', array_map(static fn(): string => $pieces[mt_rand(0, count($pieces) - 1)], range(0, mt_rand(0, 4))));
            $quote = ['"', "'", ''][mt_rand(0, 9) === 0 ? 2 : mt_rand(0, 1)];
            $fixed .= " {$name}=" . $quote . ($quote === '' ? preg_replace('/[\s>"\']/', '', $text) . 'z' : str_replace($quote, '', $text)) . $quote;
        }

        return "<{$tag} {$fixed}>";
    };
    $ours = ['class', 'style', 'loading', 'fetchpriority', 'data-no-lazy', 'data-edgeperf-hold', 'id'];
    // The marker proves the page has one element per tag we wrote; new ones would be text turned into tags.
    $shape = static fn(string $html): array => array_values(array_map(
        static fn(array $e): array => [$e[0], array_diff_key($e[1], array_flip($ours))],
        array_filter(elements($html), static fn(array $e): bool => !in_array($e[0], ['script', 'style', 'link', 'head'], true)),
    ));
    $optimized = 0;
    for ($i = 0; $i < 3000; $i++) {
        $page = page($element('img', 'src="/b.png"') . $element('div', 'uk-grid') . '</div>', $element('img', 'src="/a.png"'), $element('div', 'class="uk-section"'));
        $out = optimized($page);
        $optimized += (int) ($out !== $page);
        expect($shape($out))->toBe($shape($page), $page);
    }
    expect($optimized)->toBeGreaterThan(2900);
});
