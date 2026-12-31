#!/usr/bin/env bash
# Mutation testing of the core and the update notice: do the unit tests notice when the code is wrong?
#
# Pest changes one detail of the code in `paths` at a time (a "mutant": `>` becomes `>=`, a call is removed, a
# `return` comes too early) and runs the tests that execute that line. A mutant no test notices is a wrong answer
# the suite would let through. The score is the share of mutants that were noticed; code no test runs counts
# against it. Below `min` the run fails.
#
# It needs a coverage driver. Where PHP has pcov (CI, or inside the container) Pest runs here; anywhere else the
# script starts itself again in the PHP 8.4 container of the Dockerfile beside it, built on first use, on a copy of
# the repo (see below).
#
# Usage: tests/mutation/run.sh [pest options]
#   --id=<id>   only the mutant with that id (printed with every survivor)
#   --path=<file or folder>   only that code, e.g. while writing the test for one class (add --min=0)
#   --profile   the ten slowest mutants
#   --min=0     look at the result without failing
# CPUs: the container gets the CPUs this script may use, so `taskset -c 0-7 tests/mutation/run.sh` keeps it on 8.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$root"

# What the unit tests cover: the core (no CMS calls) and the update notice. The adapters are tested in browsers.
# A path listed here must also be in <source> of phpunit.xml, or every mutant in it counts as not covered.
paths=modules/edgeperf/src,modules/edgeperf-wordpress/src/Updates.php

# The lowest score a run may have, in percent. It only moves up: raise it when the score rises.
min=73

if php -r 'exit(extension_loaded("pcov") ? 0 : 1);' 2>/dev/null; then
    # Never add --processes: Pest passes it on to the run of every mutant, PHPUnit refuses the unknown option, and
    # a run that fails counts as a mutant noticed. The score is then 100% of the covered code, and means nothing.
    # --parallel alone uses the CPUs this process may use.
    exec vendor/bin/pest --testsuite=Unit --mutate --parallel --path="$paths" --min="$min" "$@"
fi

command -v docker >/dev/null || { echo "mutation: this PHP has no pcov, and there is no docker to run one that has" >&2; exit 2; }
dockerfile="$root/tests/mutation/Dockerfile"
# Named after the Dockerfile's content: a changed file builds a new image, and repos with the same file share one.
image="yoolab-pcov:$(sha256sum "$dockerfile" | cut -c1-12)"
if ! docker image inspect "$image" >/dev/null 2>&1; then
    docker build --tag "$image" - <"$dockerfile" >&2
fi
cpus="$(taskset -cp $$ | sed 's/.*: *//')"
tty=()
[[ -t 1 ]] && tty=(--tty)
# A mutant is this plugin's code with a fault put in: a path loses its folder, a delete loses its condition. So
# the container gets the repo read-only and works on a copy in memory, without network or privileges. Nothing a
# mutant writes or deletes reaches this machine, and nothing is left behind in vendor/.
exec docker run --rm --init "${tty[@]}" --network none --read-only --cap-drop ALL --security-opt no-new-privileges \
    --cpuset-cpus "$cpus" --user "$(id -u):$(id -g)" --env HOME=/tmp --tmpfs /tmp \
    --tmpfs "/app:exec,uid=$(id -u),gid=$(id -g),mode=0755" \
    --volume "$root:/src:ro" --workdir /app "$image" bash -euo pipefail -c '
        tar -C /src --exclude=./.git --exclude=./node_modules --exclude=./dist -cf - . | tar -xf -
        exec tests/mutation/run.sh "$@"' mutation "$@"
