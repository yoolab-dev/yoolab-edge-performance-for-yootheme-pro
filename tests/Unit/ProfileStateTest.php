<?php

declare(strict_types=1);

use EdgePerf\Profile\BeaconReport;
use EdgePerf\Profile\Profile;
use EdgePerf\Profile\Recorder;
use EdgePerf\Tests\Doubles\FixedBudget;
use EdgePerf\Tests\Doubles\MemoryStore;

// The learned profile is read back from one stored option and changed by anonymous reports. These cases fix what
// a damaged option turns into, where each "measure again" limit lies, and how far one report can move a value.

beforeEach(function () {
    $this->font = static fn(array $changes = []): array => $changes + ['f' => 'Inter', 'w' => '400', 's' => 'normal', 'sa' => 100, 'a' => 90, 'd' => 20];
    $this->fonts = static fn(array ...$fonts): BeaconReport => BeaconReport::fromArray(['v' => 1, 'path' => '/', 'vc' => 'd', 'fonts' => $fonts]);
    $this->face = static fn(mixed ...$samples): array => ['samples' => $samples, 't' => 0];
    $this->samples = static fn(Profile $profile, string $key = 'Inter|400|normal'): array => $profile->toArray()['fonts'][$key]['samples'] ?? [];
});

describe('Profile read from storage', function () {
    it('is empty when the stored value is not a list of fields', function (mixed $stored) {
        expect(Profile::fromArray($stored)->toArray())->toBe(['offsets' => ['m' => [], 'd' => []], 'pages' => [], 'fonts' => []]);
    })->with(['text' => ['a:0:{}'], 'nothing' => [null], 'a number' => [7], 'false' => [false]]);

    it('drops damaged pages and keeps the ones after them', function () {
        $good = ['m' => ['lcp' => 'a.webp', 't' => 5], 'd' => ['lcp' => '', 't' => 6]];
        $profile = Profile::fromArray(['pages' => [
            7 => $good,                                        // a path is text
            '/text/' => 'a.webp',
            '/no-time/' => ['m' => ['lcp' => 'a.webp']],
            '/no-image/' => ['m' => ['t' => 5]],
            '/time-as-text/' => ['m' => ['lcp' => 'a.webp', 't' => '5']],
            '/extra/' => ['m' => ['lcp' => 'a.webp', 't' => 5, 'more' => 1], 'tablet' => ['lcp' => 'b.webp', 't' => 5]],
            '/good/' => $good,
        ]]);

        expect($profile->toArray()['pages'])->toBe(['/extra/' => ['m' => ['lcp' => 'a.webp', 't' => 5]], '/good/' => $good]);
    });

    it('drops damaged font faces and samples and keeps the ones after them', function () {
        $profile = Profile::fromArray(['fonts' => [
            3 => ($this->face)([100, 90, 20]),                                   // a face is named by text
            'Text|400|normal' => 'x',
            'NoTime|400|normal' => ['samples' => [[100, 90, 20]]],
            'TimeAsText|400|normal' => ['samples' => [[100, 90, 20]], 't' => 'now'],
            'NoSamples|400|normal' => ['t' => 5],
            'OnlyBadSamples|400|normal' => ($this->face)([100, 90], 'x', [100, 'x', 20], ['a' => 100, 'b' => 90, 'c' => 20], [1, 2, 3, 4]),
            'Inter|400|normal' => ['samples' => [[100, 'x', 20], [101, '92.5', 23], 'x', [104, 95, 26.5]], 't' => 9],
        ]]);

        expect($profile->toArray()['fonts'])->toBe(['Inter|400|normal' => ['samples' => [[101.0, 92.5, 23.0], [104.0, 95.0, 26.5]], 't' => 9]]);
    });

    it('lists pages with the most recently changed first', function () {
        $profile = Profile::empty();
        foreach ([['/a/', 1], ['/b/', 2], ['/c/', 3]] as [$path, $now]) {
            $profile->record(BeaconReport::fromArray(['v' => 1, 'path' => $path, 'vc' => 'm', 'lcp' => 'a.webp']), $now);
        }
        $profile->record(BeaconReport::fromArray(['v' => 1, 'path' => '/a/', 'vc' => 'd', 'lcp' => 'b.webp']), 4);

        expect(array_keys($profile->pages()))->toBe(['/a/', '/c/', '/b/']);
        expect($profile->pages()['/a/'])->toBe(['m' => ['lcp' => 'a.webp', 't' => 1], 'd' => ['lcp' => 'b.webp', 't' => 4]]);
    });
});

