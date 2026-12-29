#!/usr/bin/env bash
# What a visitor sees when the plugin breaks: the page, without the plugin's changes, and one log line for the
# owner. Each fault is undone again, also when the script stops halfway.
#
# Usage: tests/e2e/faults.sh <wordpress|joomla|joomla54> <page path>   (run.sh installs the plugin and the page)
set -euo pipefail
# shellcheck source=tests/e2e/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
site="$1"
url="${base[$site]}$2"
if [[ "$site" == wordpress ]]; then
    plugin=wp-content/plugins/edgeperf
    beacon="${base[$site]}/wp-json/edgeperf/v1/beacon"
else
    plugin=plugins/system/edgeperf
    beacon="${base[$site]}/index.php?option=com_ajax&group=system&plugin=edgeperf&format=raw"
fi
switch=wp-content/mu-plugins/edgeperf-fault.php
repair() {
    compose exec -T "$site" sh -c "[ ! -f $plugin/vendor/autoload.off ] || mv $plugin/vendor/autoload.off $plugin/vendor/autoload.php"
    if [[ "$site" == wordpress ]]; then compose exec -T wordpress rm -f "$switch"; else sql "$site" "RENAME TABLE IF EXISTS #__edgeperf_off TO #__edgeperf_store" 2>/dev/null || true; fi
}
trap repair EXIT
page() { curl -s -w '\nstatus=%{http_code}' "$url"; }
report() { curl -s -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' -d "{\"v\":1,\"path\":\"/$RANDOM\",\"vc\":\"m\",\"lcp\":\"a.webp\"}" "$beacon"; }
# shellcheck disable=SC2329 # called through check
served() { has "$1" status=200 && has "$1" 'id="t-end"' && has "$1" '</html>' && lacks "$1" edgeperf-preinit && lacks "$1" 'Fatal error'; }

check "$site healthy: the plugin is at work" has "$(page)" edgeperf-preinit
check "$site healthy: a report is stored" [ "$(report)" = 204 ]

since="$(now)"
if [[ "$site" == wordpress ]]; then # a fault in our own code path: another plugin's filter throws
    compose exec -T wordpress sh -c "mkdir -p wp-content/mu-plugins && cat >$switch" <<<'<?php add_filter("edgeperf_settings", fn() => throw new Error("injected fault")); add_filter("option_edgeperf_profile", fn() => throw new Error("injected fault"));'
else # the plugin's table is gone
    sql "$site" "RENAME TABLE #__edgeperf_store TO #__edgeperf_off"
fi
check "$site fault while optimising: the page is served as it was" served "$(page)"
check "$site fault while storing: the report gets a plain 500" [ "$(report)" = 500 ]
sleep 1
check "$site fault: the log names it" has "$(log_since "$site" "$since")" '"event":"failed"'
repair
check "$site repaired: the plugin is at work again" has "$(page)" edgeperf-preinit

since="$(now)" # an update that stopped halfway
compose exec -T "$site" mv "$plugin/vendor/autoload.php" "$plugin/vendor/autoload.off"
sleep 3 # OPcache looks at files again every 2 s
check "$site incomplete files: the page is served without the plugin" served "$(page)"
sleep 1
check "$site incomplete files: the log names them" has "$(log_since "$site" "$since")" 'Missing file'
[[ "$site" != wordpress ]] || check "$site incomplete files: the owner is told" has "$(wp --user=admin eval 'do_action("admin_notices");')" 'could not start'
repair
sleep 3
check "$site complete again: the plugin is at work" has "$(page)" edgeperf-preinit
finish
