#!/usr/bin/env bash
# Builds installable packages into dist/: edgeperf-wordpress-<version>.zip and
# edgeperf-joomla-<version>.zip. Replaces the Starter Plugin's Taskfile (no go-task needed).
#
# Next to them, what a release needs (attach every file):
#   edgeperf-wordpress-update.json, edgeperf-joomla-update.xml   what installed sites ask for a new version
#   edgeperf-<cms>-<version>.cdx.json                            SBOM: the list of what is inside (CycloneDX)
#   SHA256SUMS
#
# Usage: bin/build.sh [wordpress|joomla|all|wordpress-org] [version]   (default: all, 0.0.0-dev)
#   wordpress-org: the WordPress package without the update checker, which WordPress.org forbids.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
target="${1:-all}"
version="${2:-0.0.0-dev}"
# zip stores local time: pin the zone so every machine writes the same bytes.
export TZ=UTC
# File times come from the last commit (SOURCE_DATE_EPOCH convention): the same commit gives the
# same bytes, and each release gets new times, so PHP's opcache (which compares mtimes) never keeps
# running the previous version after an update. A tree with uncommitted changes uses "now".
if epoch="$(git -C "$root" log -1 --format=%ct 2>/dev/null)" && [[ -z "$(git -C "$root" status --porcelain 2>/dev/null)" ]]; then
    :
else
    epoch="$(date -u +%s)"
fi
epoch="${SOURCE_DATE_EPOCH:-$epoch}"
date="$(date -u -d "@$epoch" +%Y-%m-%d)"
dist="${DIST:-$root/dist}"
repo="https://github.com/yoolab-dev/yoolab-edge-performance-for-yootheme-pro"
wp_tested="7.2" # newest WordPress the release was tested on
severity=0      # of the vulnerability this version fixes: 0 none, 1 low, 2 medium, 3 high, 4 critical (Joomla's <security>)

