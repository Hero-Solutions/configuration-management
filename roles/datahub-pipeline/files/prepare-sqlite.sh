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

# Both ImageHub and Catmandu can legitimately export an empty data table.
valid_store() {
    local check
    [[ -f "$1" && -r "$1" ]] || return 1
    check=$(sqlite3 -batch -bail -init /dev/null -cmd '.timeout 5000' -readonly "$1" \
        'SELECT id, data FROM data LIMIT 0; PRAGMA quick_check;') || return 1
    [[ "$check" == ok ]]
}

target=/tmp/$name
tmp=$(mktemp /tmp/.datahub-sqlite-XXXXXXXX)
trap 'rm -f -- "$tmp"' EXIT
trap 'exit 1' HUP INT TERM

case "$src" in
    https://*)
        curl -q --fail --silent --show-error --location --proto '=https' \
            --connect-timeout 15 --max-time 300 --output "$tmp" "$src"
        ;;
    /*.sqlite)
        # The harvest must run before ImageHub can rebuild its own exports.
        if [[ ${3:-} == --initial ]] && ! valid_store "$src"; then
            if [[ -O "$target" && ! -L "$target" ]] && valid_store "$target"; then
                echo "Warning: $src unavailable. Keeping $target until ImageHub runs." >&2
                exit 0
            fi
            echo "Warning: $src unavailable. Starting with an empty $target until ImageHub runs." >&2
            sqlite3 -batch -bail -init /dev/null "$tmp" \
                'CREATE TABLE data(data BLOB, id TEXT UNIQUE NOT NULL);'
        else
            sqlite3 -batch -bail -init /dev/null -cmd '.timeout 5000' -readonly "$src" ".backup '$tmp'"
        fi
        ;;
    /*.csv)
        catmandu import CSV to DBI --data_source "dbi:SQLite:$tmp" < "$src"
        ;;
    *)
        echo "Expected an absolute SQLite or CSV path, or an HTTPS URL for $name." >&2
        exit 2
        ;;
esac

if ! valid_store "$tmp"; then
    echo "SQLite check failed for $name." >&2
    exit 1
fi
mv -fT -- "$tmp" "$target"
