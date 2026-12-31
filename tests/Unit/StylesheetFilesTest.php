<?php

declare(strict_types=1);

use EdgePerf\Stylesheets;
use EdgePerf\Tests\Doubles\CapturedLog;

// Reading and publishing files by a name that comes from a page: which folder is read, where a copy and its
// temporary file are written, when a copy is renewed or deleted, and the log line for each.

beforeEach(function () {
    $this->dir = sys_get_temp_dir() . '/edgeperf-files-' . bin2hex(random_bytes(4));
    mkdir($this->dir . '/site/css', 0o755, true);
    file_put_contents($this->dir . '/site/css/theme.css', 'a{}');
    $this->log = new CapturedLog();
    $this->cwd = (string) getcwd();
    $this->copy = fn(string $hash): string => $this->dir . '/pub/theme-' . $hash . '.css';
});
afterEach(function () {
    chdir($this->cwd);
    $this->log->close();
    exec('chmod -R u+rwx ' . escapeshellarg($this->dir) . ' && rm -rf ' . escapeshellarg($this->dir));
});

describe('Stylesheets::reader', function () {
    it('does not read a folder beside the root whose name starts like the root', function () {
        mkdir($this->dir . '/site-old');
        file_put_contents($this->dir . '/site-old/theme.css', 'old{}');

        expect(Stylesheets::reader($this->dir . '/site')('/../site-old/theme.css'))->toBeNull();
    });

    it('does not take a URL that only starts like the folder the site is served from', function () {
        file_put_contents($this->dir . '/site/ger.css', 'x{}');
        $read = Stylesheets::reader($this->dir . '/site', '/blog');

        expect($read('/blog/ger.css'))->toBe('x{}');
        expect($read('/blogger.css'))->toBeNull();
    });

    it('reads nothing but files that end in .css', function () {
        file_put_contents($this->dir . '/site/css/theme.css.bak', 'bak{}');
        file_put_contents($this->dir . '/site/wp-config.php', '<?php');
        $read = Stylesheets::reader($this->dir . '/site');

        expect($read('/css/theme.css.bak'))->toBeNull();
        expect($read('/wp-config.php'))->toBeNull();
        expect($read('/css'))->toBeNull();
    });

    it('answers null when the root does not exist', function () {
        expect(Stylesheets::reader($this->dir . '/missing')('/css/theme.css'))->toBeNull();
    });
});

describe('Stylesheets::publisher', function () {
    it('creates the folder with its parents, readable by the web server, and logs the published file', function () {
        $publish = Stylesheets::publisher($this->dir . '/uploads/cache/pub', '/pub');
        $umask = umask(0o022);
        try {
            $url = $publish('0123456789abcdef', 'a{}');
        } finally {
            umask($umask);
        }

        expect($url)->toBe('/pub/theme-0123456789abcdef.css');
        expect(fileperms($this->dir . '/uploads/cache/pub') & 0o777)->toBe(0o755);
        expect(scandir($this->dir . '/uploads/cache/pub'))->toBe(['.', '..', 'theme-0123456789abcdef.css']); // no temporary file stays
        expect($this->log->lines())->toBe(['edgeperf {"event":"fonts.published","file":"theme-0123456789abcdef.css"}']);

        $publish('0123456789abcdef', 'a{}');
        expect($this->log->lines())->toHaveCount(1); // served again, not published again
    });

    it('writes its temporary file beside the copy, never into the working directory', function () {
        mkdir($this->dir . '/readonly', 0o555);
        chdir($this->dir . '/readonly');

        expect(Stylesheets::publisher($this->dir . '/pub', '/pub')('0123456789abcdef', 'a{}'))->toBe('/pub/theme-0123456789abcdef.css');
        expect(file_get_contents(($this->copy)('0123456789abcdef')))->toBe('a{}');
    })->skip(fn(): bool => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root writes into a read-only folder');

    it('answers null and logs it when the folder cannot be written', function () {
        mkdir($this->dir . '/pub', 0o555);
        set_error_handler(static fn(): bool => true); // PHP's own warning about the failed write
        try {
            $url = Stylesheets::publisher($this->dir . '/pub', '/pub')('0123456789abcdef', 'a{}');
        } finally {
            restore_error_handler();
        }

        expect($url)->toBeNull();
        expect(scandir($this->dir . '/pub'))->toBe(['.', '..']);
        expect($this->log->lines())->toBe(['edgeperf {"event":"fonts.publish_failed"}']);
    })->skip(fn(): bool => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root writes into a read-only folder');

    it('logs the cap once it is reached', function () {
        $publish = Stylesheets::publisher($this->dir . '/pub', '/pub');
        for ($i = 0; $i < Stylesheets::MAX_COPIES; $i++) {
            $publish(sprintf('%016x', $i), 'a{}');
        }
        $before = count($this->log->lines());

        expect($before)->toBe(100);
        expect($publish('ffffffffffffffff', 'b{}'))->toBeNull();
        expect(array_slice($this->log->lines(), $before))->toBe(['edgeperf {"event":"fonts.cap_reached","max":100}']);
    });

    it('renews a copy that is still in use once it is older than a day, and only then', function () {
        $publish = Stylesheets::publisher($this->dir . '/pub', '/pub');
        $publish('0123456789abcdef', 'a{}');
        $publish('fedcba9876543210', 'b{}');
        $lastWeek = time() - 7 * 86400;
        $anHourAgo = time() - 3600;
        touch(($this->copy)('0123456789abcdef'), $lastWeek);
        touch(($this->copy)('fedcba9876543210'), $anHourAgo);
        clearstatcache();

        $publish('0123456789abcdef', 'a{}');
        $publish('fedcba9876543210', 'b{}');
        clearstatcache();

        expect(filemtime(($this->copy)('0123456789abcdef')))->toBeGreaterThan($anHourAgo);
        expect(filemtime(($this->copy)('fedcba9876543210')))->toBe($anHourAgo);
    });
});

describe('Stylesheets::cleanup', function () {
    it('keeps a copy unused for exactly 30 days and deletes it a second later', function () {
        $publish = Stylesheets::publisher($this->dir . '/pub', '/pub');
        $now = 2_000_000_000;
        foreach (['0000000000000001' => 86400, '0000000000000002' => 30 * 86400, '0000000000000003' => 30 * 86400 + 1, '0000000000000004' => 90 * 86400] as $hash => $age) {
            $publish($hash, 'a{}');
            touch(($this->copy)($hash), $now - $age);
        }
        clearstatcache();
        $published = count($this->log->lines());

        expect(Stylesheets::cleanup($this->dir . '/pub', $now))->toBe(2);
        expect(scandir($this->dir . '/pub'))->toBe(['.', '..', 'theme-0000000000000001.css', 'theme-0000000000000002.css']);
        expect(array_slice($this->log->lines(), $published))->toBe(['edgeperf {"event":"fonts.cleaned","removed":2}']);
    });

    it('logs a single deleted copy, and nothing when there was none to delete', function () {
        $publish = Stylesheets::publisher($this->dir . '/pub', '/pub');
        $publish('0000000000000001', 'a{}');
        $published = count($this->log->lines());

        expect(Stylesheets::cleanup($this->dir . '/pub', time()))->toBe(0);
        expect(Stylesheets::cleanup($this->dir . '/missing', time()))->toBe(0);
        expect(array_slice($this->log->lines(), $published))->toBe([]);

        expect(Stylesheets::cleanup($this->dir . '/pub', time() + 31 * 86400))->toBe(1);
        expect(array_slice($this->log->lines(), $published))->toBe(['edgeperf {"event":"fonts.cleaned","removed":1}']);
    });
});
