#!/bin/bash
{% set ini = datahub_pipeline.ini_configs %}

pipeline={{ datahub_pipeline.dir | quote }}
imagehub_public={{ (imagehub.dir ~ '/public') | quote }}
cache_dir=/tmp
log_dir=/var/log/datahub
export PERL5LIB={{ (application_user_homedir ~ '/perl5/lib/perl5') | quote }}
export PATH={{ (application_user_homedir ~ '/perl5/bin') | quote }}:"$PATH"

# Vervang de vorige kopie alleen als het kopiëren lukt.
copy_export() (
    source_file="$imagehub_public/$1"
    target="$cache_dir/$2"
    copy=$(mktemp "$cache_dir/.kmska-XXXXXXXX") || return 1
    trap 'rm -f -- "$copy"' EXIT
    sqlite3 -batch -init /dev/null -readonly "$source_file" ".backup '$copy'" || return 1

    # Zelfde lees- en schrijfrechten als bij een gewone kopie door de cron-gebruiker.
    source_mode=$(stat -Lc '%a' -- "$source_file") || return 1
    mask=$(umask)
    printf -v mode '%o' "$(( 8#$source_mode & 0666 & ~mask ))"
    chmod "$mode" "$copy" || return 1
    mv -fT -- "$copy" "$target" || return 1
    echo "Nieuwe export uit $source_file overgenomen."
)

copy_exports() {
    local suffix=$1 failed=0
    copy_export import.iiif_manifests.sqlite import.iiif_manifests.sqlite > "$log_dir/manifest$suffix.log" 2>&1 || failed=1
    copy_export new_import.transcriptions.sqlite import.transcriptions.sqlite > "$log_dir/transcriptions$suffix.log" 2>&1 || failed=1
    return "$failed"
}

run_import() {
    local profile=$1 log=$2
    shift 2
    dhconveyor transport -p "$pipeline/$profile" "$@" > "$log_dir/$log" 2>&1 || status=1
}

status=0
case "${1:-}" in
    '')
        # ImageHub heeft alleen de KMSKA-records uit TMS nodig.
        export KMSKA_REUSE_TEMP_TABLES=0
        copy_exports '' || true  # Bij de eerste import zijn er nog geen exports.
        rm -f -- "$cache_dir"/tms_import.*.sqlite >> "$log_dir/tmssync.log" 2>&1 || exit 1
        run_import {{ ini.kmska.dest | quote }} kmska.log -L0
        php {{ (datahub.dir ~ '/generate_ids_table.php') | quote }} > "$log_dir/pids.log" 2>&1 || status=1
        ;;
    --after-imagehub)
        # Werk KMSKA bij en vul de andere DataHubs met de nieuwe manifesten.
        export KMSKA_REUSE_TEMP_TABLES=1
        if [[ ! -s "$cache_dir/tms_import.objects.sqlite" ]]; then
            echo "Geen tijdelijke TMS-tabellen gevonden voor de tweede import." >&2
            exit 1
        fi
        copy_exports '-after-imagehub' || {
            echo "De nieuwe ImageHub-exports konden niet worden gekopieerd." >&2
            exit 1
        }
        run_import {{ ini.kmska.dest | quote }} kmska-after-imagehub.log -L0
        run_import {{ ini.vkc.dest | quote }} vkc.log -L0

        for profile in {{ ini.anet_br.dest | quote }} {{ ini.anet_dc.dest | quote }} \
                       {{ ini.anet_hs.dest | quote }} {{ ini.anet_ph.dest | quote }}; do
            dhconveyor transport -p "$pipeline/$profile" -L0 || status=1
        done > "$log_dir/kmska_anet.log" 2>&1 || status=1

        run_import {{ ini.vkc_uat.dest | quote }} uat_vkc.log
        run_import {{ ini.hero_solutions.dest | quote }} iconclass.log
        ;;
    *) echo "Gebruik: $0 [--after-imagehub]" >&2; exit 2 ;;
esac
exit "$status"
