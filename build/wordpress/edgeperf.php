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
 * Requires at least: 6.4
 * Requires PHP: 8.4
 * Update URI: https://github.com/yoolab-dev/yoolab-edge-performance-for-yootheme-pro
 */

defined('ABSPATH') || exit();

// First and on its own, so a release that breaks can still be replaced from the dashboard. Not in a WordPress.org build.
if (is_file(__DIR__ . '/modules/edgeperf-wordpress/src/Updates.php')) {
    require_once __DIR__ . '/modules/edgeperf-wordpress/src/Updates.php';
    (new \EdgePerf\Wordpress\Updates(
        plugin_basename(__FILE__),
        'https://github.com/yoolab-dev/yoolab-edge-performance-for-yootheme-pro',
        'edgeperf',
        'Yoolab Edge Performance for YOOtheme Pro',
    ))->register();
}

// Scheduled events are re-created on the next load; uninstall.php removes the stored data.
register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('edgeperf_cleanup');
    wp_clear_scheduled_hook('edgeperf_purge_all');
    wp_clear_scheduled_hook('edgeperf_purge_pending');
    delete_option('edgeperf_purge_pending'); // its wp-cron run is gone too
});

// Based on the YOOtheme Starter Plugin entry file (MIT, see NOTICE).
add_action('after_setup_theme', function () {
    // YOOtheme Pro is not the active theme: stay inert.
    if (!class_exists(\YOOtheme\Application::class, false)) {
        return;
    }

    try {
        foreach (['/vendor/autoload.php', '/modules/edgeperf-wordpress/bootstrap.php'] as $file) {
            // Requiring a missing file ends the request; no catch would see it.
            is_file(__DIR__ . $file) || throw new \RuntimeException('Missing file: ' . $file);
            require __DIR__ . $file;
        }
    } catch (\Throwable $e) {
        // A damaged installation: the site goes on without the plugin. No class of ours can be relied on here.
        error_log('edgeperf ' . json_encode(['event' => 'failed', 'level' => 'error', 'where' => 'boot', 'error' => $e::class, 'message' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        add_action('admin_notices', function () {
            if (current_user_can('activate_plugins')) {
                echo '<div class="notice notice-error"><p>' . esc_html('Yoolab Edge Performance could not start, so pages are served without it. The PHP error log has the reason; installing the plugin again usually repairs it.') . '</p></div>';
            }
        });
    }
}, 20);
