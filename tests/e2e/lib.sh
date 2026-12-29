# shellcheck shell=bash disable=SC2034,SC2016
# Shared by run.sh, faults.sh and upgrade.sh. Start the lab first: tests/e2e/lab/setup.sh
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
root="$(cd "$here/../.." && pwd)"
declare -A base=([wordpress]=http://localhost:8780 [joomla]=http://localhost:8781 [joomla54]=http://localhost:8783)
declare -A database=([joomla]=joomla6 [joomla54]=joomla54)
failed=0
passed=0

compose() { "$here/lab/compose.sh" "$@"; }
wp() { compose run --rm -T wp-cli wp "$@" 2>/dev/null; }
sql() { compose exec -T db mariadb -uroot -plab-local "${database[$1]}" -N -e "${2//#__/$(prefix "$1")}"; }
prefix() { compose exec -T "$1" php -r 'include "configuration.php"; echo (new JConfig)->dbprefix;'; }
check() { # <name> <command...>: one line per check
    local name="$1"
    shift
    if "$@"; then passed=$((passed + 1)); else echo "FAIL $name"; failed=1; fi
}
has() { [[ "$1" == *"$2"* ]]; }
lacks() { [[ "$1" != *"$2"* ]]; }
finish() { echo "checks: $passed passed, $([[ $failed == 0 ]] && echo "none failed" || echo "with failures")"; exit "$failed"; }

install_zip() { # <site> <zip on this machine>, through the CMS's own installer
    if [[ "$1" == wordpress ]]; then
        compose cp "$2" wordpress:/var/www/html/edgeperf-test.zip >/dev/null 2>&1
        wp plugin install /var/www/html/edgeperf-test.zip --force --activate >/dev/null
        compose exec -T wordpress rm -f edgeperf-test.zip
    else
        compose cp "$2" "$1:/var/www/html/tmp/plugin.zip" >/dev/null 2>&1
        compose exec -T "$1" chown -R www-data: tmp
        compose exec -T -u www-data "$1" php cli/joomla.php extension:install --path=tmp/plugin.zip -n >/dev/null
    fi
}

fixtures() { # <site>: writes the test page, prints its path
    local images=images/edgeperf-e2e
    [[ "$1" != wordpress ]] || images=wp-content/uploads/edgeperf-e2e
    # shellcheck disable=SC2016 # PHP code
    compose exec -T "$1" php -r '
        is_dir($argv[1]) || mkdir($argv[1], 0755, true);
        foreach ([1 => 0x4f5bf0, 2 => 0x2f9e44, 3 => 0xe8590c] as $n => $color) {
            $i = imagecreatetruecolor(1600, 900); imagefill($i, 0, 0, $color);
            for ($x = 0; $x < 400; $x++) { imagefilledellipse($i, ($x * 397) % 1600, ($x * 211) % 900, 60, 60, ($x * 7919) % 0xffffff); }
            imagepng($i, "$argv[1]/s$n.png");
        }' "$images"
    compose exec -T "$1" chown -R www-data: "${images%/*}"
    if [[ "$1" == wordpress ]]; then
        wp rewrite structure '/%postname%/' >/dev/null
        wp eval-file /e2e/wordpress-fixtures.php
    else
        compose exec -T "$1" mkdir -p /tmp/e2e
        compose cp "$here/." "$1:/tmp/e2e/" >/dev/null 2>&1
        compose exec -T -u www-data "$1" php /tmp/e2e/joomla-fixtures.php
    fi
}

forget() { # <site>: nothing learned, nothing saved
    if [[ "$1" == wordpress ]]; then
        wp eval 'foreach (["edgeperf_profile", "edgeperf_settings", "edgeperf_purge_pending"] as $o) { delete_option($o); }'
    else
        sql "$1" "DELETE FROM #__edgeperf_store"
    fi
}
profile() { # <site>: what was learned, as JSON
    if [[ "$1" == wordpress ]]; then wp option get edgeperf_profile --format=json; else sql "$1" "SELECT value FROM #__edgeperf_store WHERE name = 'profile'"; fi
}
log_since() { compose logs --since "$2" "$1" 2>&1; } # <site> <time>: the web server's and PHP's log
now() { date -u +%FT%TZ; }
