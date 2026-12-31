<?php

declare(strict_types=1);

use EdgePerf\PendingPurges;
use EdgePerf\Profile\RecordResult;
use EdgePerf\Settings;

// State that comes back from the database: the switches and the queue of held-back purges. Whatever is stored
// there (an older version's format, a value edited by hand), the defaults and limits must hold.

describe('Settings', function () {
    it('has three features off until the site owner turns them on', function () {
        $expected = ['defer' => true, 'lcp' => true, 'beacon' => true, 'fontPreload' => false, 'fontFallback' => true, 'holdPaint' => false, 'holdSlideshow' => false];

        expect(get_object_vars(new Settings()))->toBe($expected);
        expect(get_object_vars(Settings::fromArray([])))->toBe($expected);
    });

    it('reads each switch from its own stored key', function (string $key, string $property) {
        $default = get_object_vars(new Settings())[$property];

        expect(get_object_vars(Settings::fromArray([$key => !$default])))->toBe(array_replace(get_object_vars(new Settings()), [$property => !$default]));
    })->with([
        ['defer', 'defer'], ['lcp', 'lcp'], ['beacon', 'beacon'], ['font_preload', 'fontPreload'],
        ['font_fallback', 'fontFallback'], ['hold_paint', 'holdPaint'], ['hold_slideshow', 'holdSlideshow'],
    ]);

    it('keeps the default for a stored value that is not true or false', function () {
        $stored = ['defer' => 0, 'lcp' => '', 'beacon' => null, 'font_preload' => 1, 'font_fallback' => 'no', 'hold_paint' => 'yes', 'hold_slideshow' => [true]];

        expect(get_object_vars(Settings::fromArray($stored)))->toBe(get_object_vars(new Settings()));
    });
});

describe('PendingPurges state', function () {
    it('starts empty, due at 0', function () {
        $empty = PendingPurges::empty();

        expect([$empty->items, $empty->all, $empty->due, $empty->isEmpty()])->toBe([[], false, 0, true]);
    });

    it('is stored as one small JSON object with plain slashes', function () {
        expect(PendingPurges::empty()->withItem('/news/a/', 5)->toJson())->toBe('{"items":["/news/a/"],"all":false,"due":5}');
        expect(PendingPurges::empty()->withAll(9)->toJson())->toBe('{"items":[],"all":true,"due":9}');
    });

    it('reads a queued purge-all only from a stored true', function (string $json, bool $all) {
        expect(PendingPurges::fromJson($json)->all)->toBe($all);
    })->with([
        'true' => ['{"items":[],"all":true,"due":5}', true],
        'false' => ['{"items":["/a/"],"all":false,"due":5}', false],
        'missing' => ['{"items":["/a/"],"due":5}', false],
        'the number 1' => ['{"items":["/a/"],"all":1,"due":5}', false],
    ]);

    it('reads at most 200 stored pages, the first ones', function () {
        $pages = array_map(static fn(int $i): string => "/p{$i}/", range(1, 250));
        $queue = PendingPurges::fromJson((string) json_encode(['items' => $pages, 'all' => false, 'due' => 5]));

        expect($queue->items)->toBe(array_slice($pages, 0, 200));
    });

    it('reads the pages as a list when other values stood between them', function () {
        expect(PendingPurges::fromJson('{"items":[3,"/a/",null,"/b/"],"due":5}')->items)->toBe(['/a/', '/b/']);
    });
});

describe('RecordResult', function () {
    it('asks for no purge unless told to', function () {
        $result = new RecordResult('unchanged');

        expect([$result->status, $result->purgeAll, $result->purgePath])->toBe(['unchanged', false, null]);
    });
});
