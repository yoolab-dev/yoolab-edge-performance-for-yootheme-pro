<?php

declare(strict_types=1);

use EdgePerf\Beacon;
use EdgePerf\InlineScript;

// The measurement script as it is printed into the page: one tag, its attributes escaped, its code inlined.

describe('Beacon::tag', function () {
    it('prints one script tag with the endpoint and the open measurements as attributes', function () {
        expect(Beacon::tag('/wp-json/edgeperf/v1/beacon', ['lcp:m', 'off:d']))->toBe(
            '<script id="edgeperf-beacon" data-edgeperf data-no-defer="1" data-no-optimize="1" data-cfasync="false"'
            . ' data-endpoint="/wp-json/edgeperf/v1/beacon" data-needs="lcp:m off:d">' . InlineScript::code('beacon') . "</script>\n",
        );
    });

    it('carries the nonce of the Content-Security-Policy right after the id', function () {
        expect(Beacon::tag('/e', [], 'r4nd0m'))->toStartWith('<script id="edgeperf-beacon" nonce="r4nd0m" data-edgeperf ');
    });

    it('escapes the endpoint and the measurements for an attribute', function () {
        $tag = Beacon::tag('/index.php?option=com_ajax&plugin=edgeperf&x="><script>', ['a"b', "c'd<"]);

        expect($tag)->toContain(' data-endpoint="/index.php?option=com_ajax&amp;plugin=edgeperf&amp;x=&quot;&gt;&lt;script&gt;" data-needs="a&quot;b c&#039;d&lt;">');
    });
});

describe('InlineScript::code', function () {
    it('inlines the script without its comments and indentation, one statement per line', function () {
        $code = InlineScript::code('beacon');

        expect($code)->toStartWith("(function () {\nvar s =")->toEndWith('})();');
        expect($code)->not->toContain('/*')->not->toMatch('/\n\s/')->not->toMatch('~^\s*//~m');
        expect($code)->toContain("return;\nvar vc = window.innerWidth >= 960 ? 'd' : 'm';");   // lines stay apart
        expect($code)->toContain("svg)\$/;\nfunction fileOf(url) {");                           // comment lines leave no gap
    });

    it('inlines the listener for the theme\'s labels in few bytes: it is on every page the plugin defers', function () {
        $code = InlineScript::code('theme-labels');

        expect($code)->toStartWith("document.addEventListener('uikit:init', function () {\ntry {\n")->toEndWith("} catch (e) {}\n});")
            ->toContain('.yootheme.theme.i18n;')
            ->not->toContain('/*')
            ->and(strlen($code))->toBeLessThan(250);
    });

    it('gives the same code on every call', function () {
        expect(InlineScript::code('hold-slideshow'))->toBe(InlineScript::code('hold-slideshow'))->toStartWith("(function () {\nfunction hold(root) {");
    });
});