describe('Profile medians', function () {
    it('takes the middle of the header offsets, the upper one of an even number', function (array $samples, int $median) {
        expect(Profile::fromArray(['offsets' => ['m' => $samples]])->offset('m'))->toBe($median);
    })->with([
        'one' => [[80], 80], 'two' => [[90, 80], 90], 'three' => [[90, 70, 80], 80], 'four' => [[90, 70, 80, 60], 80], 'five' => [[50, 40, 30, 20, 10], 30],
    ]);

    it('gives each font face the middle of its samples, metric by metric', function () {
        $profile = Profile::fromArray(['fonts' => ['Inter|700|italic' => ($this->face)([105, 91, 25], [101, 95, 21], [103, 93, 23], [104, 92, 24], [102, 94, 22])]]);

        expect($profile->fonts())->toBe([['family' => 'Inter', 'weight' => '700', 'style' => 'italic', 'size' => 103.0, 'ascent' => 93.0, 'descent' => 23.0]]);
    });

    it('reads a stored face without weight or style as regular', function () {
        $profile = Profile::fromArray(['fonts' => ['Inter' => ($this->face)([100, 90, 20]), 'Inter|700' => ($this->face)([100, 90, 20])]]);

        expect(array_map(static fn(array $f): array => [$f['family'], $f['weight'], $f['style']], $profile->fonts()))
            ->toBe([['Inter', '400', 'normal'], ['Inter', '700', 'normal']]);
    });

    it('has the same site fingerprint whatever the order in which the faces were learned', function () {
        $inter = ($this->face)([100, 90, 20]);
        $roboto = ($this->face)([104, 92, 24]);

        expect(Profile::fromArray(['fonts' => ['Roboto|400|normal' => $roboto, 'Inter|400|normal' => $inter]])->siteFingerprint())
            ->toBe(Profile::fromArray(['fonts' => ['Inter|400|normal' => $inter, 'Roboto|400|normal' => $roboto]])->siteFingerprint());
    });
});

describe('Profile: what the beacon still has to measure', function () {
    it('asks for a page\'s image again once it is older than 30 days, not on the day itself', function () {
        $profile = Profile::fromArray(['pages' => ['/' => ['m' => ['lcp' => 'a.webp', 't' => 1000], 'd' => ['lcp' => 'a.webp', 't' => 1001]]], 'fonts' => ['Inter|400|normal' => ['samples' => [[100, 90, 20]], 't' => 1001]]]);

        expect($profile->needs('/', false, 1000 + 30 * 86400))->toBe([]);
        expect($profile->needs('/', false, 1001 + 30 * 86400))->toBe(['lcp:m']);
        expect($profile->needs('/', false, 1002 + 30 * 86400))->toBe(['lcp:m', 'lcp:d', 'font:d']);
    });

    it('asks for fonts again only when the newest face is older than 30 days', function () {
        $profile = Profile::fromArray(['fonts' => ['Old|400|normal' => ['samples' => [[100, 90, 20]], 't' => 0], 'New|400|normal' => ['samples' => [[100, 90, 20]], 't' => 500]]]);

        expect($profile->needs('/', false, 500 + 30 * 86400))->toBe(['lcp:m', 'lcp:d']);
        expect($profile->needs('/', false, 501 + 30 * 86400))->toBe(['lcp:m', 'lcp:d', 'font:d']);
    });

    it('asks for the header offset until a viewport has three samples', function () {
        $profile = Profile::fromArray(['offsets' => ['m' => [80, 80], 'd' => [80, 80, 80]], 'fonts' => ['Inter|400|normal' => ['samples' => [[100, 90, 20]], 't' => 0]]]);

        expect($profile->needs('/', true, 0))->toBe(['lcp:m', 'lcp:d', 'off:m']);
        expect($profile->needs('/', false, 0))->toBe(['lcp:m', 'lcp:d']);
    });
});

