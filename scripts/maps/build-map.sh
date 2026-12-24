#!/usr/bin/env bash
# HOMI's basemap file (docs/infrastructure/cdn.md "Basemap file"): cuts Uzbekistan out of a dated public Protomaps build
# and checks the result. It uploads nothing.
#
#   scripts/maps/build-map.sh --date 20261224 --dry-run          # the size, without the tiles
#   scripts/maps/build-map.sh --date 20261224 --out ~/homi-maps  # writes uzbekistan-20261224.pmtiles
#
# The area, its size and the licence are explained in README.md beside this script. Protomaps keeps the builds of about
# one week and the last one of each version, so the date is an argument; a date it no longer has is answered with the
# newest ones. The file is never overwritten and never written inside the repository.
#
# The go-pmtiles CLI is downloaded once into a cache folder (HOMI_MAP_CACHE, else ~/.cache/homi-map) and its checksum is
# compared on every run. To update it, change the version and the four checksums below: the release page of
# github.com/protomaps/go-pmtiles shows them.
#
# Needs bash, curl, shasum or sha256sum, and the tar and gzip of macOS or Debian.
# Exit 0 done, 1 a check failed, 2 a wrong call.

set -euo pipefail

readonly BUILDS=https://build.protomaps.com
readonly BUILD_LIST=https://build-metadata.protomaps.dev/builds.json

readonly TOOL_VERSION=1.31.2
readonly TOOL_RELEASE="https://github.com/protomaps/go-pmtiles/releases/download/v$TOOL_VERSION"

# West, south, east, north. The country is 55.998…73.215 E, 37.182…45.591 N; the margin is about one degree.
readonly AREA=55.0,36.5,74.2,46.6
# The deepest zoom of the build, and what the app reads (PROTOMAPS_MAX_ZOOM, MAX_DATA_ZOOM).
readonly MAX_ZOOM=15
# The tile schema the styles of the app are written for (features/map/gl/style.ts, leaflet/basemapRules.ts).
readonly SCHEMA=4

# The z15 tiles of the city centres: an empty one means a wrong area.
readonly CITY_TILES="Tashkent:22689:12247 Samarkand:22478:12446 Nukus:21809:12107"

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)"

fail() { printf 'ERROR %s\n' "$1" >&2; exit 1; }
usage() {
    [ -z "${1:-}" ] || printf 'ERROR %s\n' "$1" >&2
    printf 'usage: build-map.sh --date YYYYMMDD (--dry-run | --out <folder>)\n' >&2
    exit 2
}

date='' out='' dry_run=0
while [ $# -gt 0 ]; do
    case "$1" in
        --date) [ $# -ge 2 ] || usage; date="$2"; shift 2 ;;
        --out) [ $# -ge 2 ] || usage; out="$2"; shift 2 ;;
        --dry-run) dry_run=1; shift ;;
        *) usage "unknown argument: $1" ;;
    esac
done
[[ "$date" =~ ^20[0-9]{6}$ ]] || usage 'the date of the build is missing or not YYYYMMDD'
[ "$dry_run" = 1 ] || [ -n "$out" ] || usage 'the output folder is missing'

if command -v sha256sum >/dev/null 2>&1; then
    sha256() { sha256sum "$1" | cut -d' ' -f1; }
elif command -v shasum >/dev/null 2>&1; then
    sha256() { shasum -a 256 "$1" | cut -d' ' -f1; }
else
    fail 'neither sha256sum nor shasum is installed'
fi

# The folder, created and resolved; one inside the repository is refused before it is made, whatever link leads there.
outside_repository() {
    local existing="$1"
    while [ ! -d "$existing" ]; do existing="$(dirname "$existing")"; done
    case "$(cd "$existing" && pwd -P)/" in
        "$root/"*) fail "$1 is inside the repository" ;;
    esac
    mkdir -p "$1"
    (cd "$1" && pwd -P)
}

# --- The tool ---------------------------------------------------------------------------------------------------------

case "$(uname -s)-$(uname -m)" in
    Darwin-arm64)
        archive="go-pmtiles-${TOOL_VERSION}_Darwin_arm64.zip"
        checksum=40528f7f616fcbf91207cd48c8fc023d213f6d86c0cbf1f748732803d1880f3d ;;
    Darwin-x86_64)
        archive="go-pmtiles-${TOOL_VERSION}_Darwin_x86_64.zip"
        checksum=1f0dc02eee6c58312dd6c509faee1b5c32f0596568af1bf51f1b034e7a88a65b ;;
    Linux-aarch64 | Linux-arm64)
        archive="go-pmtiles_${TOOL_VERSION}_Linux_arm64.tar.gz"
        checksum=f8bd47e7ea866863489cad588fbaf2f31f42e5821f7a03f009b3769f05801cb1 ;;
    Linux-x86_64)
        archive="go-pmtiles_${TOOL_VERSION}_Linux_x86_64.tar.gz"
        checksum=3ed7dbf4ec2e6dfe5e25b6f70d1ffc932729f93c86db353bf514dd71010a312f ;;
    *) fail "no go-pmtiles is pinned for $(uname -s) $(uname -m)" ;;