if [[ ! "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]]; then
    echo "build: invalid version '$version'" >&2
    exit 2
fi

header() { sed -n "s/^ \* $1: *//p" "$root/build/wordpress/edgeperf.php"; } # a WordPress plugin header

# The WordPress update file (read by Updates.php). Attach it to the GitHub release, so
# ".../releases/latest/download/<file>" always names the newest.
update_json() {
    jq -n --arg version "$version" --arg sha256 "$(sha256sum "$dist/edgeperf-wordpress-$version.zip" | cut -d' ' -f1)" \
        --arg requires "$(header 'Requires at least')" --arg php "$(header 'Requires PHP')" --arg tested "$wp_tested" \
        '{version: $version, sha256: $sha256, requires: $requires, requires_php: $php, tested: $tested}' \
        >"$dist/edgeperf-wordpress-update.json"
    echo "build: $dist/edgeperf-wordpress-update.json"
}

# The Joomla update file (manifest <updateservers>), attached to the release in the same way. The last security release
# (bin/last-security-release.xml, if there was one with an update file) stays listed after this one: Joomla then marks the
# update as a security fix for sites that skipped it, and still offers it to a site whose PHP is too old for this one.
# <targetplatform> is a pattern for the start of the site's version: it names the lines Joomla still maintains, 5.4 and 6
# from 6.2 on, and no other. The exact patch of each line is the installer's check (build/joomla/script.php).
update_xml() {
    local zip="edgeperf-joomla-$version.zip"
    cat >"$dist/edgeperf-joomla-update.xml" <<XML
<?xml version="1.0" encoding="utf-8"?>
<updates>
    <update>
        <name>System - Yoolab Edge Performance for YOOtheme Pro</name>
        <description>Yoolab Edge Performance for YOOtheme Pro $version</description>
        <element>edgeperf</element>
        <type>plugin</type>
        <folder>system</folder>
        <client>site</client>
        <version>$version</version>
        <infourl title="Release notes">$repo/releases/tag/v$version</infourl>
        <downloads>
            <downloadurl type="full" format="zip">$repo/releases/download/v$version/$zip</downloadurl>
        </downloads>
        <sha512>$(sha512sum "$dist/$zip" | cut -d' ' -f1)</sha512>
        <targetplatform name="joomla" version="(5\.4|6\.[2-9])\."/>
        <php_minimum>$(header 'Requires PHP')</php_minimum>
        <security>$severity</security>
    </update>
$(cat "$root/bin/last-security-release.xml" 2>/dev/null || true)
</updates>
XML
    echo "build: $dist/edgeperf-joomla-update.xml"
}

# sbom <cms>: the runtime packages of composer.lock (none today: vendor/ is only Composer's autoloader).
sbom() {
    local zip="edgeperf-$1-$version.zip"
    jq --arg name "yoolab-edge-performance-for-yootheme-pro-$1" --arg version "$version" --arg repo "$repo" \
        --arg sha256 "$(sha256sum "$dist/$zip" | cut -d' ' -f1)" --arg time "$(date -u -d "@$epoch" +%FT%TZ)" '
        [.packages[] | {type: "library", "bom-ref": "pkg:composer/\(.name)@\(.version)", name, version,
            purl: "pkg:composer/\(.name)@\(.version)", licenses: [(.license // [])[] | {license: {name: .}}]}] as $libraries
        | {bomFormat: "CycloneDX", specVersion: "1.6", version: 1,
            metadata: {timestamp: $time, component: {type: "application", "bom-ref": "plugin", name: $name, version: $version,
                licenses: [{license: {id: "MIT"}}], hashes: [{alg: "SHA-256", content: $sha256}],
                externalReferences: [{type: "vcs", url: $repo}]}},
            components: $libraries,
            dependencies: [{ref: "plugin", dependsOn: [$libraries[]["bom-ref"]]}]}' \
        "$root/composer.lock" >"$dist/edgeperf-$1-$version.cdx.json"
    echo "build: $dist/edgeperf-$1-$version.cdx.json"
}

# stage <package> <module-glob...>: copies the plugin files and installs the runtime autoloader.
stage() {
    local package="$1"
    local cms="${package%-org}"
    shift
    local dir="$dist/$package/edgeperf"

    rm -rf "$dir"
    mkdir -p "$dir/modules"
    for module in "$@"; do
        cp -R "$root/modules/$module" "$dir/modules/"
    done
    cp "$root/composer.json" "$root/composer.lock" "$root/LICENSE" "$root/NOTICE" "$dir/"
    # Entry files (may include folders, e.g. Joomla's services/ and src/), with placeholders filled.
    cp -R "$root/build/$cms/." "$dir/"
    while IFS= read -r -d '' file; do
        sed -i -e "s/{{VERSION}}/$version/g" -e "s/{{DATE}}/$date/g" "$file"
    done < <(grep -rlZ '{{VERSION}}\|{{DATE}}' "$dir" --include='*.php' --include='*.xml' || true)

    if [[ "$package" == wordpress-org ]]; then
        rm "$dir/modules/edgeperf-wordpress/src/Updates.php"
        sed -i '/^ \* Update URI:/d' "$dir/edgeperf.php"
    fi

    # No runtime dependencies: this only writes vendor/autoload.php for the plugin's classes.
    (cd "$dir" && taskset -c 0-7 composer install --no-dev --no-plugins --no-scripts \
        --optimize-autoloader --classmap-authoritative --no-interaction --quiet)
    rm "$dir/composer.json" "$dir/composer.lock"

    # Same order, same times, no extra attributes (-X): byte-identical zips from the same commit.
    find "$dir" -exec touch -h -d "@$epoch" {} +
    (cd "$dist/$package" && rm -f "$dist/edgeperf-$package-$version.zip" \
        && find edgeperf -print | LC_ALL=C sort | zip -qX "$dist/edgeperf-$package-$version.zip" -@)
    echo "build: $dist/edgeperf-$package-$version.zip"
}

# One command per line: joined with &&, bash ignores "set -e" inside them and a failed step goes unnoticed.
wordpress() {
    stage wordpress edgeperf edgeperf-wordpress
    update_json
    sbom wordpress
}
joomla() {
    stage joomla edgeperf edgeperf-joomla
    update_xml
    sbom joomla
}

case "$target" in
    wordpress | joomla) "$target" ;;
    all)
        wordpress
        joomla
        ;;
    wordpress-org) # for their form, never for a GitHub release: no checksums, no feed
        stage wordpress-org edgeperf edgeperf-wordpress
        exit 0
        ;;
    *)
        echo "build: unknown target '$target' (wordpress|joomla|all|wordpress-org)" >&2
        exit 2
        ;;
esac

# Checksums of this version's packages, for whoever downloads them.
files=()
for cms in wordpress joomla; do
    [[ "$target" != all && "$target" != "$cms" ]] || files+=("edgeperf-$cms-$version.zip" "edgeperf-$cms-$version.cdx.json")
done
(cd "$dist" && sha256sum "${files[@]}" >SHA256SUMS)
echo "build: $dist/SHA256SUMS"
