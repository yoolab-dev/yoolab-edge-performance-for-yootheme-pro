# shellcheck shell=bash disable=SC2034,SC2016
# Shared by run.sh, faults.sh and upgrade.sh. Start the lab first: tests/e2e/lab/setup.sh
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
root="$(cd "$here/../.." && pwd)"
lab=edgeperf-lab
# A name that starts with "wordpress" is a WordPress site, any other a Joomla site. The last two run the newest PHP.
declare -A base=([wordpress]=http://localhost:8780 [joomla]=http://localhost:8781 [joomla54]=http://localhost:8783
    [wordpress-php86]=http://localhost:8782 [joomla-php85]=http://localhost:8784)
declare -A database=([joomla]=joomla6 [joomla54]=joomla54 [joomla-php85]=joomla85)
failed=0
passed=0

compose() { "$here/lab/compose.sh" "$@"; }
wp() { wp_on "${site:-wordpress}" "$@"; } # on the site the script works on
wp_on() { docker exec -i "$lab-wp-cli${1#wordpress}-1" wp "${@:2}" 2>/dev/null; } # <site> <arguments>; wp-cli stays on: a new container per command takes a second
sql() { compose exec -T db mariadb -uroot -plab-local "${database[$1]}" -N -e "${2//#__/$(prefix "$1")}"; }
prefix() { compose exec -T "$1" php -r 'include "configuration.php"; echo (new JConfig)->dbprefix;'; }
check() { # <name> <command...>: one line per check
    local name="$1"
    shift
    if "$@"; then passed=$((passed + 1)); else echo "FAIL $name"; failed=1; fi
}
has() { [[ "$1" == *"$2"* ]]; }
lacks() { [[ "$1" != *"$2"* ]]; }
finish() { echo "$1: $passed passed, $([[ $failed == 0 ]] && echo "none failed" || echo "with failures")"; exit "$failed"; }

install_zip() { # <site> <zip on this machine>, through the CMS's own installer; $said is what the installer answered
    said=
    if [[ "$1" == wordpress* ]]; then
        compose cp "$2" "$1:/var/www/html/edgeperf-test.zip" >/dev/null 2>&1
        said="$(docker exec -i "$lab-wp-cli${1#wordpress}-1" wp plugin install /var/www/html/edgeperf-test.zip --force --activate 2>&1)"
        compose exec -T "$1" rm -f edgeperf-test.zip
    else
        compose cp "$2" "$1:/var/www/html/tmp/plugin.zip" >/dev/null 2>&1
        compose exec -T "$1" chown -R www-data: tmp
        said="$(compose exec -T -u www-data "$1" php cli/joomla.php extension:install --path=tmp/plugin.zip -n 2>&1)"
    fi
}
runs() { # <site>: the versions under test, for the record of a run
    if [[ "$1" == wordpress* ]]; then
        echo "$1: WordPress $(wp_on "$1" core version), YOOtheme Pro $(wp_on "$1" theme get yootheme --field=version), PHP $(compose exec -T "$1" php -r 'echo PHP_VERSION;')"
    else
        # shellcheck disable=SC2016 # PHP code
        compose exec -T "$1" php -r 'define("_JEXEC", 1); require "libraries/src/Version.php";
            echo $argv[1], ": Joomla ", (new Joomla\CMS\Version())->getShortVersion(), ", YOOtheme Pro ", simplexml_load_file("templates/yootheme/templateDetails.xml")->version, ", PHP ", PHP_VERSION, "\n";' "$1"
    fi
}

fixtures() { # <site>: writes the test page, prints its path
    local images=images/edgeperf-e2e
    [[ "$1" != wordpress* ]] || images=wp-content/uploads/edgeperf-e2e
    # shellcheck disable=SC2016 # PHP code
    compose exec -T "$1" php -r '
        is_dir($argv[1]) || mkdir($argv[1], 0755, true);
        foreach ([1 => 0x4f5bf0, 2 => 0x2f9e44, 3 => 0xe8590c] as $n => $color) {
            $i = imagecreatetruecolor(1600, 900); imagefill($i, 0, 0, $color);
            for ($x = 0; $x < 400; $x++) { imagefilledellipse($i, ($x * 397) % 1600, ($x * 211) % 900, 60, 60, ($x * 7919) % 0xffffff); }
            imagepng($i, "$argv[1]/s$n.png");
        }' "$images"
    compose exec -T "$1" chown -R www-data: "${images%/*}"
    if [[ "$1" == wordpress* ]]; then
        wp_on "$1" rewrite structure '/%postname%/' >/dev/null
        wp_on "$1" eval-file /e2e/wordpress-fixtures.php
    else
        compose exec -T "$1" mkdir -p /tmp/e2e
        compose cp "$here/." "$1:/tmp/e2e/" >/dev/null 2>&1
        compose exec -T -u www-data "$1" php /tmp/e2e/joomla-fixtures.php
    fi
}

forget() { # <site>: nothing learned, nothing saved
    if [[ "$1" == wordpress* ]]; then
        wp_on "$1" eval 'foreach (["edgeperf_profile", "edgeperf_settings", "edgeperf_purge_pending"] as $o) { delete_option($o); }'
    else
        sql "$1" "DELETE FROM #__edgeperf_store"
    fi
}
plugin() { # <site> <on|off>: from the next request on. What it learned stays.
    if [[ "$1" == wordpress* ]]; then
        wp_on "$1" plugin "$([[ $2 == on ]] && echo activate || echo deactivate)" edgeperf >/dev/null
    else
        sql "$1" "UPDATE #__extensions SET enabled = $([[ $2 == on ]] && echo 1 || echo 0) WHERE element = 'edgeperf' AND folder = 'system'"
        compose exec -T "$1" rm -rf cache/com_plugins cache/_system administrator/cache/com_plugins administrator/cache/_system
    fi
}
profile() { # <site>: what was learned, as JSON
    if [[ "$1" == wordpress* ]]; then wp_on "$1" option get edgeperf_profile --format=json; else sql "$1" "SELECT value FROM #__edgeperf_store WHERE name = 'profile'"; fi
}
token() { grep -oE 'name="[0-9a-f]{32}"' | head -1 | cut -d'"' -f2; } # Joomla's form token, from a page on stdin
sign_in() { # <site> <cookie file>, as the administrator
    local admin="${base[$1]}/administrator/index.php"
    if [[ "$1" == wordpress* ]]; then
        curl -s -o /dev/null -c "$2" -b 'wordpress_test_cookie=WP%20Cookie%20check' -d 'log=admin&pwd=yootheme-local-123&testcookie=1' "${base[$1]}/wp-login.php"
    else
        curl -s -L -o /dev/null -b "$2" -c "$2" --data-urlencode username=admin --data-urlencode passwd=yootheme-local-123 \
            -d option=com_login -d task=login -d "$(curl -s -c "$2" "$admin" | token)=1" "$admin"
    fi
}
log_mark() { # <site>: writes a line of its own into the site's log, and prints it
    local line="e2e-$EPOCHSECONDS-$RANDOM$RANDOM$RANDOM"
    # shellcheck disable=SC2016 # sh expands it
    docker exec "$lab-$1-1" sh -c 'echo "$1" >/proc/1/fd/2' sh "$line"
    echo "$line"
}
log_since() { # <site> <that line>: what the web server and PHP logged after it. Docker collects the output with a delay: a second line, written now, shows that nothing is missing
    local end from="${2#e2e-}" text
    end="$(log_mark "$1")"
    for _ in $(seq 200); do
        if text="$(docker logs --since "${from%%-*}" "$lab-$1-1" 2>&1 | awk -v from="$2" -v to="$end" \
            'index($0, to) { end = 1 } start && !end { print } index($0, from) { start = 1 } END { exit !(start && end) }')"; then
            echo "$text"
            return
        fi
        sleep 0.05
    done
    echo "FAIL $1: the log does not show the lines written into it" >&2
    return 1
}
silent() { # <site> <when> <a line of log_mark> [kinds]: since then PHP reported nothing about this plugin (its files, its name).
    # Counted: every kind, or only those named. What PHP says about other code is printed as a note. Only the sites on the
    # newest PHP report everything; the others keep their images' list, without notices and deprecations.
    local said ours kinds="${4:-Deprecated|Notice|Warning|Fatal error|Parse error|Recoverable fatal error}"
    said="$(log_since "$1" "$3" | { grep -oE 'PHP (Deprecated|Notice|Warning|Fatal error|Parse error|Recoverable fatal error):.*' || true; } | sed -E 's/, referer: .*//' | sort | uniq -c | sort -rn)"
    ours="$({ grep -i edgeperf || true; } <<<"$said" | { grep -E "PHP ($kinds):" || true; })"
    { grep -vi edgeperf || true; } <<<"$said" | sed -E "/^\$/d; s/^ *([0-9]+) /note $1 $2, PHP about other code, \\1 times: /"
    check "$1 $2: PHP reports nothing about the plugin" [ -z "$ours" ]
    [[ -z "$ours" ]] || sed -E 's/^ *([0-9]+) /    \1 times: /' <<<"$ours"
}
look_at_files() { # <site> <always|usual>: PHP looks at changed files every 2 s; a script that changes them all the time lets it look at every request.
    # Everything else runs with that default, as real sites do: it counts in the load test and in an update.
    # shellcheck disable=SC2016 # sh expands it
    docker exec "$lab-$1-1" sh -c '
        old="$(cat /proc/1/task/1/children)" ini=/usr/local/etc/php/conf.d/zz-e2e.ini
        if [ "$1" = always ]; then echo opcache.revalidate_freq=0 >"$ini"; else rm -f "$ini"; fi
        apache2ctl graceful 2>/dev/null
        for process in $old; do # done when the last process with the old setting is gone
            n=0
            while [ -d "/proc/$process" ] && [ "$n" -lt 200 ]; do n=$((n + 1)); sleep 0.05; done
        done' sh "$2"
}
side_by_side() { # <script> <sites...>: one job per site, each with its own container, database and browser; the output comes site by site
    local script="$1" out site status=0
    local -A jobs=()
    shift
    out="$(mktemp -d)"
    # Cut off: stops every process of each job, then waits until the site is cleaned up.
    trap 'kill -- "${jobs[@]/#/-}" 2>/dev/null; while kill -0 -- "${jobs[@]/#/-}" 2>/dev/null; do sleep 0.2; done; exit 1' INT TERM
    for site in "$@"; do
        setsid "$script" "$site" </dev/null >"$out/$site" 2>&1 &
        jobs[$site]=$!
    done
    for site in "$@"; do
        wait "${jobs[$site]}" || status=1
        cat "$out/$site"
    done
    rm -rf "${out:?}"
    return "$status"
}
