#!/bin/bash
set -euo pipefail

pipeline={{ datahub_pipeline.dir | quote }}
export PERL5LIB={{ (application_user_homedir ~ '/perl5/lib/perl5') | quote }}
export PATH={{ (application_user_homedir ~ '/perl5/bin') | quote }}:"$PATH"

for file in PIDS_ALL_UTF8 RIGHTS CREATORS_UTF8 AAT_UTF8 CA_UTF8 Copyrights Translations; do
    echo "Generating $file."
    "$pipeline/prepare-sqlite.sh" "$pipeline/authority_files/$file.csv" "import.$file.sqlite"
done
