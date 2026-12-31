#!/usr/bin/env bash
# Load test. Run run.sh first: it installs the plugin and makes the test page. Two parts:
#   1. The test page, compared with the same site while this plugin is off. All limits of the load test script count.
#   2. One measurement after every three page views, each for another page address: the public address a stranger can
#      hammer. The plugin takes 60 reports a minute from the whole site and refuses the rest with 429, so the load script
#      counts those as failed; of its results only PHP errors and memory count here. Instead: every page view must succeed,
#      a measurement gets 204 or 429 and nothing else, no more than the limit is stored, and the stored profile stays small.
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
for limit in 'PHP errors logged' 'extra memory growth'; do check "measurements: $limit" grep -q "^PASS $limit" "$work/measurements.log"; done
count() { jq -r --arg code "$1" '.status_codes[$code] // 0' <<<"$answers"; }
answers="$(vegeta attack -targets "$work/targets" -rate 40 -duration 30s -timeout 15s | vegeta report -type json)" # 900 views, 300 measurements
echo "answers of the long run: $(jq -c .status_codes <<<"$answers")"
check "measurements: every page view succeeds" [ "$(count 200)" = 900 ]
check "measurements: each one is stored or refused, no other answer" [ "$(($(count 204) + $(count 429)))" = 300 ]
# 30 seconds touch at most two of the plugin's minutes. Its counter is not atomic: a few reports more may pass.
check "measurements: the limit of 60 a minute holds" [ "$(count 204)" -le 132 ]
size="$(profile "$site" | wc -c)"
echo "stored profile: $size bytes"
check "measurements reached the plugin" [ "$size" -gt 100 ]
check "the stored profile stays small" [ "$size" -lt 262144 ]
finish "$site load"
