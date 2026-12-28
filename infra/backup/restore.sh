#!/usr/bin/env bash
# Brings the database back from the backups, while the service db is stopped:
#   docker compose -f compose.yaml -f compose.backup.yaml run --rm --no-deps db /opt/medova-backup/restore.sh latest
# or, in place of latest, a moment with its zone: '2027-01-31 14:05:00+02'. The database is then as it was at that moment.
# What is there now is only put aside, and comes back if this fails. Nothing is deleted.
set -euo pipefail

[[ $# == 1 && -n $1 ]] || {
    echo "Usage: restore.sh latest | '2027-01-31 14:05:00+02'" >&2
    exit 1
}

target=()
if [[ $1 != latest ]]; then
    # Without a zone it would be the zone of the server, which is hardly the one that someone under stress has in mind.
    [[ $1 =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}\ [0-9]{2}:[0-9]{2}:[0-9]{2}(\.[0-9]+)?[+-][0-9]{2}(:[0-9]{2})?$ ]] || {
        echo "Write the moment with its zone, as '2027-01-31 14:05:00+02'." >&2
        exit 1
    }
    target=(--type=time "--target=$1" --target-action=promote)
fi

if pg_isready -q -h db; then
    echo "The database is running. Stop it first: docker compose ... stop db" >&2
    exit 1
fi

aside=
if [[ -e $PGDATA ]]; then
    aside=${PGDATA%/*}/before-restore-$(date -u +%Y%m%dT%H%M%SZ)
    mv "$PGDATA" "$aside"
fi
undo() {
    rm -rf "$PGDATA"
    [[ -z $aside ]] || mv "$aside" "$PGDATA"
    echo "FAILED: nothing was restored, and the data is as it was before." >&2
}
trap undo EXIT

install -d -o postgres -g postgres -m 700 "$PGDATA"
gosu postgres pgbackrest --stanza=medova "${target[@]}" restore

trap - EXIT
echo "Restored. Now start the database: docker compose ... up -d --wait db"
[[ -z $aside ]] || echo "The data from before is in $aside. Delete it only when all is well again."
