#!/usr/bin/env bash
# Browser suite on the lab's sites, from freshly built zips (on Joomla once more under a Content-Security-Policy that
# lets only scripts and styles with its nonce run), then the faults (faults.sh): they need no browser, so they run in Chrome's
# run only. PHP must report nothing about the plugin meanwhile; on the two sites with the newest PHP that includes
# deprecations and notices. One run at a time: it resets what the sites have learned.
#
# Usage: [BROWSER=chrome|firefox|webkit] tests/e2e/run.sh [all|"<site> <site>..."]   (several sites: at the same time)
#   Sites: wordpress joomla joomla54 wordpress-php86 joomla-php85 (all: these five; they cost under a second more than three)
# PLAYWRIGHT_CLI must drive that browser; for Firefox and WebKit "gate.sh record" sets it.
# VERSION=0.3.0 tests the zips of that version already in dist/ instead of building 0.0.0-dev.
set -euo pipefail
# shellcheck source=tests/e2e/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
sites="${1:-all}"
[[ "$sites" != all ]] || sites="wordpress joomla joomla54 wordpress-php86 joomla-php85"
version="${VERSION:-0.0.0-dev}"
browser="${BROWSER:-chrome}"
cli="${PLAYWRIGHT_CLI:-$HOME/.claude/node_modules/.bin/playwright-cli}"
if [[ "$browser" != chrome && -z "${PLAYWRIGHT_CLI:-}" ]]; then
    echo "run: BROWSER=$browser needs PLAYWRIGHT_CLI, or this would test Chrome again" >&2
    exit 2
fi
[[ -n "${VERSION:-}" ]] || "$root/bin/build.sh" all "$version" >/dev/null
if [[ "$sites" == *" "* ]]; then
    # shellcheck disable=SC2086 # one word per site
    VERSION="$version" side_by_side "$here/run.sh" $sites
    exit
fi
site="$sites"
session="edgeperf-$$"
work="$(mktemp -d)"
mkdir "$work/.playwright" # own playwright-cli workspace: other projects' browsers are not touched
# shellcheck disable=SC2329 # called by the trap
cleanup() { (cd "$work" && "$cli" -s="$session" close >/dev/null 2>&1) || true; rm -rf "${work:?}"; }
trap cleanup EXIT
policy() { # <joomla site> <1|0>: System - HTTP Headers
    local params='{}'
    [[ "$2" == 0 ]] || params='{"contentsecuritypolicy":1,"contentsecuritypolicy_client":"site","contentsecuritypolicy_report_only":0,"nonce_enabled":1,"contentsecuritypolicy_values":{"a":{"directive":"script-src","value":"'"''self''"'","client":"site"},"b":{"directive":"style-src","value":"'"''self''"'","client":"site"},"c":{"directive":"style-src-attr","value":"'"''unsafe-inline''"'","client":"site"}}}'
    sql "$1" "UPDATE #__extensions SET params = '$params' WHERE element = 'httpheaders' AND folder = 'system'"
}
browse() { # <site> <label>: page.e2e.js, nothing learned before
    local code json
    forget "$1"
    code="$(cat "$here/page.e2e.js")"
    code="${code//SITE/$2}"
    code="${code//WANTED/$browser}"
    code="${code/\'URL\'/\'"${base[$1]}$path"\'}"
    (cd "$work" && taskset -c 0-7 "$cli" -s="$session" run-code "$code") >"$work/out.txt" 2>&1 || true
    if ! json="$(grep -m1 -E '^"\[' "$work/out.txt" | jq -r fromjson)" || [[ -z "$json" ]]; then
        echo "FAIL $2: no result"
        head -c 1500 "$work/out.txt"
        failed=1
        return
    fi
    jq -r '.[] | select(.pass | not) | "FAIL \(.name) \(.detail)"' <<<"$json"
    echo "$browser $2: $(jq '[.[] | select(.pass)] | length' <<<"$json") of $(jq length <<<"$json")"
    [[ "$(jq 'all(.pass)' <<<"$json")" == true ]] || failed=1
    passed=$((passed + $(jq '[.[] | select(.pass)] | length' <<<"$json")))
}

(cd "$work" && "$cli" -s="$session" open about:blank >/dev/null)
runs "$site"
since="$(log_mark "$site")"
install_zip "$site" "$root/dist/edgeperf-$([[ $site == wordpress* ]] && echo wordpress || echo joomla)-$version.zip"
path="$(fixtures "$site" | tail -1)"
browse "$site" "$site"
fonts="$(profile "$site" | jq -r '.fonts | keys | join(" ")')"
check "$site learned the fonts within limits, without the odd one ($fonts)" [ -n "$fonts" -a "${fonts/Odd font/}" = "$fonts" ]
if [[ "$site" != wordpress* ]]; then
    policy "$site" 1
    check "$site sends the policy" has "$(curl -sI "${base[$site]}$path" | tr '[:upper:]' '[:lower:]')" "content-security-policy: script-src 'nonce-"
    browse "$site" "$site under a policy"
    policy "$site" 0
fi
silent "$site" "in the browser" "$since"
if [[ "$browser" == chrome ]]; then "$here/faults.sh" "$site" "$path" || failed=1; fi
finish "$site"
