<?php
/**
 * Removes everything the plugin stored, on every site of a network: learned profile, settings, scheduled events and the
 * published stylesheets in uploads/edgeperf. Runs without the plugin loaded; a damaged installation must not stand in the
 * way, so only the purge at the end uses a class of ours.
 */

defined('WP_UNINSTALL_PLUGIN') || exit();

$edgeperf_clean = static function (): void {
    delete_option('edgeperf_profile');
    delete_option('edgeperf_settings');
    delete_option('edgeperf_purge_pending');
    wp_clear_scheduled_hook('edgeperf_cleanup');
    wp_clear_scheduled_hook('edgeperf_purge_all');
    wp_clear_scheduled_hook('edgeperf_purge_pending');

    $uploads = wp_upload_dir(null, false);
    if ($uploads['error'] === false) {
        $dir = $uploads['basedir'] . '/edgeperf';
        // Only our own file names; the directory is removed when nothing else is in it.
        foreach (glob($dir . '/theme-*.css') ?: [] as $file) {
            unlink($file); // nosemgrep
        }
        if (is_dir($dir)) {
            @rmdir($dir);
        }
    }

    // Again after the deactivation: on a network WordPress deletes a plugin that single sites still use, and then no
    // deactivation ran there. Their cached pages would keep a link to the stylesheets deleted above.
    try {
        if (is_file(__DIR__ . '/vendor/autoload.php')) {
            require_once __DIR__ . '/vendor/autoload.php';
            (new \EdgePerf\Wordpress\CachePlugins())->purgeAll(true);
        }
    } catch (\Throwable $e) {
        error_log('edgeperf ' . json_encode(['event' => 'failed', 'level' => 'error', 'where' => 'uninstall', 'error' => $e::class, 'message' => $e->getMessage()], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }
    delete_transient('edgeperf_purged_at');
};

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $edgeperf_site) {
        switch_to_blog($edgeperf_site);
        $edgeperf_clean();
        restore_current_blog();
    }
} else {
    $edgeperf_clean();
}
