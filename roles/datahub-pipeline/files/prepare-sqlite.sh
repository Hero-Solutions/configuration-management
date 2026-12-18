#!/bin/bash
# Publish only complete Catmandu stores. The existing file stays in place on failure.
set -euo pipefail

src=${1:-}
name=${2:-}
if [[ ! "$name" =~ ^import\.[a-zA-Z0-9_.-]+\.sqlite$ || -z "$src" ]] ||
   (( $# > 3 )) || [[ $# == 3 && ${3:-} != --initial ]]; then
    echo "Usage: prepare-sqlite.sh SOURCE import.NAME.sqlite [--initial]" >&2
    exit 2
fi

target=/tmp/$name
# ImageHub only produces its first export after the first harvest.
if [[ ${3:-} == --initial && "$src" == /*.sqlite && ! -e "$src" && ! -e "$target" ]]; then
    echo "Waiting for the first ImageHub export of $name."
    exit 0
fi

tmp=$(mktemp /tmp/.datahub-sqlite-XXXXXXXX)
trap 'rm -f -- "$tmp"' EXIT
trap 'exit 1' HUP INT TERM

case "$src" in
    https://*)
        curl -q --fail --silent --show-error --location --proto '=https' \
            --connect-timeout 15 --max-time 300 --output "$tmp" "$src"
        ;;
    /*.sqlite)
        sqlite3 -batch -bail -init /dev/null -readonly "$src" ".backup '$tmp'"
        ;;
    /*.csv)
        catmandu import CSV to DBI --data_source "dbi:SQLite:$tmp" < "$src"
        ;;
    *)
        echo "Expected an absolute SQLite or CSV path, or an HTTPS URL for $name." >&2
        exit 2
        ;;
esac

# Check the schema, not the row count. An empty set can be legitimate.
check=$(sqlite3 -batch -bail -init /dev/null -readonly "$tmp" \
    'SELECT id, data FROM data LIMIT 0; PRAGMA quick_check;')
if [[ "$check" != ok ]]; then
    echo "SQLite check failed for $name." >&2
    exit 1
fi
mv -fT -- "$tmp" "$target"
