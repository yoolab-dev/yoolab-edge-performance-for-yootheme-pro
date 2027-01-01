<?php

declare(strict_types=1);

/** What the installer script (build/joomla/script.php) names of Joomla, and the constants it reads. */

namespace Joomla\CMS\Installer {
    defined('_JEXEC') || define('_JEXEC', 1);
    defined('JVERSION') || define('JVERSION', '4.4.14'); // a site the script refuses

    class InstallerAdapter {}

    interface InstallerScriptInterface
    {
        public function install(InstallerAdapter $adapter): bool;

        public function update(InstallerAdapter $adapter): bool;

        public function uninstall(InstallerAdapter $adapter): bool;

        public function preflight(string $type, InstallerAdapter $adapter): bool;

        public function postflight(string $type, InstallerAdapter $adapter): bool;
    }
}

namespace Joomla\CMS\Language {
    /** Joomla's translator in English: it reads the package's own file, as Joomla does before it calls the installer script. */
    class Text
    {
        public static function sprintf(string $key, string|int ...$values): string
        {
            static $texts = null;
            $texts ??= (array) parse_ini_file((glob(dirname(__DIR__) . '/build/joomla/language/en-GB/*.sys.ini') ?: [''])[0], false, INI_SCANNER_RAW);

            return sprintf($texts[$key] ?? $key, ...$values);
        }
    }
}
