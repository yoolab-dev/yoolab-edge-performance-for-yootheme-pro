<?php

declare(strict_types=1);

use EdgePerf\Tests\Doubles\CapturedLog;
use EdgePerf\Wordpress\Updates;

require_once dirname(__DIR__) . '/wordpress.php';

// The update notice value by value: what is registered with WordPress, asked from GitHub, offered to the site,
// written to the log and shown in the details window. UpdatesTest.php holds the decisions (what is trusted).
// The class is the same in every Yoolab plugin, so this file can be copied with the names changed.

describe('Updates', function () {
    $repo = 'https://github.com/yoolab-dev/yoolab-edge-performance-for-yootheme-pro';
    $slug = 'yoolab-edge-performance-for-yootheme-pro';
    $plugin = 'edgeperf/edgeperf.php';
    $name = 'edgeperf';
    $title = 'Yoolab Edge Performance for YOOtheme Pro';
    $package = $repo . '/releases/download/v9.8.7/edgeperf-wordpress-9.8.7.zip';
    $sha256 = hash('sha256', 'zip');

    beforeEach(function () use ($repo, $plugin, $name, $title, $sha256) {
        $feed = ['version' => '9.8.7', 'sha256' => $sha256, 'requires' => '7.2', 'requires_php' => '8.4', 'tested' => '7.3'];
        $GLOBALS['wp_test'] = ['response' => ['code' => 200, 'body' => (string) json_encode($feed)]];
        $this->updates = new Updates($plugin, $repo, $name, $title);
        $this->log = new CapturedLog();
    });
    afterEach(fn() => $this->log->close());

    it('registers its three filters with the priority and the number of arguments WordPress passes', function () {
        $this->updates->register();

        expect($GLOBALS['wp_test']['added'])->toBe([
            ['update_plugins_github.com', [$this->updates, 'check'], 10, 3],
            ['upgrader_pre_download', [$this->updates, 'download'], 10, 2],
            ['plugins_api', [$this->updates, 'details'], 10, 3],
        ]);
    });

    it('asks for the update file with a short timeout, a size limit and no site address', function () use ($repo, $plugin) {
        $this->updates->check(false, ['UpdateURI' => $repo], $plugin);

        expect($GLOBALS['wp_test']['requests'])->toBe([[
            $repo . '/releases/latest/download/edgeperf-wordpress-update.json',
            ['timeout' => 5, 'limit_response_size' => 65536, 'user-agent' => 'Yoolab-Updates'],
        ]]);
    });

    it('offers the release with its page and its package, both built from the repository', function () use ($repo, $plugin, $slug, $package, $sha256) {
        expect($this->updates->check(false, ['UpdateURI' => $repo], $plugin))->toBe([
            'version' => '9.8.7',
            'sha256' => $sha256,
            'requires' => '7.2',
            'requires_php' => '8.4',
            'tested' => '7.3',
            'slug' => $slug,
            'url' => $repo . '/releases/tag/v9.8.7',
            'package' => $package,
        ]);
    });

    it('keeps out of a check that is not about this plugin and this repository', function (string $file, array $headers) {
        expect($this->updates->check('earlier', $headers, $file))->toBe('earlier')
            ->and($GLOBALS['wp_test'])->not->toHaveKey('requests');
    })->with([
        'another plugin of this repository' => ['other/other.php', ['UpdateURI' => $repo]],
        'this plugin with another address' => [$plugin, ['UpdateURI' => 'https://github.com/other/plugin']],
        'this plugin without an address' => [$plugin, []],
    ]);

    it('writes one line to the log when the update file cannot be used', function (mixed $response, string $line) use ($repo, $plugin) {
        $GLOBALS['wp_test']['response'] = $response;
        $this->updates->check(false, ['UpdateURI' => $repo], $plugin);

        expect($this->log->lines())->toBe([$line]);
    })->with([
        'not found' => [['code' => 404, 'body' => ''], 'edgeperf {"event":"updates.check_failed","level":"warning","status":404}'],
        'no answer' => [new WP_Error('http'), 'edgeperf {"event":"updates.check_failed","level":"warning","status":""}'],
        'an answer that is no update file' => [['code' => 200, 'body' => '{}'], 'edgeperf {"event":"updates.check_failed","level":"warning","status":200}'],
    ]);

    it('reads a release only with a version, a checksum and all three requirements', function (array $change) use ($sha256) {
        $feed = ['version' => '9.8.7', 'sha256' => $sha256, 'requires' => '7.2', 'requires_php' => '8.4', 'tested' => '7.3', 'package' => 'https://evil.example/x.zip'];

        expect(Updates::parse((string) json_encode($feed)))->toBe(array_slice($feed, 0, 5))
            ->and(Updates::parse((string) json_encode(array_replace($feed, $change))))->toBeNull();
    })->with([
        'no version' => [['version' => null]],
        'no checksum' => [['sha256' => null]],
        'no WordPress requirement' => [['requires' => null]],
        'no PHP requirement' => [['requires_php' => null]],
        'no tested version' => [['tested' => null]],
        'a requirement with four parts' => [['tested' => '7.3.1.1']],
        'a checksum in capitals' => [['sha256' => strtoupper($sha256)]],
    ]);

    describe('download', function () use ($plugin, $package, $sha256) {
        beforeEach(function () use ($plugin, $package, $sha256) {
            $this->file = (string) tempnam(sys_get_temp_dir(), 'edgeperf');
            $GLOBALS['wp_test']['download'] = $this->file;
            $GLOBALS['wp_test']['transient'] = (object) ['response' => [$plugin => (object) ['new_version' => '9.8.7', 'package' => $package, 'sha256' => $sha256]]];
        });
        afterEach(fn() => is_file($this->file) && unlink($this->file));

        it('downloads for at most five minutes under its own user agent, and takes that agent away again', function () use ($package) {
            file_put_contents($this->file, 'zip');
            $this->updates->download(false, $package);
            [$hook, $agent, $priority] = $GLOBALS['wp_test']['added'][0];

            expect($GLOBALS['wp_test']['downloads'])->toBe([[$package, 300]])
                ->and([$hook, $priority])->toBe(['http_headers_useragent', 99])
                ->and($GLOBALS['wp_test']['removed'])->toBe([['http_headers_useragent', $agent, 99]]);
        });

        it('passes on the error of a download that failed', function () use ($package) {
            $error = new WP_Error('http_404', 'Not Found');
            $GLOBALS['wp_test']['download'] = $error;

            expect($this->updates->download(false, $package))->toBe($error)
                ->and($this->log->lines())->toBe([]);
        });

        it('refuses a file it cannot read', function () use ($package) {
            $GLOBALS['wp_test']['download'] = $this->file . '.missing';
            set_error_handler(static fn(): bool => true); // PHP warns that the file is missing, when it is read and when it is deleted
            try {
                $reply = $this->updates->download(false, $package);
            } finally {
                restore_error_handler();
            }

            expect($reply)->toBeInstanceOf(WP_Error::class);
        });

        it('says what was wrong, to the site and in the log, when the checksum does not match', function () use ($package) {
            file_put_contents($this->file, 'changed');
            $reply = $this->updates->download(false, $package);

            expect($reply)->toBeInstanceOf(WP_Error::class)
                ->and($reply->code)->toBe('yoolab_checksum')
                ->and($reply->message)->toBe('The downloaded file does not match the checksum of the release. Nothing was changed.')
                ->and($this->log->lines())->toBe(['edgeperf {"event":"updates.checksum_mismatch","level":"error","version":"9.8.7"}']);
        });

        it('knows no release when WordPress stored something else under its name', function (mixed $stored) use ($plugin, $package) {
            $GLOBALS['wp_test']['transient'] = $stored;

            expect($this->updates->download(false, $package))->toBeFalse()
                ->and($GLOBALS['wp_test'])->not->toHaveKey('downloads');
        })->with([
            'nothing' => [false],
            'a list instead of an object' => [['response' => [$plugin => (object) ['package' => $package]]]],
            'no list of updates' => [(object) ['response' => null]],
            'a release that is not an object' => [(object) ['response' => [$plugin => ['package' => $package]]]],
            'a package that is not text' => [(object) ['response' => [$plugin => (object) ['package' => [$package]]]]],
        ]);
    });

    describe('the details window', function () use ($repo, $slug, $plugin, $package, $title) {
        it('shows the release WordPress stored, with a link to its notes', function () use ($repo, $slug, $plugin, $package, $title) {
            $GLOBALS['wp_test']['transient'] = (object) ['response' => [$plugin => (object) ['new_version' => '9.8.7', 'requires' => '7.2', 'requires_php' => '8.4', 'tested' => '7.3', 'package' => $package]]];

            expect((array) $this->updates->details(false, 'plugin_information', (object) ['slug' => $slug]))->toBe([
                'name' => $title,
                'slug' => $slug,
                'version' => '9.8.7',
                'author' => 'Yoolab',
                'homepage' => $repo,
                'external' => true,
                'requires' => '7.2',
                'requires_php' => '8.4',
                'tested' => '7.3',
                'sections' => ['changelog' => '<p><a href="' . $repo . '/releases/tag/v9.8.7" target="_blank" rel="noopener">Release notes on GitHub</a></p>'],
            ]);
        });

        it('links the list of releases when WordPress knows no newer version', function () use ($repo, $slug, $title) {
            expect((array) $this->updates->details(false, 'plugin_information', (object) ['slug' => $slug]))->toBe([
                'name' => $title,
                'slug' => $slug,
                'version' => '',
                'author' => 'Yoolab',
                'homepage' => $repo,
                'external' => true,
                'requires' => '',
                'requires_php' => '',
                'tested' => '',
                'sections' => ['changelog' => '<p><a href="' . $repo . '/releases" target="_blank" rel="noopener">Release notes on GitHub</a></p>'],
            ]);
        });

        it('keeps out of an earlier answer and of a request without a name', function () use ($slug) {
            $earlier = (object) ['name' => 'other'];

            expect($this->updates->details($earlier, 'plugin_information', (object) ['slug' => $slug]))->toBe($earlier)
                ->and($this->updates->details(false, 'plugin_information', (object) []))->toBeFalse()
                ->and($this->updates->details(false, 'plugin_information', ['slug' => $slug]))->toBeFalse();
        });
    });
});
