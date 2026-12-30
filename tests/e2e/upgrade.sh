#!/usr/bin/env bash
# Upgrade test on the lab's sites, the way a site owner does it:
#   1. the published release FROM is installed, saves settings and learns a page;
#   2. the zip in dist/ is installed over it: still active, settings and learned data kept, new code running;
#   3. a made-up later version is offered by the update file and installed by the CMS's own updater, and a
#      package that does not match its checksum is refused.
# GitHub is played by files on the site itself: WordPress through a must-use plugin that answers for
# github.com, Joomla through the update address in its database. Not covered: GitHub's own redirects.
#
# Usage: bin/build.sh all <version> && VERSION=<version> tests/e2e/upgrade.sh [wordpress|joomla|joomla54|all]
#   FROM=0.2.0 (default) · needs gh to download that release
set -euo pipefail
# shellcheck source=tests/e2e/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
sites="${1:-all}"
[[ "$sites" != all ]] || sites="wordpress joomla joomla54"
version="${VERSION:-0.0.0-dev}"
from="${FROM:-0.2.0}"
later=9.9.9
repo=yoolab-dev/yoolab-edge-performance-for-yootheme-pro
work="$(mktemp -d)"
fake=wp-content/mu-plugins/edgeperf-github.php
# shellcheck disable=SC2329 # called by the trap
cleanup() {
    compose exec -T wordpress sh -c "rm -rf release-test $fake" || true
    for site in joomla joomla54; do compose exec -T "$site" rm -rf release-test || true; done
    rm -rf "${work:?}"
}
trap cleanup EXIT

[[ -n "${VERSION:-}" ]] || "$root/bin/build.sh" all "$version" >/dev/null
gh release download "v$from" --repo "$repo" --dir "$work/from" >/dev/null
(cd "$work/from" && sha256sum --quiet -c SHA256SUMS)
DIST="$work/later" "$root/bin/build.sh" all "$later" >/dev/null

installed() { # <site>: version as the CMS sees it, and whether it is on
    if [[ "$1" == wordpress ]]; then
        echo "$(wp plugin get edgeperf --field=version) $(wp plugin get edgeperf --field=status)"
    else
        sql "$1" "SELECT CONCAT(JSON_UNQUOTE(JSON_EXTRACT(manifest_cache, '\$.version')), IF(enabled = 1, ' active', ' inactive')) FROM #__extensions WHERE element = 'edgeperf' AND folder = 'system'"
    fi
}
settings() { # <site>
    if [[ "$1" == wordpress ]]; then wp option get edgeperf_settings --format=json; else sql "$1" "SELECT params FROM #__extensions WHERE element = 'edgeperf' AND folder = 'system'"; fi
}
report() { # <site>: a visitor's measurement of /learned/
    local url="${base[$1]}/wp-json/edgeperf/v1/beacon"
    [[ "$1" == wordpress ]] || url="${base[$1]}/index.php?option=com_ajax&group=system&plugin=edgeperf&format=raw"
    curl -s -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' -d '{"v":1,"path":"/learned/","vc":"d","lcp":"kept.webp"}' "$url"
}
publish() { # <site>: puts the later release where the site will look for it
    compose exec -T "$1" rm -rf release-test
    compose cp "$work/later" "$1:/var/www/html/release-test" >/dev/null 2>&1
    compose exec -T "$1" chown -R www-data: release-test
}
joomla_update() { # <site>: Extensions → Update, as an administrator; prints the page's messages
    local admin="${base[$1]}/administrator/index.php" jar="$work/$1.cookies" id
    token() { grep -oE 'name="[0-9a-f]{32}"' | head -1 | cut -d'"' -f2; }
    [[ -s "$jar" ]] || curl -s -L -o /dev/null -b "$jar" -c "$jar" --data-urlencode username=admin --data-urlencode passwd=yootheme-local-123 \
        -d option=com_login -d task=login -d "$(curl -s -c "$jar" "$admin" | token)=1" "$admin"
    compose exec -T -u www-data "$1" php cli/joomla.php update:extensions:check -n >/dev/null
    id="$(sql "$1" "SELECT update_id FROM #__updates WHERE element = 'edgeperf' AND version = '$later'")"
    [[ -n "$id" ]] || { echo "no update offered"; return; }
    curl -s -L -b "$jar" -c "$jar" -d option=com_installer -d task=update.update -d "cid[]=$id" \
        -d "$(curl -s -b "$jar" -c "$jar" "$admin?option=com_installer&view=update" | token)=1" "$admin?option=com_installer&view=update"
}

