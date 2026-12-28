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

# It does not notice a piece of the archive that is gone, and PostgreSQL would restore everything until there and hardly say so.
older=$("$(dirname "$0")/archive.pl" gaps) || fail 5 "Changes are missing in the archive."
((older == 0)) || say "WARNING: $older files are missing in the archive from before the last two backups. Moments from then may be lost."

# A page that was damaged in the database itself is only a warning to pgBackRest.
info=$(pgbackrest --stanza=medova --output=json --log-level-console=off info)
damaged=$(psql -qAtX -d medova -v ON_ERROR_STOP=1 -v "info=$info" <<<"select coalesce((:'info'::json -> 0 -> 'backup' -> -1 ->> 'error')::boolean, true)") || fail 5 "What the backup says about itself cannot be read."
[[ $damaged == f ]] || fail 5 "The database has damaged pages, and so has this backup. Keep the older ones."

psql -qX -d medova -v ON_ERROR_STOP=1 -v "covers=$started" <<<"insert into app.backup_status (covers) values (:'covers') on conflict (one) do update set covers = excluded.covers" ||
    fail 6 "The backup is good, but the database could not be told."

say "Backup finished and checked. The backups take $(du -sh /var/lib/pgbackrest | cut -f1), and $(df -h --output=avail /var/lib/pgbackrest | tail -1 | tr -d ' ') is free."
