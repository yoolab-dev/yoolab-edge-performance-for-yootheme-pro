#!/usr/bin/env bash
# What people see when the plugin breaks. Visitors: the page, without the plugin's changes. The owner: one log line, and
# the screens needed to repair it. Each fault is undone again, also when the script stops halfway.
#
# Usage: tests/e2e/faults.sh <site> <page path>   (run.sh installs the plugin and the page, and names the sites)
set -euo pipefail
# shellcheck source=tests/e2e/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
site="$1"
url="${base[$site]}$2"
if [[ "$site" == wordpress* ]]; then
    plugin=wp-content/plugins/edgeperf
    beacon="${base[$site]}/wp-json/edgeperf/v1/beacon"
    screen="${base[$site]}/wp-admin/options-general.php?page=edgeperf"
    switch='name="edgeperf[defer]"'
else
    plugin=plugins/system/edgeperf
    beacon="${base[$site]}/index.php?option=com_ajax&group=system&plugin=edgeperf&format=raw"
    id="$(sql "$site" "SELECT extension_id FROM #__extensions WHERE element = 'edgeperf' AND folder = 'system'")"
    screen="${base[$site]}/administrator/index.php?option=com_plugins&task=plugin.edit&extension_id=$id"
    switch='name="jform[params][defer]"'
fi
filter=wp-content/mu-plugins/edgeperf-fault.php
jar="$(mktemp)"
damaged=
damage() { # <file of the plugin> <missing|cut>: what an update that stopped halfway leaves behind
    damaged="$plugin/$1"
    compose exec -T "$site" sh -c "cp -p $damaged /tmp/edgeperf-kept && rm $damaged"
    [[ "$2" == missing ]] || compose exec -T "$site" sh -c "head -c \$((\$(stat -c %s /tmp/edgeperf-kept) / 2)) /tmp/edgeperf-kept >$damaged"
}
repair() {
    [[ -z "$damaged" ]] || compose exec -T "$site" cp -p /tmp/edgeperf-kept "$damaged"
    damaged=
    if [[ "$site" == wordpress* ]]; then compose exec -T "$site" rm -f "$filter"; else sql "$site" "RENAME TABLE IF EXISTS #__edgeperf_off TO #__edgeperf_store" 2>/dev/null || true; fi
}
trap 'repair || true; look_at_files "$site" usual; rm -f "$jar"' EXIT
page() { curl -s -w '\nstatus=%{http_code}' "$url"; }
owner() { curl -s -L -b "$jar" -c "$jar" -w '\nstatus=%{http_code}' "$1"; } # <address>, signed in
report() { curl -s -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' -d "{\"v\":1,\"path\":\"/$RANDOM\",\"vc\":\"m\",\"lcp\":\"a.webp\"}" "$beacon"; }
# shellcheck disable=SC2329 # called through check
whole() { has "$1" status=200 && has "$1" '</html>' && lacks "$1" 'Fatal error'; }
# shellcheck disable=SC2329 # called through check
served() { whole "$1" && has "$1" 'id="t-end"' && lacks "$1" edgeperf-preinit; }
# shellcheck disable=SC2329 # called through check
switches() { whole "$1" && has "$1" "$switch"; }
# shellcheck disable=SC2329 # called through check
told() { whole "$1" && [ "$(grep -o 'Edge Performance could not start' <<<"$1" | wc -l)" = 1 ]; }
save() { # Joomla's options, as the form sends them: prints the status
    curl -s -o /dev/null -w '%{http_code}' -b "$jar" -c "$jar" -d "$(owner "$screen" | token)=1" -d task=plugin.apply -d "jform[extension_id]=$id" \
        -d 'jform[enabled]=1' -d 'jform[access]=1' -d 'jform[folder]=system' -d 'jform[element]=edgeperf' -d 'jform[params][defer]=1' \
        "${base[$site]}/administrator/index.php?option=com_plugins&view=plugin&layout=edit&extension_id=$id"
}

look_at_files "$site" always
start="$(log_mark "$site")"
sign_in "$site" "$jar"
check "$site healthy: the plugin is at work" has "$(page)" edgeperf-preinit
check "$site healthy: a report is stored" [ "$(report)" = 204 ]
check "$site healthy: the options screen has the switches" switches "$(owner "$screen")"
silent "$site" healthy "$start"

since="$(log_mark "$site")"
if [[ "$site" == wordpress* ]]; then # a fault in our own code path: another plugin's filter throws
    compose exec -T "$site" sh -c "mkdir -p wp-content/mu-plugins && cat >$filter" <<<'<?php add_filter("edgeperf_settings", fn() => throw new Error("injected fault")); add_filter("option_edgeperf_profile", fn() => throw new Error("injected fault"));'
else # the plugin's table is gone
    sql "$site" "RENAME TABLE #__edgeperf_store TO #__edgeperf_off"
fi
check "$site fault while optimising: the page is served as it was" served "$(page)"
check "$site fault while storing: the report gets a plain 500" [ "$(report)" = 500 ]
check "$site fault: the log names it" has "$(log_since "$site" "$since")" '"event":"failed"'
repair
check "$site repaired: the plugin is at work again" has "$(page)" edgeperf-preinit

broken() { # <file> <missing|cut> <served|working: the page> <what the log says>
    local since now_page
    since="$(log_mark "$site")"
    damage "$1" "$2"
    now_page="$(page)"
    if [[ "$3" == served ]]; then check "$site ${1##*/} $2: the page is served without the plugin" served "$now_page"; else check "$site ${1##*/} $2: the plugin is at work" has "$now_page" edgeperf-preinit; fi
    if [[ "$site" == wordpress* ]]; then
        check "$site ${1##*/} $2: the plugins screen opens and tells the owner" told "$(owner "${base[$site]}/wp-admin/plugins.php")"
    else
        check "$site ${1##*/} $2: the options screen has the switches" switches "$(owner "$screen")"
        check "$site ${1##*/} $2: the options can be saved" [ "$(save)" = 303 ]
    fi
    check "$site ${1##*/} $2: the log names it" has "$(log_since "$site" "$since" | grep '"event":"failed"')" "$4"
    repair
}
broken vendor/autoload.php missing served vendor/autoload.php
if [[ "$site" == wordpress* ]]; then
    broken modules/edgeperf-wordpress/src/Updates.php cut working Updates.php
    broken modules/edgeperf/src/Settings.php cut served Settings.php
    broken modules/edgeperf-wordpress/bootstrap.php cut served bootstrap.php
else
    broken modules/edgeperf/src/Guard.php missing served Guard
    broken modules/edgeperf/src/Guard.php cut served Guard.php
    broken modules/edgeperf-joomla/src/Field/LearnedField.php cut working LearnedField.php
    broken src/Extension/EdgePerf.php missing served EdgePerf
    broken modules/edgeperf/src/Log.php missing working Log
fi
check "$site complete again: the plugin is at work" has "$(page)" edgeperf-preinit
check "$site complete again: the options screen has the switches" switches "$(owner "$screen")"
silent "$site" "through all faults, deprecations" "$start" Deprecated # a damaged file explains a warning, never a deprecation
finish "$site faults"