for site in $sites; do
    kind="$([[ $site == wordpress ]] && echo wordpress || echo joomla)"
    # A clean start: uninstalled, so nothing of an earlier run counts as kept.
    if [[ "$site" == wordpress ]]; then
        wp plugin is-installed edgeperf && wp plugin uninstall edgeperf --deactivate >/dev/null
    else
        id="$(sql "$site" "SELECT extension_id FROM #__extensions WHERE element = 'edgeperf' AND folder = 'system'")"
        [[ -z "$id" ]] || compose exec -T -u www-data "$site" php cli/joomla.php extension:remove "$id" -n >/dev/null
        check "$site uninstall removes the table" [ -z "$(sql "$site" "SHOW TABLES LIKE '#__edgeperf_store'")" ]
    fi

    install_zip "$site" "$work/from/edgeperf-$kind-$from.zip"
    path="$(fixtures "$site" | tail -1)"
    if [[ "$site" == wordpress ]]; then
        wp option update edgeperf_settings '{"defer":true,"lcp":true,"beacon":true,"font_fallback":true,"font_preload":true,"hold_paint":false,"hold_slideshow":true}' --format=json >/dev/null
    else
        sql "$site" "UPDATE #__extensions SET params = '{\"font_preload\":\"1\",\"hold_slideshow\":\"1\"}' WHERE element = 'edgeperf' AND folder = 'system'"
    fi
    sleep 3 # OPcache
    check "$site $from installed" [ "$(installed "$site")" = "$from active" ]
    check "$site $from learns" [ "$(report "$site")" = 204 ]
    before="$(settings "$site")"
    learned="$(profile "$site")"

    since="$(now)"
    install_zip "$site" "$root/dist/edgeperf-$kind-$version.zip"
    sleep 3
    check "$site $version installed over it, still on" [ "$(installed "$site")" = "$version active" ]
    check "$site settings kept" [ "$(settings "$site" | jq -cS .)" = "$(jq -cS . <<<"$before")" ]
    check "$site learned data kept" [ "$(profile "$site" | jq -cS .)" = "$(jq -cS . <<<"$learned")" ]
    check "$site page optimised" has "$(curl -s "${base[$site]}$path")" edgeperf-preinit
    check "$site still learns" [ "$(report "$site")" = 204 ]
    [[ "$site" == wordpress ]] || check "$site schema version recorded" [ -n "$(sql "$site" "SELECT version_id FROM #__schemas s JOIN #__extensions e USING (extension_id) WHERE e.element = 'edgeperf' AND e.folder = 'system'")" ]

    publish "$site"
    if [[ "$site" == wordpress ]]; then
        compose exec -T wordpress sh -c "mkdir -p wp-content/mu-plugins && cat >$fake" <<'PHP'
<?php
add_filter('pre_http_request', function ($reply, $args, $url) {
    if (!str_starts_with($url, 'https://github.com/yoolab-dev/yoolab-edge-performance-for-yootheme-pro/releases/')) {
        return $reply;
    }
    $file = ABSPATH . 'release-test/' . basename($url);
    if (!empty($args['stream'])) {
        copy($file, $args['filename']);
    }
    return ['headers' => [], 'body' => empty($args['stream']) ? file_get_contents($file) : '', 'response' => ['code' => is_file($file) ? 200 : 404, 'message' => ''], 'cookies' => [], 'filename' => $args['filename']];
}, 10, 3);
PHP
        wp transient delete update_plugins --network >/dev/null
        check "$site offers $later" [ "$(wp plugin list --name=edgeperf --field=update_version)" = "$later" ]
        row="$(wp --user=admin eval 'require_once ABSPATH . "wp-admin/includes/admin.php"; set_current_screen("plugins"); wp_plugin_update_row("edgeperf/edgeperf.php", get_plugins()["edgeperf/edgeperf.php"]);')"
        check "$site shows the notice on the plugins screen" has "$row" 'There is a new version of Yoolab Edge Performance'
        compose exec -T wordpress sh -c 'echo changed >> release-test/edgeperf-wordpress-9.9.9.zip'
        compose run --rm -T wp-cli wp plugin update edgeperf >"$work/out.txt" 2>&1 || true
        check "$site refuses a zip that does not match" has "$(cat "$work/out.txt")" 'does not match the checksum'
        check "$site keeps $version then" [ "$(installed "$site")" = "$version active" ]
        publish "$site"
        wp plugin update edgeperf >/dev/null || true
    else
        # Only the addresses change; the file is the one a release would carry.
        compose exec -T "$site" sed -i "s|https://github.com/$repo/releases/download/v$later/|http://localhost/release-test/|" release-test/edgeperf-joomla-update.xml
        check "$site update address registered" [ "$(sql "$site" "SELECT COUNT(*) FROM #__update_sites WHERE location LIKE 'https://github.com/$repo/%/edgeperf-joomla-update.xml' AND enabled = 1")" = 1 ]
        sql "$site" "UPDATE #__update_sites SET location = 'http://localhost/release-test/edgeperf-joomla-update.xml' WHERE location LIKE '%edgeperf-joomla-update.xml'"
        compose exec -T "$site" sh -c 'echo changed >> release-test/edgeperf-joomla-9.9.9.zip'
        joomla_update "$site" >"$work/out.txt"
        check "$site refuses a zip that does not match" [ "$(installed "$site")" = "$version active" ]
        check "$site had offered $later" lacks "$(cat "$work/out.txt")" 'no update offered'
        compose cp "$work/later/edgeperf-joomla-$later.zip" "$site:/var/www/html/release-test/" >/dev/null 2>&1
        joomla_update "$site" >"$work/out.txt"
    fi
    sleep 3
    check "$site updated to $later by the CMS, still on" [ "$(installed "$site")" = "$later active" ]
    check "$site learned data kept again" has "$(profile "$site")" kept.webp
    check "$site page optimised after the update" has "$(curl -s "${base[$site]}$path")" edgeperf-preinit
    # A "failed" event is the plugin's own; the rest is PHP's.
    errors="$(log_since "$site" "$since" | grep -E 'PHP (Fatal|Warning|Parse|Deprecated|Notice)|"event":"failed"' | grep -i edgeperf || true)"
    check "$site no PHP errors from the plugin ${errors:0:600}" [ -z "$errors" ]
done
finish
