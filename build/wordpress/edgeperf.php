<?php
/**
 * Plugin Name: Yoolab Edge Performance for YOOtheme Pro
 * Plugin URI: https://github.com/yoolab-dev/yoolab-edge-performance-for-yootheme-pro
 * Description: Deferred UIkit without layout shift, and LCP-aware image loading learned from real visits, for YOOtheme Pro.
 * Version: {{VERSION}}
 * Author: Yoolab
 * Author URI: https://yoolab.dev
 * License: MIT
 * License URI: https://opensource.org/license/mit
 * Text Domain: edgeperf
 * Domain Path: /languages
 * Requires at least: 7.2
 * Requires PHP: 8.4
 * Update URI: https://github.com/yoolab-dev/yoolab-edge-performance-for-yootheme-pro
 */

defined('ABSPATH') || exit();

// A damaged installation, after an interrupted update for example: the site goes on, the log and the owner are told. No
// class of ours can be relied on here.
$edgeperf_failed = static function (\Throwable $e): void {
    static $told = false;
    error_log('edgeperf ' . json_encode(['event' => 'failed', 'level' => 'error', 'where' => 'boot', 'error' => $e::class, 'message' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    $told || add_action('admin_notices', static function () {
        if (current_user_can('activate_plugins')) {
            echo '<div class="notice notice-error"><p>' . esc_html__('Yoolab Edge Performance could not start, so pages may be served without it. The PHP error log has the reason; installing the plugin again usually repairs it.', 'edgeperf') . '</p></div>';
        }
    });
    $told = true;
};

// WordPress reads the .mo file of the exact language only: German (formal), Mexican Spanish and the like get ours.
add_filter('load_textdomain_mofile', static function ($file, $domain) {
    if ($domain !== 'edgeperf' || !is_string($file) || is_file($file) || preg_match('/-(de|es|pt)_\w+\.mo$/D', $file, $language) !== 1) {
        return $file;
    }

    return __DIR__ . '/languages/edgeperf-' . ['de' => 'de_DE', 'es' => 'es_ES', 'pt' => 'pt_BR'][$language[1]] . '.mo';
}, 10, 2);

// First and on its own, so a release that breaks can still be replaced from the dashboard. Not in a WordPress.org build.
try {
    if (is_file(__DIR__ . '/modules/edgeperf-wordpress/src/Updates.php')) {
        require_once __DIR__ . '/modules/edgeperf-wordpress/src/Updates.php';
        (new \EdgePerf\Wordpress\Updates(
            plugin_basename(__FILE__),
            'https://github.com/yoolab-dev/yoolab-edge-performance-for-yootheme-pro',
            'edgeperf',
            'Yoolab Edge Performance for YOOtheme Pro',
        ))->register();
    }
} catch (\Throwable $e) {
    $edgeperf_failed($e);
}

// Scheduled events are re-created on the next load; uninstall.php removes the stored data.
register_deactivation_hook(__FILE__, function ($network_wide) {
    $each_site = static function (callable $run) use ($network_wide): void {
        if (!$network_wide) {
            $run();

            return;
        }
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $site) {
            switch_to_blog($site);
            $run();
            restore_current_blog();
        }
    };
    $each_site(static function (): void {
        wp_clear_scheduled_hook('edgeperf_cleanup');
        wp_clear_scheduled_hook('edgeperf_purge_all');
        wp_clear_scheduled_hook('edgeperf_purge_pending');
        delete_option('edgeperf_purge_pending'); // its wp-cron run is gone too
    });

    // Cached pages link a stylesheet that goes with the plugin's files, so they go first. Not before WordPress has stored that
    // the plugin is off, which it does after this hook: a visit in between would put a page of ours back in the cache.
    add_action($network_wide ? 'update_site_option_active_sitewide_plugins' : 'update_option_active_plugins', static function () use ($each_site): void {
        try {
            // Not loaded yet when YOOtheme Pro is not the active theme; missing in a damaged installation.
            if (is_file(__DIR__ . '/vendor/autoload.php')) {
                require_once __DIR__ . '/vendor/autoload.php';
                $each_site(static fn() => (new \EdgePerf\Wordpress\CachePlugins())->purgeAll(true));
            }
        } catch (\Throwable $e) {
            error_log('edgeperf ' . json_encode(['event' => 'failed', 'level' => 'error', 'where' => 'deactivation', 'error' => $e::class, 'message' => $e->getMessage()], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        }
    });
});

// Based on the YOOtheme Starter Plugin entry file (MIT, see NOTICE).
add_action('after_setup_theme', function () use ($edgeperf_failed) {
    // YOOtheme Pro is not the active theme: stay inert.
    if (!class_exists(\YOOtheme\Application::class, false)) {
        return;
    }

    try {
        foreach (['/vendor/autoload.php', '/modules/edgeperf-wordpress/bootstrap.php'] as $file) {
            // Requiring a missing file ends the request; no catch would see it.
            is_file(__DIR__ . $file) || throw new \RuntimeException('Missing file: ' . $file);
        }
        $loader = require __DIR__ . '/vendor/autoload.php';
        // On a page, a damaged class costs only its own effect. In the dashboard it would break the settings screen halfway:
        // there it is all of them, or the notice.
        if (is_admin() && $loader instanceof \Composer\Autoload\ClassLoader) {
            foreach ($loader->getClassMap() as $class => $file) {
                if (str_starts_with($class, 'EdgePerf\\') && !class_exists($class) && !interface_exists($class)) {
                    throw new \RuntimeException('Missing file: ' . basename($file));
                }
            }
        }
        (require __DIR__ . '/modules/edgeperf-wordpress/bootstrap.php') === true || throw new \RuntimeException('Missing part of bootstrap.php');
    } catch (\Throwable $e) {
        $edgeperf_failed($e);
    }
}, 20);
