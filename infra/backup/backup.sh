#!/usr/bin/env bash
# One full backup, read back and checked. Runs once a day on the database server as the user postgres:
#   docker compose -f compose.yaml -f compose.backup.yaml exec -T -u postgres db /opt/medova-backup/backup.sh
# Only after the last check does the database learn of it, so /api/v1/ready fails when any step here has failed for 26 hours.
# Its output names files and sizes, never what is in them.
# Ends with 0, or 2: another one is at work, 3: the archive does not work, 4: no backup, 5: a fault in the backups, 6: not recorded.
set -euo pipefail

say() { echo "$(date -u +%FT%TZ) $*"; }
fail() {
    say "FAILED: $2" >&2
    exit "$1"
}

exec 9>/tmp/medova-backup.lock
flock -n 9 || fail 2 "Another backup is at work."

pgbackrest --stanza=medova check || fail 3 "Changes do not reach the archive. If there have been backups before, do NOT run stanza-create: look for their disk and key first."

started=$(date -u +%FT%TZ)
pgbackrest --stanza=medova --type=full backup || fail 4 "No backup was made."

# Every file of every backup and of the archive, against its checksum. The command itself ends well even if it finds a fault.
report=$(pgbackrest --stanza=medova --output=text --verbose --log-level-console=warn verify) || fail 5 "The backups cannot be read."
grep -qx 'status: ok' <<<"$report" || {
    echo "$report" >&2
    fail 5 "A file in the backups is missing or damaged. The new backup may be good all the same."
}

info=$(pgbackrest --stanza=medova --output=json --log-level-console=off info)
backups() { psql -qAtX -d medova -v ON_ERROR_STOP=1 -v "info=$info" <<<"select $1 from json_array_elements(:'info'::json -> 0 -> 'backup') with ordinality b (b, n) order by n desc limit $2"; }

# It does not notice a piece of the archive that is gone, and PostgreSQL would restore everything until there and say nothing.
number() { echo $((16#${1:8:8} * 256 + 16#${1:16:8})); }
since=$(number "$(backups "b -> 'archive' ->> 'start'" 2 | tail -1)")
before='' older=0
while read -r file; do
    if [[ -n $before && ${file:0:8} == "${before:0:8}" ]] && (($(number "$file") != $(number "$before") + 1)); then
        (($(number "$file") <= since)) || fail 5 "Changes are missing in the archive between $before and $file. The new backup is good, but no moment between the one before it and now is safe."
        older=$((older + 1))
    fi
    before=$file
done < <(pgbackrest --stanza=medova --log-level-console=off repo-ls --recurse archive/medova | grep -oE '[0-9A-F]{24}-[0-9a-f]{40}' | cut -c1-24 | sort -u)
[[ -n $before ]] || fail 5 "The archive cannot be read."
((older == 0)) || say "WARNING: $older older gaps in the archive. Moments from before the last two backups may be lost."

# A page that was damaged in the database itself is only a warning to pgBackRest.
damaged=$(backups "coalesce((b ->> 'error')::boolean, true)" 1) || fail 5 "What the backup says about itself cannot be read."
[[ $damaged == f ]] || fail 5 "The database has damaged pages, and so has this backup. Keep the older ones."

psql -qX -d medova -v ON_ERROR_STOP=1 -v "covers=$started" <<<"insert into app.backup_status (covers) values (:'covers') on conflict (one) do update set covers = excluded.covers" ||
    fail 6 "The backup is good, but the database could not be told."

say "Backup finished and checked. The backups take $(du -sh /var/lib/pgbackrest | cut -f1), and $(df -h --output=avail /var/lib/pgbackrest | tail -1 | tr -d ' ') is free."
