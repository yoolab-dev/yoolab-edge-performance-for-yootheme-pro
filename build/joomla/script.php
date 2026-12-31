<?php

/**
 * Installer script. On uninstall, removes the published stylesheets (media/edgeperf) and empties Joomla's page cache; the
 * table goes with sql/uninstall.mysql.sql and the settings with this plugin's #__extensions row.
 */

defined('_JEXEC') or exit;

use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;

return new class () implements InstallerScriptInterface {
    public function install(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function update(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function uninstall(InstallerAdapter $adapter): bool
    {
        $dir = JPATH_ROOT . '/media/edgeperf';
        foreach (glob($dir . '/theme-*.css') ?: [] as $file) {
            // Fixed file-name pattern in the plugin's own directory, never request input.
            unlink($file); // nosemgrep
        }
        if (is_dir($dir) && !(new FilesystemIterator($dir))->valid()) {
            rmdir($dir);
        }
        // Cached pages still link those stylesheets.
        try {
            $factory = Factory::getContainer()->get(CacheControllerFactoryInterface::class);
            $factory instanceof CacheControllerFactoryInterface || throw new UnexpectedValueException('Joomla has no cache controller factory');
            $factory->createCacheController('output', ['defaultgroup' => 'page'])->clean('page');
        } catch (Throwable $e) { // a cache that cannot be emptied must not keep the plugin installed
            error_log('edgeperf ' . json_encode(['event' => 'failed', 'level' => 'error', 'where' => 'uninstall', 'error' => $e::class, 'message' => $e->getMessage()], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        }

        return true;
    }

    public function preflight(string $type, InstallerAdapter $adapter): bool
    {
        // Joomla ignores minimum versions in the install manifest; this is the only guard for a zip installed by hand. On an
        // older PHP or Joomla the plugin's code would break every request.
        $old = match (true) {
            $type === 'uninstall' => null,
            PHP_VERSION_ID < 80400 => 'PHP 8.4 or newer (this site runs ' . PHP_VERSION . ')',
            version_compare(JVERSION, '6.2.2', '<') => 'Joomla 6.2.2 or newer (this site runs ' . JVERSION . ')',
            default => null,
        };
        if ($old === null) {
            return true;
        }

        Factory::getApplication()->enqueueMessage(
            htmlspecialchars('Yoolab Edge Performance for YOOtheme Pro needs ' . $old . '. Nothing was installed.', ENT_QUOTES, 'UTF-8'),
            'error',
        );

        return false;
    }

    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        return true;
    }
};
