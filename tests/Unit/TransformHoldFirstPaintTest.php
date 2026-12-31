<?php

declare(strict_types=1);

use EdgePerf\Transform\HoldFirstPaint;

// The link's target when the section's own id holds character references.

describe('HoldFirstPaint', function () {
    it('reads the section\'s id the way a browser does before encoding it for the link', function (string $id, string $fragment) {
        $html = '<html><head><title>x</title></head><body><main id="tm-main"><div class="uk-section">a</div><div id="' . $id . '" class="uk-section">b</div></main></body></html>';
        $t = new HoldFirstPaint();

        expect($t->apply($html))->toBe(str_replace('</head>', '<link rel="expect" href="#' . $fragment . '" blocking="render">' . "\n</head>", $html));
        expect($t->held)->toBeTrue();
    })->with([
        'ampersand' => ['q&amp;a', 'q%26a'],
        'double quote' => ['the-&quot;fold&quot;', 'the-%22fold%22'],
        'apostrophe' => ['it&apos;s', 'it%27s'],
        'non-ASCII' => ['über', '%C3%BCber'],
    ]);
});
