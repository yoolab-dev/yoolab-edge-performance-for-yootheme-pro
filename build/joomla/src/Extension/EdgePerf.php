<?php

declare(strict_types=1);

namespace Joomla\Plugin\System\EdgePerf\Extension;

defined('_JEXEC') or exit;

use Composer\Autoload\ClassLoader;
use EdgePerf\BeaconEndpoint;
use EdgePerf\Guard;
use EdgePerf\Joomla\Field\LearnedField;
use EdgePerf\Joomla\PageCache;
use EdgePerf\Joomla\Site;
use EdgePerf\Joomla\Store;
use EdgePerf\Log;
use EdgePerf\Settings;
use EdgePerf\Texts;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\AbstractEvent;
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

    /** @return array<string, string|array{string, int}> */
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
        $loader = null;
        try {
            // Requiring a missing file ends the request; no catch would see it.
            is_file($autoload) || throw new \RuntimeException('Missing file: vendor/autoload.php');
            $loader = require $autoload;
            // Guard keeps the faults of all other classes in. Joomla itself loads LearnedField, outside of it.
            foreach ($this->getApplication()?->isClient('site') ? [Guard::class] : [Guard::class, LearnedField::class] as $class) {
                class_exists($class) || throw new \RuntimeException('Missing class: ' . $class);
            }
            $this->ready = true;
        } catch (\Throwable $e) {
            // With our classes out of reach, Joomla's options form shows an empty field instead of ending in an error.
            if ($loader instanceof ClassLoader) {
                $loader->unregister();
            }
            error_log('edgeperf ' . json_encode(['event' => 'failed', 'level' => 'error', 'where' => 'boot', 'error' => $e::class, 'message' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        }
    }

    public function onAfterRender(): void
    {
        $app = $this->app();
        if (!$this->ready || $app === null) {
            return;
        }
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
        $app = $this->app();
        if (!$this->ready || $app === null) {
            return;
        }
        if ($app->isClient('administrator')) {
            $user = $app->getIdentity();
            if ($user === null || !$user->authorise('core.admin') || !Session::checkToken('post')) {
                throw new \RuntimeException(self::text($app, 'Not allowed.'), 403);
            }
            if ($app->getInput()->post->getCmd('edgeperf_action') === 'reset') {
                $this->site()->reset();
                $app->enqueueMessage(self::text($app, 'Learned data cleared; pages will be measured again.'), 'message');
            }
            $app->redirect(Uri::base() . 'index.php?option=com_plugins&view=plugin&layout=edit&extension_id=' . $this->extensionId());

            return; // redirect() ends the request, but declares "void": an administrator's request is never read as a report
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
        // Every event of Joomla is one of these; the interface alone has no getArguments().
        $args = $event instanceof AbstractEvent ? $event->getArguments() : [];
        $context = $args['context'] ?? $args[0] ?? '';
        $table = $args['subject'] ?? $args[1] ?? null;
        if (!$this->ready || $context !== 'com_plugins.plugin' || !is_object($table) || ($table->element ?? '') !== 'edgeperf') {
            return;
        }
        // The options are saved already: a fault here must not turn that into an error page.
        Guard::run('purge', function (): void {
            Log::event('settings.saved', []);
            $this->cache()->purgeAll(true);
        });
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
        if ($this->cache === null) {
            $store = $this->store();
            // Joomla's container promises nothing about what it returns: checked here and in store().
            $factory = Factory::getContainer()->get(CacheControllerFactoryInterface::class);
            $factory instanceof CacheControllerFactoryInterface || throw new \UnexpectedValueException('Joomla has no cache controller factory');
            $this->cache = new PageCache($store, $factory, PluginHelper::isEnabled('system', 'cache'));
        }

        return $this->cache;
    }

    private function store(): Store
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $db instanceof DatabaseInterface || throw new \UnexpectedValueException('Joomla has no database');

        return new Store($db);
    }

    /** The application of a web request. The base class promises less: any application, or none. */
    private function app(): ?CMSApplication
    {
        $app = $this->getApplication();

        return $app instanceof CMSApplication ? $app : null;
    }

    /** In the administrator's language. A damaged language file costs the translation, not the answer. */
    private static function text(CMSApplication $app, string $english): string
    {
        return Guard::run('text', static fn(): string => new Texts($app->getLanguage()?->getTag() ?? '')->get($english), $english);
    }

    private function extensionId(): int
    {
        $plugin = PluginHelper::getPlugin('system', 'edgeperf');

        return is_object($plugin) && is_numeric($plugin->id ?? null) ? (int) $plugin->id : 0;
    }
}
