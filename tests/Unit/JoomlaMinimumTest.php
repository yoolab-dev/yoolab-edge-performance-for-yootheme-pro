<?php

declare(strict_types=1);

use Joomla\CMS\Installer\InstallerAdapter;

require_once dirname(__DIR__) . '/joomla.php';

/** Which sites the Joomla installer lets in, and which the update file reaches: the two must name the same lines. */
beforeEach(function () {
    $this->script = require dirname(__DIR__, 2) . '/build/joomla/script.php';
    preg_match('/<targetplatform name="joomla" version="([^"]+)"/', (string) file_get_contents(dirname(__DIR__, 2) . '/bin/build.sh'), $feed);
    // Joomla's own test: the pattern must match the start of the site's version (Updater\Adapter\ExtensionAdapter).
    $this->offered = fn(string $joomla): bool => preg_match('/^' . $feed[1] . '/', $joomla) === 1;
});

it('lets in the latest patch of every maintained line, and anything newer', function (string $joomla) {
    expect($this->script->lacks($joomla, '8.4.29'))->toBeNull();
})->with(['5.4.12', '5.4.13', '6.2.2', '6.2.3-rc1', '6.3.0-alpha2', '6.4.1', '7.0.0', '8.1.2']);

it('refuses a site below the minimum of its own line, and says what it runs and what it needs', function (string $joomla, string $needed) {
    expect($this->script->lacks($joomla, '8.4.29'))->toBe("Joomla {$needed} or newer (this site runs {$joomla})");
})->with([
    ['5.4.11', '5.4.12'], ['5.3.4', '5.4.12'], ['5.0.0', '5.4.12'],
    ['6.2.1', '6.2.2'], ['6.2.2-rc1', '6.2.2'], ['6.1.4', '6.2.2'], ['6.0.0', '6.2.2'],
    'a line that Joomla dropped' => ['4.4.14', '5.4.12'],
]);

it('refuses PHP below 8.4, whatever the Joomla', function (string $php) {
    expect($this->script->lacks('6.2.2', $php))->toBe("PHP 8.4 or newer (this site runs {$php})");
})->with(['8.3.38', '8.1.0', '7.4.33']);

it('never stands in the way of an uninstall', function () {
    expect($this->script->lacks(JVERSION, PHP_VERSION))->not->toBeNull(); // this site would be refused
    expect($this->script->preflight('uninstall', new InstallerAdapter()))->toBeTrue();
});

it('is offered by the update file on the maintained lines, and on no other', function () {
    foreach ($this->script::JOOMLA as $minimum) {
        expect(($this->offered)($minimum))->toBeTrue();
    }
    foreach (['5.4.20', '6.3.0', '6.4.5'] as $joomla) {
        expect(($this->offered)($joomla))->toBeTrue();
    }
    // 7.0.0: the installer lets a new line in, the update file waits until a release was tested there.
    foreach (['4.4.14', '5.3.9', '5.40.0', '6.0.4', '6.1.4', '6.20.0', '7.0.0', '16.2.0'] as $joomla) {
        expect(($this->offered)($joomla))->toBeFalse();
    }
});
