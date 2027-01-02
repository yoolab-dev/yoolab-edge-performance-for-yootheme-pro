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
use Joomla\CMS\Language\Text;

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

    /**
     * The latest patch of every line that Joomla still maintains, on the day of the release: each site is held to the
     * minimum of its own line. The update file names the same lines (bin/build.sh, <targetplatform>).
     */
    public const JOOMLA = [5 => '5.4.12', 6 => '6.2.2'];

    public function preflight(string $type, InstallerAdapter $adapter): bool
    {
        if ($type === 'uninstall') {
            return true;
        }

        // Joomla's console looks for these texts beside the package's folder, not in it, and would show their keys.
        Factory::getApplication()->getLanguage()->load('plg_system_edgeperf.sys', __DIR__);

        // Joomla ignores minimum versions in the install manifest; this is the only guard for a zip installed by hand. On an
        // older PHP or Joomla the plugin's code would break every request.
        $old = match (true) {
            PHP_VERSION_ID < 80400 => Text::sprintf('PLG_SYSTEM_EDGEPERF_NEEDS_VERSION', 'PHP', '8.4', PHP_VERSION),
            default => $this->lacks(JVERSION),
        };
        if ($old === null) {
            return true;
        }

        Factory::getApplication()->enqueueMessage(
            htmlspecialchars(Text::sprintf('PLG_SYSTEM_EDGEPERF_NEEDS', $old), ENT_QUOTES, 'UTF-8'),
            'error',
        );

        return false;
    }

    /**
     * What a site on this Joomla lacks, or null. A line older than the listed ones needs the oldest of them. A newer line
     * (7) is let in: this is a minimum, the update file is what limits the lines, and a refusal here would lock the plugin
     * out on the day that line comes out.
     */
    public function lacks(string $joomla): ?string
    {
        $line = (int) $joomla;
        $oldest = min(array_keys(self::JOOMLA));
        $minimum = self::JOOMLA[$line] ?? ($line < $oldest ? self::JOOMLA[$oldest] : null);

        return $minimum !== null && version_compare($joomla, $minimum, '<') ? Text::sprintf('PLG_SYSTEM_EDGEPERF_NEEDS_VERSION', 'Joomla', $minimum, $joomla) : null;
    }

    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        return true;
    }
};
