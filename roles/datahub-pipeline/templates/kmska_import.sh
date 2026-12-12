#!/bin/bash
{% set ini = datahub_pipeline.ini_configs %}

pipeline={{ datahub_pipeline.dir | quote }}
imagehub_public={{ (imagehub.dir ~ '/public') | quote }}
cache_dir=/tmp
log_dir=/var/log/datahub
export PERL5LIB={{ (application_user_homedir ~ '/perl5/lib/perl5') | quote }}
export PATH={{ (application_user_homedir ~ '/perl5/bin') | quote }}:"$PATH"

usable_export() {
    local file=$1 rows integrity
    [[ -f "$file" ]] || return 1
    rows=$(sqlite3 -batch -init /dev/null -readonly "$file" 'SELECT EXISTS(SELECT id, data FROM data);') || return 1
    [[ $rows == 1 ]] || return 1
    integrity=$(sqlite3 -batch -init /dev/null -readonly "$file" 'PRAGMA quick_check(1);') || return 1
    [[ $integrity == ok ]]
}

# Controleer de nieuwe kopie voordat ze het werkbestand in /tmp vervangt.
copy_export() (
    source_file=$1
    target=$2
    copy=$(mktemp "$cache_dir/.kmska-XXXXXXXX") || return 1
    trap 'rm -f -- "$copy"' EXIT
    sqlite3 -batch -init /dev/null -readonly "$source_file" ".backup '$copy'" || return 1
    usable_export "$copy" || return 1

    # Zelfde lees- en schrijfrechten als bij een gewone kopie door de cron-gebruiker.
    source_mode=$(stat -Lc '%a' -- "$source_file") || return 1
    mask=$(umask)
    printf -v mode '%o' "$(( 8#$source_mode & 0666 & ~mask ))"
    chmod "$mode" "$copy" || return 1
    mv -fT -- "$copy" "$target"
)

prepare_export() {
    local source_file="$imagehub_public/$1" target="$cache_dir/$2"
    if copy_export "$source_file" "$target"; then
        echo "Nieuwe export uit $source_file overgenomen."
    elif usable_export "$target"; then
        echo "Nieuwe export uit $source_file niet overgenomen. Gebruik de vorige kopie van $target."
    else
        echo "Geen bruikbare kopie van $target. Bijbehorende imports overgeslagen." >&2
        return 1
    fi
}

run_import() {
    local profile=$1 log=$2
    shift 2
    dhconveyor transport -p "$pipeline/$profile" "$@" > "$log_dir/$log" 2>&1 || status=1
}

status=0
# UAT en Hero gebruiken na Anet dezelfde manifesten als KMSKA en VKC.
manifests_ready=false
if prepare_export import.iiif_manifests.sqlite import.iiif_manifests.sqlite > "$log_dir/manifest.log" 2>&1; then
    manifests_ready=true
    rm -f -- "$cache_dir"/tms_import.*.sqlite >> "$log_dir/tmssync.log" 2>&1 || status=1
    run_import {{ ini.kmska.dest | quote }} kmska.log -L0
    run_import {{ ini.vkc.dest | quote }} vkc.log -L0
else
    status=1
fi

php {{ (datahub.dir ~ '/generate_ids_table.php') | quote }} > "$log_dir/pids.log" 2>&1 || status=1

if prepare_export new_import.transcriptions.sqlite import.transcriptions.sqlite > "$log_dir/transcriptions.log" 2>&1; then
    for profile in {{ ini.anet_br.dest | quote }} {{ ini.anet_dc.dest | quote }} \
                   {{ ini.anet_hs.dest | quote }} {{ ini.anet_ph.dest | quote }}; do
        dhconveyor transport -p "$pipeline/$profile" -L0 || status=1
    done > "$log_dir/kmska_anet.log" 2>&1 || status=1
else
    status=1
fi

if [[ $manifests_ready == true ]]; then
    run_import {{ ini.vkc_uat.dest | quote }} uat_vkc.log
    run_import {{ ini.hero_solutions.dest | quote }} iconclass.log
fi
exit "$status"
