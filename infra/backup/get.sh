#!/usr/bin/env bash
# How the server in restore.sh reads the archive: get.sh <its timeline> <highest timeline> %f %p
# PostgreSQL gives a new timeline the first number for which the archive has no history. That can be too low: the old histories go away
# with the old backups, and one that could not be sent is only beside its data. So all up to the highest are said to exist.
set -euo pipefail

pgbackrest --stanza=medova archive-get "$3" "$4" && exit
code=$?
if [[ $3 =~ ^([0-9A-F]{8})\.history$ ]] && ((16#${BASH_REMATCH[1]} > $1 && 16#${BASH_REMATCH[1]} <= $2)); then
    : >"$4"
    exit
fi
exit "$code"
