<?php

declare(strict_types=1);

defined('_JEXEC') or exit;

use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Plugin\System\EdgePerf\Extension\EdgePerf;

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->set(PluginInterface::class, function (Container $container) {
            $config = (array) PluginHelper::getPlugin('system', 'edgeperf');
            try {
                $plugin = new EdgePerf($config);
            } catch (\Throwable $e) { // its file is missing or cut short, after an interrupted update for example
                error_log('edgeperf ' . json_encode(['event' => 'failed', 'level' => 'error', 'where' => 'boot', 'error' => $e::class, 'message' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
                $plugin = new class ($config) extends CMSPlugin {}; // the site goes on without the plugin
            }
            $plugin->setApplication(Factory::getApplication());

            return $plugin;
        });
    }
};
