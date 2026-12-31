<?php

declare(strict_types=1);

/** The two Joomla types the installer script (build/joomla/script.php) names, and the constants it reads. */

namespace Joomla\CMS\Installer;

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
