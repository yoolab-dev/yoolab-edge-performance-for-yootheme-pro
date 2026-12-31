<?php

declare(strict_types=1);

use EdgePerf\Transform\DeferScripts;

// What DeferScripts reports and leaves alone, beside the cases in TransformTest.php.

describe('DeferScripts', function () {
    it('leaves a page without YOOtheme\'s scripts alone', function () {
        $html = '<head><script src="/j/jquery.min.js"></script><script src="/a/app.js" type="module"></script><script>var uikit = "/t/uikit.min.js";</script></head>';
        $t = new DeferScripts();

        expect($t->apply($html))->toBe($html);
        expect($t->deferred)->toBe(0)->and($t->reordered)->toBeFalse();
    });

    it('reports no reordering when the module script comes after UIkit', function () {
        $t = new DeferScripts();
        $out = $t->apply('<head><script src="/u/uikit.min.js"></script><script src="/a/newsletter.js" type="module"></script></head>');

        expect($out)->toBe('<head><script defer data-edgeperf data-no-defer="1" data-no-optimize="1" data-cfasync="false" src="/u/uikit.min.js"></script>'
            . '<script src="/a/newsletter.js" type="module"></script></head>');
        expect($t->deferred)->toBe(1)->and($t->reordered)->toBeFalse();
    });
});