describe('Profile: fonts from reports', function () {
    it('takes fonts from desktop reports only', function () {
        $profile = Profile::empty();
        $mobile = BeaconReport::fromArray(['v' => 1, 'path' => '/', 'vc' => 'm', 'fonts' => [($this->font)()]]);

        expect($profile->record($mobile, 0))->toBeFalse();
        expect($profile->fonts())->toBe([]);
    });

    it('stores a sample rounded to two decimals, with the time of the report', function () {
        $profile = Profile::empty();
        $profile->record(($this->fonts)(($this->font)(['sa' => 104.456, 'a' => 90.124, 'd' => 20.986])), 77);

        expect($profile->toArray()['fonts'])->toBe(['Inter|400|normal' => ['samples' => [[104.46, 90.12, 20.99]], 't' => 77]]);
    });

    it('lets the first three samples of a face differ freely', function () {
        $profile = Profile::fromArray(['fonts' => ['Inter|400|normal' => ($this->face)([100, 90, 20], [100, 90, 20])]]);

        expect($profile->record(($this->fonts)(($this->font)(['sa' => 140])), 1))->toBeTrue();
        expect(($this->samples)($profile))->toHaveCount(3);
    });

    it('takes a later sample up to 3 points from the median of each metric, and no further', function (array $change, bool $taken) {
        // Medians: size 110 (stored out of order), ascent 90, descent 20.
        $profile = Profile::fromArray(['fonts' => ['Inter|400|normal' => ($this->face)([100, 90, 20], [120, 90, 20], [110, 90, 20])]]);

        expect($profile->record(($this->fonts)(($this->font)($change + ['sa' => 110])), 1))->toBe($taken);
        expect(($this->samples)($profile))->toHaveCount($taken ? 4 : 3);
    })->with([
        'size 3 below' => [['sa' => 107], true], 'size 3 above' => [['sa' => 113], true],
        'size 3.01 below' => [['sa' => 106.99], false], 'size 3.01 above' => [['sa' => 113.01], false],
        'ascent 3 above' => [['a' => 93], true], 'ascent 3.01 above' => [['a' => 93.01], false],
        'descent 3 below' => [['d' => 17], true], 'descent 3.01 below' => [['d' => 16.99], false],
    ]);

    it('measures that distance from the middle sample of five, whatever their order', function () {
        // Median size 104: 108 is 4 away, although it is within 3 of the largest sample.
        $profile = Profile::fromArray(['fonts' => ['Inter|400|normal' => ($this->face)([110, 90, 20], [100, 90, 20], [104, 90, 20], [102, 90, 20], [106, 90, 20])]]);

        expect($profile->record(($this->fonts)(($this->font)(['sa' => 108])), 1))->toBeFalse();
        expect($profile->record(($this->fonts)(($this->font)(['sa' => 107])), 1))->toBeTrue();
    });

    it('keeps the last five samples of a face', function () {
        $profile = Profile::fromArray(['fonts' => ['Inter|400|normal' => ($this->face)([100, 90, 20], [101, 90, 20], [100, 90, 20], [101, 90, 20], [100, 90, 20])]]);
        $profile->record(($this->fonts)(($this->font)(['sa' => 102])), 1);

        expect(array_column(($this->samples)($profile), 0))->toBe([101.0, 100.0, 101.0, 100.0, 102.0]);
    });

    it('goes on with the next face of a report after one it does not take', function () {
        $profile = Profile::fromArray(['fonts' => ['Inter|400|normal' => ($this->face)([100, 90, 20], [100, 90, 20], [100, 90, 20])]]);

        expect($profile->record(($this->fonts)(($this->font)(['sa' => 140]), ($this->font)(['f' => 'Lora'])), 1))->toBeTrue();
        expect(array_column($profile->fonts(), 'family'))->toBe(['Inter', 'Lora']);
        expect(($this->samples)($profile))->toHaveCount(3);
    });

    it('at 32 faces takes no new face, but still samples of a known one in the same report', function () {
        $faces = [];
        for ($i = 0; $i < Profile::MAX_FONTS; $i++) {
            $faces["Face{$i}|400|normal"] = ['samples' => [[100, 90, 20]], 't' => 1000];
        }
        $profile = Profile::fromArray(['fonts' => $faces]);

        expect($profile->record(($this->fonts)(($this->font)(['f' => 'Lora']), ($this->font)(['f' => 'Face31'])), 1000 + 30 * 86400))->toBeTrue();
        expect(count($profile->fonts()))->toBe(32);
        expect(($this->samples)($profile, 'Face31|400|normal'))->toHaveCount(2);
        expect(($this->samples)($profile, 'Lora|400|normal'))->toBe([]);
    });

    it('at 32 faces makes room by dropping those not seen for more than 30 days', function () {
        $faces = [];
        for ($i = 0; $i < Profile::MAX_FONTS; $i++) {
            $faces["Face{$i}|400|normal"] = ['samples' => [[100, 90, 20]], 't' => $i < 2 ? 999 : 1000];
        }
        $profile = Profile::fromArray(['fonts' => $faces]);
        $profile->record(($this->fonts)(($this->font)(['f' => 'Lora'])), 1000 + 30 * 86400);

        expect(array_column($profile->fonts(), 'family'))->toBe([...array_map(static fn(int $i): string => "Face{$i}", range(2, 31)), 'Lora']);
    });
});

