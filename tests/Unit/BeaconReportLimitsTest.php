<?php

declare(strict_types=1);

use EdgePerf\Profile\BeaconReport;
use EdgePerf\Profile\InvalidReport;

// Every limit of a report, on both sides. A report is anonymous input that ends up in the stored profile, in
// cache purges and, for fonts, in a published stylesheet: a limit that moves by one is a silent change.

describe('BeaconReport limits', function () {
    beforeEach(function () {
        $this->report = static fn(array $fields): BeaconReport => BeaconReport::fromArray($fields + ['v' => 1, 'path' => '/', 'vc' => 'd']);
        $this->font = static fn(array $changes = []): array => $changes + ['f' => 'Inter', 'w' => '400', 's' => 'normal', 'sa' => 100, 'a' => 90, 'd' => 20];
    });

    it('takes a path of 200 bytes and refuses 201', function () {
        $path = '/' . str_repeat('a', 199);

        expect(($this->report)(['path' => $path, 'off' => 1])->path)->toBe($path);
        expect(fn() => ($this->report)(['path' => $path . 'a', 'off' => 1]))->toThrow(InvalidReport::class, 'invalid path');
    });

    it('takes a header offset from 0 to 400 pixels', function (int $offset) {
        expect(($this->report)(['off' => $offset])->offset)->toBe($offset);
    })->with([0, 1, 400]);

    it('refuses a header offset outside 0 to 400 pixels', function (mixed $offset) {
        expect(fn() => ($this->report)(['off' => $offset]))->toThrow(InvalidReport::class, 'invalid offset');
    })->with([-1, 401, '80', 80.0]);

    it('takes 16 font faces and refuses 17', function () {
        expect(($this->report)(['fonts' => array_fill(0, 16, ($this->font)())])->fonts)->toHaveCount(16);
        expect(fn() => ($this->report)(['fonts' => array_fill(0, 17, ($this->font)())]))->toThrow(InvalidReport::class, 'invalid fonts');
    });

    it('stores a font face as family, weight, style and three float metrics', function () {
        expect(($this->report)(['fonts' => [($this->font)(['s' => 'italic', 'w' => '700', 'sa' => 104.5])]])->fonts)
            ->toBe([['family' => 'Inter', 'weight' => '700', 'style' => 'italic', 'size' => 104.5, 'ascent' => 90.0, 'descent' => 20.0]]);
    });

    it('takes font metrics at both ends of their ranges', function (string $key, int $value) {
        $fonts = ($this->report)(['fonts' => [($this->font)([$key => $value])]])->fonts;

        expect($fonts[0][['sa' => 'size', 'a' => 'ascent', 'd' => 'descent'][$key]])->toBe((float) $value);
    })->with([
        'size-adjust 50%' => ['sa', 50], 'size-adjust 150%' => ['sa', 150],
        'ascent 60%' => ['a', 60], 'ascent 180%' => ['a', 180],
        'descent 5%' => ['d', 5], 'descent 70%' => ['d', 70],
    ]);

    it('refuses font metrics one step outside their ranges, and numbers sent as text', function (string $key, mixed $value) {
        expect(fn() => ($this->report)(['fonts' => [($this->font)([$key => $value])]]))->toThrow(InvalidReport::class, 'invalid font entry');
    })->with([
        'size-adjust 49%' => ['sa', 49], 'size-adjust 151%' => ['sa', 151], 'size-adjust as text' => ['sa', '100'],
        'ascent 59%' => ['a', 59], 'ascent 181%' => ['a', 181], 'ascent as text' => ['a', '90'],
        'descent 4%' => ['d', 4], 'descent 71%' => ['d', 71], 'descent as text' => ['d', '20'],
        'size-adjust just below' => ['sa', 49.99], 'descent just above' => ['d', 70.01],
    ]);

    it('refuses a font entry that is not a list of fields', function (mixed $entry) {
        expect(fn() => ($this->report)(['fonts' => [$entry]]))->toThrow(InvalidReport::class, 'invalid font entry');
    })->with(['text' => ['Inter'], 'a number' => [400], 'nothing' => [null], 'an empty list' => [[]]]);
});
