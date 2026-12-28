#!/usr/bin/env bash
# Opens data that a restore has put aside, for itself and without a way in from outside, while the restored database is at work:
#   docker compose -f compose.yaml -f compose.backup.yaml run --rm --no-deps db /opt/medova-backup/look.sh before-restore-… '2027-01-31 14:05:00+02'
# shows what was entered or changed after that moment. Without a moment it opens psql. It shows people's names: do not save it here.
# Every transaction is read only, and nothing goes into the archive.
set -euo pipefail

[[ ($# == 1 || $# == 2) && $1 =~ ^before-restore-[0-9TZ]+$ && -f ${PGDATA%/*}/$1/PG_VERSION ]] || {
    echo "Usage: look.sh before-restore-… ['2027-01-31 14:05:00+02'] with one of these:" >&2
    find "${PGDATA%/*}" -maxdepth 1 -name 'before-restore-*' -printf '  %f\n' | sort >&2
    exit 1
}
data=${PGDATA%/*}/$1
exec 6<"$data"
flock -n 6 || { echo "Someone else is looking at it, or it is being put back." >&2; exit 1; }

server() { gosu postgres pg_ctl -s -w -D "$data" "$@"; }
trap 'server -m fast stop 6>&-' EXIT
trap 'exit 1' TERM HUP INT
# What waits for the archive stays there: that is needed if this becomes the database again.
server -t 3600 -l /tmp/look.log -o "-c listen_addresses= -c archive_mode=on -c archive_command= -c autovacuum=off -c default_transaction_read_only=on" start 6>&- || {
    tail -n 5 /tmp/look.log >&2
    exit 1
}
if (($# == 2)); then
    gosu postgres psql -qX -d medova -v "moment=$2" -f "$(dirname "$0")/changed-since.sql"
else
    gosu postgres psql -X -d medova
fi
