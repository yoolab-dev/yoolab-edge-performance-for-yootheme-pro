#!/usr/bin/env bash
# Page caches on the lab's sites. A cached page links a stylesheet the plugin made (uploads/edgeperf, media/edgeperf), so
# it must not outlive that file, and it must be renewed when a visit teaches the plugin something about it.
#   WordPress  the real LiteSpeed Cache on OpenLiteSpeed: deactivate as an administrator does, then delete
#   Joomla     its own page cache, on a site in two languages: a report on a page of each; then uninstall
#
# Usage: [VERSION=0.3.0] tests/e2e/caches.sh [wordpress|joomla|joomla54|all]   (all: at the same time)
# VERSION tests the zips of that version already in dist/ instead of building 0.0.0-dev.
set -euo pipefail
# shellcheck source=tests/e2e/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
sites="${1:-all}"
[[ "$sites" != all ]] || sites="wordpress joomla joomla54"
version="${VERSION:-0.0.0-dev}"
[[ -n "${VERSION:-}" ]] || "$root/bin/build.sh" all "$version" >/dev/null
if [[ "$sites" == *" "* ]]; then
    # shellcheck disable=SC2086 # one word per site
    VERSION="$version" side_by_side "$here/caches.sh" $sites
    exit
fi
site="$sites"
work="$(mktemp -d)"
via=() # OpenLiteSpeed answers for WordPress's own address

# shellcheck disable=SC2329 # called by the trap
undo() { # what the checks changed on the sites
    if [[ " $sites " == *" wordpress "* ]]; then
        wp plugin deactivate litespeed-cache >/dev/null || true
        compose --profile litespeed stop litespeed >/dev/null 2>&1 || true
    fi
    [[ "$site" == wordpress ]] || two_languages "$site" 0 || true
    rm -rf "${work:?}"
}
trap undo EXIT

get() { curl -s "${via[@]}" "$@"; }
stylesheet() { grep -oE 'href="[^"]*/(css/theme|edgeperf/theme-)[^"]*\.css' <<<"$2" | head -1 | cut -d'"' -f2 | sed "s|^/|${base[$1]}/|"; } # <site> <page>
# shellcheck disable=SC2329 # called through check
styled() { [ "$(get -o /dev/null -w '%{http_code}' "$(stylesheet "$1" "$2")")" = 200 ]; } # <site> <page>: its stylesheet exists
# shellcheck disable=SC2329 # called through check
own_stylesheet() { [[ "$(stylesheet "$1" "$2")" == */edgeperf/theme-* ]]; }
report() { # <site> <fields>: a visitor's measurement
    local url="${base[$1]}/wp-json/edgeperf/v1/beacon"
    [[ "$1" == wordpress ]] || url="${base[$1]}/index.php?option=com_ajax&group=system&plugin=edgeperf&format=raw"
    get -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' -d "{\"v\":1,\"vc\":\"d\",$2}" "$url"
}
learn_font() { # <site> <path>: one font the theme's stylesheet declares, which makes the plugin publish its copy
    local family
    family="$(get "$(stylesheet "$1" "$(get "${base[$1]}$2?fresh=$RANDOM")")" | grep -oE '@font-face *\{[^}]*' | grep -oE "font-family: *[\"']?[^;\"']+" | head -1 | sed -E "s/font-family: *[\"']?//")"
    report "$1" "\"path\":\"/font/\",\"fonts\":[{\"f\":\"$family\",\"w\":\"400\",\"s\":\"normal\",\"sa\":100,\"a\":90,\"d\":20}]"
}
two_languages() { # <joomla site> <1|0>: German next to English (texts stay English), and the page cache, starting empty
    compose exec -T "$1" sh -c 'rm -rf language/de-DE administrator/cache/page administrator/cache/com_plugins administrator/cache/_system administrator/cache/com_languages'
    sql "$1" "DELETE FROM #__languages WHERE lang_code = 'de-DE'; DELETE FROM #__extensions WHERE element = 'de-DE' AND type = 'language'; UPDATE #__extensions SET enabled = $2 WHERE element IN ('cache', 'languagefilter') AND folder = 'system' AND type = 'plugin'"
    [[ "$2" == 1 ]] || return 0
    compose exec -T -u www-data "$1" sh -c 'cp -R language/en-GB language/de-DE && rm language/de-DE/localise.php' # a class of the same name
    sql "$1" "INSERT INTO #__languages (lang_code, title, title_native, sef, image, description, metadesc, published, access) VALUES ('de-DE', 'German', 'Deutsch', 'de', 'de_de', '', '', 1, 1);
        INSERT INTO #__extensions (name, type, element, folder, client_id, enabled, access, manifest_cache, params, custom_data) VALUES ('German', 'language', 'de-DE', '', 0, 1, 1, '{}', '{}', '')"
}