describe('Recorder: which cached pages a report makes stale', function () {
    beforeEach(function () {
        $this->store = new MemoryStore();
        $this->recorder = new Recorder($this->store, new FixedBudget(50));
        $this->offset = fn(int $offset): bool => $this->recorder->record(['v' => 1, 'path' => '/', 'vc' => 'm', 'off' => $offset], 0)->purgeAll;
        $this->metrics = fn(array $change): bool => $this->recorder->record(['v' => 1, 'path' => '/', 'vc' => 'd', 'fonts' => [($this->font)($change)]], 0)->purgeAll;
    });

    it('purges every page when the fourth sample moves the header offset, not when it leaves it', function () {
        expect([($this->offset)(80), ($this->offset)(100), ($this->offset)(120)])->toBe([true, true, true]); // median 100
        expect(($this->offset)(130))->toBeTrue(); // 80 100 120 130: the upper middle is 120

        $this->store->data = [];
        expect([($this->offset)(80), ($this->offset)(100), ($this->offset)(120)])->toBe([true, true, true]);
        expect(($this->offset)(90))->toBeFalse(); // 80 90 100 120: the upper middle stays 100
    });

    it('purges every page when a font metric crosses half a percent, as pages carry whole percents', function (string $key, float $from, float $to, bool $purge) {
        expect(($this->metrics)([$key => $from]))->toBeTrue(); // a new face
        expect(($this->metrics)([$key => $to]))->toBe($purge); // the median is now the second sample
    })->with([
        'size-adjust 104.4 to 104.6' => ['sa', 104.4, 104.6, true], 'size-adjust 104.6 to 105.4' => ['sa', 104.6, 105.4, false],
        'ascent 90.4 to 90.6' => ['a', 90.4, 90.6, true], 'ascent 90.6 to 91.4' => ['a', 90.6, 91.4, false],
        'descent 20.4 to 20.6' => ['d', 20.4, 20.6, true], 'descent 20.6 to 21.4' => ['d', 20.6, 21.4, false],
    ]);
});