esac

if [ "$dry_run" = 0 ]; then
    out="$(outside_repository "$out")"
    file="$out/uzbekistan-$date.pmtiles"
    [ ! -e "$file" ] || fail "$file exists; a dated file never changes"
fi
cache="$(outside_repository "${HOMI_MAP_CACHE:-${XDG_CACHE_HOME:-$HOME/.cache}/homi-map}")"
work="$(mktemp -d "${TMPDIR:-/tmp}/homi-map.XXXXXX")"
part=''
trap 'rm -rf "$work"; [ -z "$part" ] || rm -f "$part"' EXIT

if [ ! -f "$cache/$archive" ]; then
    curl -fsSL --proto '=https' --retry 3 -o "$work/$archive" "$TOOL_RELEASE/$archive" || fail "cannot download $archive"
    mv "$work/$archive" "$cache/$archive"
fi
if [ "$(sha256 "$cache/$archive")" != "$checksum" ]; then
    rm -f "$cache/$archive"
    fail "$archive does not have the pinned checksum; the cached copy is removed"
fi
# The binary comes out of the checked archive on every run. The tar of macOS reads a zip; another tar may not.
case "$archive" in
    *.zip) /usr/bin/tar -xf "$cache/$archive" -C "$work" pmtiles ;;
    *) tar -xzf "$cache/$archive" -C "$work" pmtiles ;;
esac
pmtiles="$work/pmtiles"

# --- The build --------------------------------------------------------------------------------------------------------

builds="$(curl -fsSL --proto '=https' --retry 3 "$BUILD_LIST")" || fail 'cannot read the list of builds'
if ! grep -q "\"$date\.pmtiles\"" <<<"$builds"; then
    printf 'The newest builds:\n' >&2
    grep -o '"20[0-9]\{6\}\.pmtiles"' <<<"$builds" | tr -dc '0-9\n' | sort | tail -7 >&2
    fail "Protomaps has no build of $date"
fi
source="$BUILDS/$date.pmtiles"

# `key value` of `pmtiles show`.
shown() { sed -n "s/^$1:\{0,1\} //p" "$work/show.txt"; }
"$pmtiles" show "$source" >"$work/show.txt"
version="$(shown version)"
[ "${version%%.*}" = "$SCHEMA" ] || fail "the build has tile schema ${version:-?}, the app reads version $SCHEMA"

printf 'build    %s, schema %s\narea     %s, zoom 0-%s\n' "$source" "$version" "$AREA" "$MAX_ZOOM"
extract=(extract "$source")
limits=("--bbox=$AREA" "--maxzoom=$MAX_ZOOM")
if [ "$dry_run" = 1 ]; then
    "$pmtiles" "${extract[@]}" "$work/dry-run.pmtiles" "${limits[@]}" --dry-run
    exit 0
fi

part="$file.part"
"$pmtiles" "${extract[@]}" "$part" "${limits[@]}"

# --- The checks -------------------------------------------------------------------------------------------------------

"$pmtiles" verify "$part"
"$pmtiles" show "$part" >"$work/show.txt"

expect() { [ "$(shown "$1")" = "$2" ] || fail "$1 is \"$(shown "$1")\", not \"$2\""; }
expect 'tile type' mvt
expect 'tile compression' gzip
expect 'min zoom' 0
expect 'max zoom' "$MAX_ZOOM"
expect version "$version"
IFS=, read -r west south east north <<<"$AREA"
expect bounds "$(LC_ALL=C printf '(long: %.6f, lat: %.6f) (long: %.6f, lat: %.6f)' "$west" "$south" "$east" "$north")"

for city in $CITY_TILES; do
    IFS=: read -r name x y <<<"$city"
    "$pmtiles" tile "$part" "$MAX_ZOOM" "$x" "$y" >"$work/tile"
    bytes="$(wc -c <"$work/tile" | tr -d ' ')"
    [ "$bytes" -gt 1000 ] && gzip -t <"$work/tile" || fail "the tile of $name ($MAX_ZOOM/$x/$y) is empty or damaged"
    printf 'tile     %s %s/%s/%s, %s bytes\n' "$name" "$MAX_ZOOM" "$x" "$y" "$bytes"
done

mv "$part" "$file"
part=''
printf 'file     %s\nsize     %s bytes\nsha256   %s\nbounds   %s\nzooms    %s-%s\ntiles    %s, %s\ndata     OpenStreetMap of %s\n' \
    "$file" "$(wc -c <"$file" | tr -d ' ')" "$(sha256 "$file")" "$(shown bounds)" "$(shown 'min zoom')" "$(shown 'max zoom')" \
    "$(shown 'tile type')" "$(shown 'tile compression')" "$(shown 'planetiler:osm:osmosisreplicationtime')"
