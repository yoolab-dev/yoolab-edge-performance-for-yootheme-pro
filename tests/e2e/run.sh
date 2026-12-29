#!/usr/bin/env bash
# Browser suite on the lab's sites, from freshly built zips, then the faults (faults.sh).
# One run at a time: it resets what the sites have learned.
#
# Usage: [BROWSER=chrome|firefox|webkit] tests/e2e/run.sh [wordpress|joomla|joomla54|all]
# PLAYWRIGHT_CLI must drive that browser; for Firefox and WebKit "gate.sh record" sets it.
# VERSION=0.2.0 tests the zips of that version already in dist/ instead of building 0.0.0-dev.
set -euo pipefail
# shellcheck source=tests/e2e/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
sites="${1:-all}"
[[ "$sites" != all ]] || sites="wordpress joomla joomla54"
version="${VERSION:-0.0.0-dev}"
browser="${BROWSER:-chrome}"
cli="${PLAYWRIGHT_CLI:-$HOME/.claude/node_modules/.bin/playwright-cli}"
if [[ "$browser" != chrome && -z "${PLAYWRIGHT_CLI:-}" ]]; then
    echo "run: BROWSER=$browser needs PLAYWRIGHT_CLI, or this would test Chrome again" >&2
    exit 2
fi
session="edgeperf-$$"
work="$(mktemp -d)"
mkdir "$work/.playwright" # own playwright-cli workspace: other projects' browsers are not touched
# shellcheck disable=SC2329 # called by the trap
cleanup() { (cd "$work" && "$cli" -s="$session" close >/dev/null 2>&1) || true; rm -rf "${work:?}"; }
trap cleanup EXIT

[[ -n "${VERSION:-}" ]] || "$root/bin/build.sh" all "$version" >/dev/null
(cd "$work" && "$cli" -s="$session" open about:blank >/dev/null)
for site in $sites; do
    install_zip "$site" "$root/dist/edgeperf-$([[ $site == wordpress ]] && echo wordpress || echo joomla)-$version.zip"
    path="$(fixtures "$site" | tail -1)"
    forget "$site"
    code="$(cat "$here/page.e2e.js")"
    code="${code//SITE/$site}"
    code="${code//WANTED/$browser}"
    code="${code/\'URL\'/\'"${base[$site]}$path"\'}"
    (cd "$work" && taskset -c 0-7 "$cli" -s="$session" run-code "$code") >"$work/out.txt" 2>&1 || true
    if ! json="$(grep -m1 -E '^"\[' "$work/out.txt" | jq -r fromjson)" || [[ -z "$json" ]]; then
        echo "FAIL $site: no result"
        head -c 1500 "$work/out.txt"
        failed=1
        continue
    fi
    jq -r '.[] | select(.pass | not) | "FAIL \(.name) \(.detail)"' <<<"$json"
    echo "$browser $site: $(jq '[.[] | select(.pass)] | length' <<<"$json") of $(jq length <<<"$json")"
    [[ "$(jq 'all(.pass)' <<<"$json")" == true ]] || failed=1
    passed=$((passed + $(jq '[.[] | select(.pass)] | length' <<<"$json")))
    "$here/faults.sh" "$site" "$path" || failed=1
done
finish
