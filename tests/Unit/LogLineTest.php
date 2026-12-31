<?php

declare(strict_types=1);

use EdgePerf\Guard;
use EdgePerf\Log;
use EdgePerf\Tests\Doubles\CapturedLog;

// The log is how a site owner finds out what the plugin did or why it stopped. Each line: the prefix that
// finds it in a shared log, then one JSON object that a machine can read whatever the fields hold.

beforeEach(fn() => $this->log = new CapturedLog());
afterEach(fn() => $this->log->close());

describe('Log::event', function () {
    it('writes the prefix and one JSON object, the event first, slashes as they are', function () {
        Log::event('cache.purged', ['pages' => 3, 'url' => 'https://e.test/a/b', 'all' => false]);

        expect($this->log->lines())->toBe(['edgeperf {"event":"cache.purged","pages":3,"url":"https://e.test/a/b","all":false}']);
    });

    it('keeps its own event name when a field is called "event"', function () {
        Log::event('real', ['event' => 'forged']);

        expect($this->log->lines())->toBe(['edgeperf {"event":"real"}']);
    });

    it('still writes the line when a field is not UTF-8 or cannot be encoded', function () {
        Log::event('odd', ['name' => "caf\xe9", 'ratio' => NAN, 'after' => 1]);

        expect($this->log->lines())->toBe(['edgeperf {"event":"odd","name":"caf\ufffd","ratio":0,"after":1}']);
    });
});

describe('Guard::log', function () {
    it('writes the prefix, then where it failed, the class, the message and file:line', function () {
        $e = new RuntimeException('no table wp_options/2');
        Guard::log('cron', $e);

        expect($this->log->lines())->toBe([
            'edgeperf {"event":"failed","level":"error","where":"cron","error":"RuntimeException","message":"no table wp_options/2","at":"LogLineTest.php:' . $e->getLine() . '"}',
        ]);
    });

    it('keeps the first 300 bytes of a long message', function () {
        Guard::log('page', new LogicException('First' . str_repeat('a', 395)));

        expect($this->log->events()[0]['message'] ?? null)->toBe('First' . str_repeat('a', 295));
    });

    it('still writes the line when the message is not UTF-8', function () {
        Guard::log('page', new LogicException("caf\xe9/bar"));

        expect($this->log->events()[0]['message'] ?? null)->toBe("caf\u{fffd}/bar");
        expect($this->log->lines()[0])->toContain('"message":"caf\ufffd/bar"');
    });
});
