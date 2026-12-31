<?php

declare(strict_types=1);

use EdgePerf\BeaconEndpoint;
use EdgePerf\Profile\Recorder;
use EdgePerf\Tests\Doubles\CapturedLog;
use EdgePerf\Tests\Doubles\FixedBudget;
use EdgePerf\Tests\Doubles\MemoryStore;

// The endpoint is public: anyone can send any body. These cases fix the size limit on both sides, the exact
// answer for each outcome (the adapters read all three keys) and the one log line a stored report leaves.

beforeEach(function () {
    $this->log = new CapturedLog();
    $this->recorder = new Recorder(new MemoryStore(), new FixedBudget(10));
    $this->send = fn(array $fields, int $now = 0): array => BeaconEndpoint::handle(
        (string) json_encode($fields + ['v' => 1, 'path' => '/', 'vc' => 'm']),
        $this->recorder,
        $now,
    );
});
afterEach(fn() => $this->log->close());

it('reads a body of 4096 bytes and refuses one byte more before parsing it', function () {
    $report = '{"v":1,"path":"/","vc":"m","lcp":"a.webp"}';

    $atLimit = BeaconEndpoint::handle(str_pad($report, 4096), $this->recorder, 0);
    expect($atLimit['status'])->toBe(204)->and($atLimit['result']?->status)->toBe('stored');

    expect(BeaconEndpoint::handle(str_pad($report, 4097), $this->recorder, 0))
        ->toBe(['status' => 413, 'result' => null, 'error' => 'too large']);
});

it('answers a report it cannot accept with 400 and the reason', function () {
    expect(BeaconEndpoint::handle('{"v":2}', $this->recorder, 0))
        ->toBe(['status' => 400, 'result' => null, 'error' => 'unsupported payload']);
    expect(BeaconEndpoint::handle('not json', $this->recorder, 0))
        ->toBe(['status' => 400, 'result' => null, 'error' => 'unsupported payload']);
    expect(($this->send)(['lcp' => '../a.webp']))->toBe(['status' => 400, 'result' => null, 'error' => 'invalid lcp']);
});

it('answers 204 with the result, and 429 once the write budget is used up', function () {
    $recorder = new Recorder(new MemoryStore(), new FixedBudget(1));
    $body = '{"v":1,"path":"/news/","vc":"d","lcp":"a.webp"}';

    $stored = BeaconEndpoint::handle($body, $recorder, 0);
    expect(array_keys($stored))->toBe(['status', 'result', 'error']);
    expect([$stored['status'], $stored['result']?->status, $stored['result']?->purgeAll, $stored['result']?->purgePath, $stored['error']])
        ->toBe([204, 'stored', false, '/news/', null]);

    $refused = BeaconEndpoint::handle($body, $recorder, 0);
    expect(array_keys($refused))->toBe(['status', 'result', 'error']);
    expect([$refused['status'], $refused['result']?->status, $refused['result']?->purgeAll, $refused['result']?->purgePath, $refused['error']])
        ->toBe([429, 'over budget', false, null, null]);
});

it('logs one line per stored report, saying which cached pages it made stale', function () {
    ($this->send)(['lcp' => 'a.webp']);         // a page's image: that page
    ($this->send)(['off' => 80]);               // the header offset: every page
    ($this->send)(['off' => 80]);
    ($this->send)(['off' => 80]);               // the third sample settles it: every page once more
    ($this->send)(['off' => 80]);               // a fourth is kept, and changes nothing a page shows
    ($this->send)(['lcp' => 'a.webp']);         // nothing new: no write, no line
    BeaconEndpoint::handle('{"v":2}', $this->recorder, 0);
    BeaconEndpoint::handle(str_repeat(' ', 5000), $this->recorder, 0);

    expect($this->log->lines())->toBe([
        'edgeperf {"event":"profile.updated","purge":"page"}',
        'edgeperf {"event":"profile.updated","purge":"all"}',
        'edgeperf {"event":"profile.updated","purge":"all"}',
        'edgeperf {"event":"profile.updated","purge":"all"}',
        'edgeperf {"event":"profile.updated","purge":"none"}',
    ]);
});

it('logs nothing when the budget refuses the write', function () {
    $recorder = new Recorder(new MemoryStore(), new FixedBudget(0));

    expect(BeaconEndpoint::handle('{"v":1,"path":"/","vc":"m","off":80}', $recorder, 0)['status'])->toBe(429);
    expect($this->log->lines())->toBe([]);
});
