<?php

declare(strict_types=1);

namespace Joomla\Plugin\System\EdgePerf\Extension;

defined('_JEXEC') or exit;

use EdgePerf\BeaconEndpoint;
use EdgePerf\Guard;
use EdgePerf\Joomla\PageCache;
use EdgePerf\Joomla\Site;
use EdgePerf\Joomla\Store;
use EdgePerf\Log;
use EdgePerf\Settings;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\EventInterface;
use Joomla\Event\Priority;
use Joomla\Event\SubscriberInterface;
use YOOtheme\Application;

// Based on the YOOtheme Starter Plugin entry file (MIT, see NOTICE).
final class EdgePerf extends CMSPlugin implements SubscriberInterface
{
    /** False while the plugin's files are incomplete (an interrupted update): then every handler stays out. */
    private bool $ready = false;

    private ?Site $site = null;

    private ?PageCache $cache = null;

    public static function getSubscribedEvents(): array
    {
        return [
            'onAfterInitialise' => ['onAfterInitialise', Priority::LOW],
            // Runs late so other plugins' changes are in the body; Joomla's page cache stores the
            // body later, in onAfterRespond, so cached pages are the optimised ones.
            'onAfterRender' => ['onAfterRender', Priority::LOW],
            'onAjaxEdgeperf' => 'onAjax',
            'onExtensionAfterSave' => 'onExtensionAfterSave',
        ];
    }

    public function onAfterInitialise(): void
    {
        // Always autoloadable: the options field needs our classes even when YOOtheme is not booted.
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        try {
            // Requiring a missing file ends the request; no catch would see it.
            is_file($autoload) || throw new \RuntimeException('Missing file: vendor/autoload.php');
            require_once $autoload;
            $this->ready = class_exists(Guard::class);
        } catch (\Throwable $e) {
            error_log('edgeperf ' . json_encode(['event' => 'failed', 'level' => 'error', 'where' => 'boot', 'error' => $e::class, 'message' => $e->getMessage()], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        }
    }

    public function onAfterRender(): void
    {
        if (!$this->ready) {
            return;
        }
        $app = $this->getApplication();
        $input = $app->getInput();
        if (!$app->isClient('site') || !class_exists(Application::class, false)
            || $input->getMethod() !== 'GET' || $input->getCmd('option') === 'com_ajax'
            || $app->getDocument()?->getType() !== 'html') {
            return;
        }
        Guard::run('page', function () use ($app): void {
            $path = Uri::getInstance()->getPath();
            $nonce = $app->get('csp_nonce'); // set by System - HTTP Headers
            $app->setBody($this->site()->render(
                $app->getBody(),
                $path === '' ? '/' : $path,
                $this->settings(),
                Uri::root() . 'index.php?option=com_ajax&group=system&plugin=edgeperf&format=raw',
                is_string($nonce) ? $nonce : '',
            ));
        });
    }

    /** Site: the beacon (public, validated, budgeted). Administrator: the options field's reset button. */
    public function onAjax(EventInterface $event): void
    {
        if (!$this->ready) {
            return;
        }
        $app = $this->getApplication();
        if ($app->isClient('administrator')) {
            $user = $app->getIdentity();
            if ($user === null || !$user->authorise('core.admin') || !Session::checkToken('post')) {
                throw new \RuntimeException('Not allowed.', 403);
            }
            if ($app->getInput()->post->getCmd('edgeperf_action') === 'reset') {
                $this->site()->reset();
                $app->enqueueMessage('Learned data cleared; pages will be measured again.', 'message');
            }
            $app->redirect(Uri::base() . 'index.php?option=com_plugins&view=plugin&layout=edit&extension_id=' . $this->extensionId());
        }
        if ($app->getInput()->getMethod() !== 'POST') {
            $app->setHeader('status', '405', true);

            return;
        }
        $body = (string) file_get_contents('php://input', false, null, 0, BeaconEndpoint::MAX_BODY + 1);
        $app->setHeader('status', (string) Guard::run('beacon', fn(): int => $this->site()->beacon($body), 500), true);
    }

    /** Saving this plugin's options changes every page: clear the page cache. */
    public function onExtensionAfterSave(EventInterface $event): void
    {
        $args = $event->getArguments();
        $context = $args['context'] ?? $args[0] ?? '';
        $table = $args['subject'] ?? $args[1] ?? null;
        if (!$this->ready || $context !== 'com_plugins.plugin' || !is_object($table) || ($table->element ?? '') !== 'edgeperf') {
            return;
        }
        Log::event('settings.saved', []);
        // The options are saved already: a purge that fails must not turn that into an error page.
        Guard::run('purge', fn() => $this->cache()->purgeAll(true));
    }

    private function settings(): Settings
    {
        $values = [];
        foreach (['defer' => 1, 'lcp' => 1, 'beacon' => 1, 'font_fallback' => 1, 'font_preload' => 0, 'hold_paint' => 0, 'hold_slideshow' => 0] as $key => $default) {
            $values[$key] = in_array($this->params->get($key, $default), [1, '1', true], true);
        }

        return Settings::fromArray($values);
    }

    private function site(): Site
    {
        return $this->site ??= new Site($this->store(), $this->cache());
    }

    private function cache(): PageCache
    {
        return $this->cache ??= new PageCache(
            $this->store(),
            Factory::getContainer()->get(CacheControllerFactoryInterface::class),
            PluginHelper::isEnabled('system', 'cache'),
        );
    }

    private function store(): Store
    {
        return new Store(Factory::getContainer()->get(DatabaseInterface::class));
    }

    private function extensionId(): int
    {
        $plugin = PluginHelper::getPlugin('system', 'edgeperf');

        return is_object($plugin) && is_numeric($plugin->id ?? null) ? (int) $plugin->id : 0;
    }
}
