<?php

declare(strict_types=1);

use EdgePerf\Profile\BeaconReport;
use EdgePerf\Profile\Profile;

/* The beacon is public: whatever a report says, it must not undo what real visitors' browsers taught. */

describe('forged reports', function () {
    $report = fn(array $data): BeaconReport => BeaconReport::fromArray(['v' => 1, 'path' => '/', 'vc' => 'd', ...$data]);
    $font = fn(string $family): array => ['f' => $family, 'w' => '400', 's' => 'normal', 'sa' => 90, 'a' => 100, 'd' => 30];

    it('cannot replace a page\'s learned image until it is due again', function () use ($report) {
        $p = Profile::empty();
        $p->record($report(['lcp' => 'hero.webp']), 0);

        expect($p->record($report(['lcp' => 'forged.webp']), 60))->toBeFalse()
            ->and($p->record($report(['lcp' => 'forged.webp']), Profile::STALE_AFTER))->toBeFalse()
            ->and($p->lcp('/', 'd'))->toBe('hero.webp')
            ->and($p->record($report(['lcp' => 'new-hero.webp']), Profile::STALE_AFTER + 1))->toBeTrue()
            ->and($p->lcp('/', 'd'))->toBe('new-hero.webp');
    });

    it('may confirm the same LCP image halfway, which renews it', function () use ($report) {
        $p = Profile::empty();
        $p->record($report(['lcp' => 'hero.webp']), 0);
        $half = intdiv(Profile::STALE_AFTER, 2);

        expect($p->record($report(['lcp' => 'hero.webp']), $half))->toBeFalse()
            ->and($p->record($report(['lcp' => 'hero.webp']), $half + 1))->toBeTrue()
            ->and($p->record($report(['lcp' => 'forged.webp']), Profile::STALE_AFTER + 1))->toBeFalse();
    });

    it('cannot move a settled header offset', function () use ($report) {
        $p = Profile::empty();
        for ($i = 0; $i < Profile::OFFSET_SAMPLES; $i++) {
            $p->record($report(['off' => 98]), 0);
        }
        for ($i = 0; $i < 10; $i++) {
            expect($p->record($report(['off' => 5]), 1))->toBeFalse();
        }
        expect($p->offset('d'))->toBe(98);
    });

    it('cannot push learned fonts out with made-up families', function () use ($report, $font) {
        $p = Profile::empty();
        $p->record($report(['fonts' => [$font('Sofia Sans')]]), 0);
        for ($i = 0; $i < 40; $i++) {
            $p->record($report(['fonts' => [$font("Fake {$i}")]]), 1);
        }
        $families = array_column($p->fonts(), 'family');

        expect($families)->toContain('Sofia Sans')->and(count($families))->toBe(Profile::MAX_FONTS)
            ->and($p->record($report(['fonts' => [$font('One more')]]), 2))->toBeFalse();
    });

    it('makes room for new fonts once the stored ones are stale', function () use ($report, $font) {
        $p = Profile::empty();
        for ($i = 0; $i < Profile::MAX_FONTS; $i++) {
            $p->record($report(['fonts' => [$font("Old {$i}")]]), 0);
        }
        $p->record($report(['fonts' => [$font('Sofia Sans')]]), Profile::STALE_AFTER + 1);

        expect(array_column($p->fonts(), 'family'))->toBe(['Sofia Sans']);
    });

    it('keeps stale fonts while there is room: a page reports only the fonts it uses', function () use ($report, $font) {
        $p = Profile::empty();
        $p->record($report(['fonts' => [$font('Sofia Sans'), $font('Lora')]]), 0);
        $p->record($report(['fonts' => [$font('Lora')]]), Profile::STALE_AFTER + 1);

        expect(array_column($p->fonts(), 'family'))->toBe(['Sofia Sans', 'Lora']);
    });
});