wordpress() {
    local page answer jar="$work/admin" nonce
    compose --profile litespeed up -d --wait litespeed >/dev/null 2>&1
    wp plugin is-installed litespeed-cache || wp plugin install litespeed-cache >/dev/null
    wp plugin activate litespeed-cache >/dev/null
    wp litespeed-option set cache 1 >/dev/null
    # OpenLiteSpeed reads .htaccess, where the plugin switches the cache on, only when it starts.
    compose --profile litespeed restart litespeed >/dev/null 2>&1
    via=(--connect-to "localhost:${base[wordpress]##*:}:localhost:$(compose --profile litespeed port litespeed 80 | cut -d: -f2)")
    for _ in $(seq 30); do [[ "$(get -o /dev/null -w '%{http_code}' "$url")" != 200 ]] || break; sleep 1; done
    echo "LiteSpeed Cache $(wp plugin get litespeed-cache --field=version)"

    answer="$(learn_font wordpress "$path")"
    check "wordpress learns a font ($answer)" [ "$answer" = 204 ]
    sleep 2 # the report emptied the cache, and LiteSpeed counts a page stored in that same second as emptied too
    get "$url" >/dev/null
    page="$(get -D "$work/headers" "$url")"
    check "wordpress the page comes from the cache" grep -qi '^x-litespeed-cache: hit' "$work/headers"
    check "wordpress the stored page links the plugin's stylesheet" own_stylesheet wordpress "$page"

    get -o /dev/null -c "$jar" -b 'wordpress_test_cookie=WP%20Cookie%20check' -d 'log=admin&pwd=yootheme-local-123&testcookie=1' "${base[wordpress]}/wp-login.php"
    nonce="$(get -b "$jar" "${base[wordpress]}/wp-admin/plugins.php" | grep -oE 'plugins.php\?action=deactivate&amp;plugin=edgeperf[^"]*' | head -1 | sed 's/&amp;/\&/g')"
    get -o /dev/null -b "$jar" "${base[wordpress]}/wp-admin/$nonce"
    check "wordpress deactivated" [ "$(wp plugin get edgeperf --field=status)" = inactive ]
    page="$(get "$url")"
    check "wordpress deactivated: no stored page is left" lacks "$page" 'id="edgeperf-'
    wp plugin uninstall edgeperf >/dev/null
    page="$(get "$url")"
    check "wordpress deleted: the page has its stylesheet ($(stylesheet wordpress "$page"))" styled wordpress "$page"
}

joomla() { # <site>
    local tag address page id
    two_languages "$1" 1
    check "$1 learns a font" [ "$(learn_font "$1" /index.php/en)" = 204 ]
    for tag in en de; do
        address="${base[$1]}/index.php/$tag"
        get "$address" >/dev/null
        check "$1 $tag: the page still asks for its largest image" has "$(get "$address")" 'lcp:d'
        check "$1 $tag: a visit reports it" [ "$(report "$1" "\"path\":\"/index.php/$tag\",\"lcp\":\"a.webp\"")" = 204 ]
        check "$1 $tag: the stored page is renewed" lacks "$(get "$address")" 'lcp:d'
    done
    page="$(get "$address")"
    check "$1 the page comes from the cache" [ "$(compose exec -T "$1" sh -c 'ls administrator/cache/page | wc -l' | tr -d '[:space:]')" -gt 1 ]
    check "$1 the stored page links the plugin's stylesheet" own_stylesheet "$1" "$page"
    id="$(sql "$1" "SELECT extension_id FROM #__extensions WHERE element = 'edgeperf' AND folder = 'system'")"
    compose exec -T -u www-data "$1" php cli/joomla.php extension:remove "$id" -n >/dev/null
    page="$(get "$address")"
    check "$1 uninstalled: no stored page is left" lacks "$page" 'id="edgeperf-'
    check "$1 uninstalled: the page has its stylesheet ($(stylesheet "$1" "$page"))" styled "$1" "$page"
}

install_zip "$site" "$root/dist/edgeperf-$([[ $site == wordpress ]] && echo wordpress || echo joomla)-$version.zip"
path="$(fixtures "$site" | tail -1)"
url="${base[$site]}$path"
forget "$site"
sleep 3 # OPcache
if [[ "$site" == wordpress ]]; then wordpress; else joomla "$site"; fi
finish "$site caches"
