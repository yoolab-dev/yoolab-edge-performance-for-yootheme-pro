#!/usr/bin/env bash
# The lab's WordPress as a network of two sites: deactivating and deleting the plugin must reach both. The lab's database
# and wp-config.php are put back at the end.
#
# Usage: [VERSION=0.3.0] tests/e2e/network.sh
# VERSION tests the zip of that version already in dist/ instead of building 0.0.0-dev.
set -euo pipefail
# shellcheck source=tests/e2e/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
version="${VERSION:-0.0.0-dev}"
probe=wp-content/mu-plugins/edgeperf-network.php

[[ -n "${VERSION:-}" ]] || "$root/bin/build.sh" wordpress "$version" >/dev/null

# shellcheck disable=SC2329 # called by the trap
undo() {
    compose exec -T wordpress sh -c "rm -f $probe; cp wp-config.network-test.php wp-config.php"
    wp db reset --yes >/dev/null
    wp db import network-test.sql >/dev/null
    compose exec -T wordpress sh -c 'rm -rf wp-config.network-test.php network-test.sql wp-content/uploads/sites'
}
wp plugin is-installed edgeperf && wp plugin uninstall edgeperf --deactivate >/dev/null
compose exec -T -u www-data wordpress cp -p wp-config.php wp-config.network-test.php
wp db export network-test.sql >/dev/null
trap undo EXIT
wp core multisite-convert --title=Network >/dev/null
wp site create --slug=second --email=admin@example.test >/dev/null

# Stands in for a cache plugin that is active on the whole network: notes which site is emptied, and whether WordPress had
# already stored that the plugin is off.
compose exec -T wordpress sh -c "mkdir -p wp-content/mu-plugins && cat >$probe" <<'PHP'
<?php
define('LSCWP_V', 'test');
add_action('litespeed_purge_all', function () {
    $row = $GLOBALS['wpdb']->get_var("SELECT meta_value FROM {$GLOBALS['wpdb']->sitemeta} WHERE meta_key = 'active_sitewide_plugins'");
    file_put_contents(ABSPATH . 'edgeperf-purged.txt', get_current_blog_id() . (str_contains((string) $row, 'edgeperf') ? ':on ' : ':off '), FILE_APPEND);
});
PHP
purged() { compose exec -T wordpress sh -c 'cat edgeperf-purged.txt 2>/dev/null; rm -f edgeperf-purged.txt'; }
left() { # <site id>: what the plugin stored there
    # shellcheck disable=SC2016 # PHP code
    wp eval "switch_to_blog($1);"' $left = [];
        foreach (["edgeperf_profile", "edgeperf_settings", "edgeperf_purge_pending"] as $o) { get_option($o) === false || $left[] = $o; }
        foreach (["edgeperf_cleanup", "edgeperf_purge_all", "edgeperf_purge_pending"] as $h) { wp_next_scheduled($h) && $left[] = "event:$h"; }
        array_push($left, ...array_map("basename", glob(wp_upload_dir(null, false)["basedir"] . "/edgeperf") ?: []));
        echo implode(" ", $left);'
}

install_zip wordpress "$root/dist/edgeperf-wordpress-$version.zip"
wp plugin deactivate edgeperf >/dev/null
wp plugin activate edgeperf --network >/dev/null
# shellcheck disable=SC2016 # PHP code
wp eval 'foreach (get_sites(["fields" => "ids"]) as $site) {
    switch_to_blog($site);
    update_option("edgeperf_profile", ["offsets" => []]); update_option("edgeperf_settings", ["defer" => true]); update_option("edgeperf_purge_pending", "{}");
    foreach (["edgeperf_cleanup", "edgeperf_purge_pending"] as $hook) { wp_next_scheduled($hook) || wp_schedule_event(time() + 3600, "daily", $hook); }
    wp_mkdir_p($dir = wp_upload_dir(null, false)["basedir"] . "/edgeperf"); touch("$dir/theme-0123456789abcdef.css");
    restore_current_blog();
}'
for id in 1 2; do check "site $id: the plugin stored something" has "$(left "$id")" 'edgeperf_profile'; done
purged >/dev/null

wp plugin deactivate edgeperf --network >/dev/null
check "deactivated: every site's page cache emptied, once the plugin was off" [ "$(purged)" = '1:off 2:off ' ]
for id in 1 2; do check "deactivated, site $id: no scheduled event is left, the data is" [ "$(left "$id")" = 'edgeperf_profile edgeperf_settings edgeperf' ]; done
wp plugin activate edgeperf --url="$(wp site list --site__in=2 --field=url)" >/dev/null # WordPress lets a network delete a plugin one site still uses
purged >/dev/null
wp plugin uninstall edgeperf >/dev/null
check "deleted: every site's page cache emptied" [ "$(purged)" = '1:off 2:off ' ]
for id in 1 2; do check "deleted, site $id: nothing is left ($(left "$id"))" [ -z "$(left "$id")" ]; done
finish network
