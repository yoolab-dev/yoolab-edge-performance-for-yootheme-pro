#!/usr/bin/env bash
# Load test. Run run.sh first: it installs the plugin and makes the test page. Two parts:
#   1. The test page, compared with the same site while this plugin is off. All limits of the load test script count.
#   2. One measurement after every three page views, each for another page address: the public address a stranger can
#      hammer. With the plugin off nobody answers a measurement, so the script's comparison of times is shown, not
#      counted. Instead every request must be answered with success, in the burst too, and the stored profile must stay small.
#
# Usage: STRESS=<path of the load test script> tests/e2e/stress.sh <wordpress|joomla|joomla54> [more options for it]
# The script gets --container, --off, --on and --url or --targets; it runs vegeta and compares errors, times, memory.
set -euo pipefail
self="$(readlink -f "${BASH_SOURCE[0]}")"
# shellcheck source=tests/e2e/lib.sh
source "$(dirname "$self")/lib.sh"

if [[ "${1:-}" == switch ]]; then # <site> <0|1>
    if [[ "$2" == wordpress ]]; then
        wp plugin "$([[ $3 == 1 ]] && echo activate || echo deactivate)" edgeperf >/dev/null
    else
        sql "$2" "UPDATE #__extensions SET enabled = $3 WHERE element = 'edgeperf' AND folder = 'system'"
        compose exec -T "$2" rm -rf {,administrator/}cache/{com_plugins,_system}
    fi
    sleep 3
    exit
fi

site="${1:?wordpress, joomla or joomla54}"
shift
[[ -x "${STRESS:-}" ]] || { echo "stress: set STRESS to the load test script" >&2; exit 2; }
work="$(mktemp -d)"
trap '"$self" switch "$site" 1; forget "$site"; rm -rf "${work:?}"' EXIT
"$self" switch "$site" 1
forget "$site"
page="${base[$site]}$(fixtures "$site" | tail -1)"
beacon="${base[$site]}/index.php?option=com_ajax&group=system&plugin=edgeperf&format=raw"
[[ "$site" != wordpress ]] || beacon="${base[$site]}/wp-json/edgeperf/v1/beacon"
check "the page carries this plugin's work" has "$(curl -s "$page")" 'id="edgeperf-'
container="$(compose ps --format '{{.Name}}' "$site")"
attack() { # <name> <options for the script...>
    "$STRESS" --container "$container" --off "'$self' switch $site 0" --on "'$self' switch $site 1" "${@:2}" 2>&1 | tee "$work/$1.log" || true
    check "$1: the test got to its end" grep -qE '^(PASS|FAIL) failed requests in the burst' "$work/$1.log"
}

echo "== the page: $page"
attack page --url "$page" "$@"
if grep -q '^FAIL' "$work/page.log"; then failed=1; fi

echo "== one measurement per three page views"
for n in $(seq 500); do
    printf '{"v":1,"path":"/stress-%d/","vc":"%s","lcp":"photo-%d.webp","off":80}' "$n" "$([[ $((n % 2)) == 0 ]] && echo m || echo d)" "$n" >"$work/$n.json"
    printf 'GET %s\n\nGET %s\n\nGET %s\n\nPOST %s\nContent-Type: application/json\n@%s\n\n' "$page" "$page" "$page" "$beacon" "$work/$n.json"
done >"$work/targets"
attack measurements --targets "$work/targets" "$@"
check "measurements: the script's other limits" [ -z "$(grep '^FAIL' "$work/measurements.log" | grep -vE 'median p95|in the burst' || true)" ]
check "measurements: no failed request in the burst" grep -qE 'in the burst \([0-9]+/s\): 0 ' "$work/measurements.log"
codes="$(vegeta attack -targets "$work/targets" -rate 40 -duration 30s -timeout 15s | vegeta report -type json | jq -r '.status_codes | keys | join(" ")')"
check "measurements: every answer of the long run is a success, got $codes" [ -z "$(tr ' ' '\n' <<<"$codes" | grep -v '^2' || true)" ]
size="$(profile "$site" | wc -c)"
echo "stored profile: $size bytes"
check "measurements reached the plugin" [ "$size" -gt 100 ]
check "the stored profile stays small" [ "$size" -lt 262144 ]
finish
