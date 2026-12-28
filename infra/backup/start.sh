#!/usr/bin/env bash
# Starts the database, unless it is running already on the same data, or a restore is at work there or was cut off. The lock belongs
# to the volume and to the process, so it works between containers and ends with the server, however that ends.
set -euo pipefail

exec 7>/var/lib/postgresql/.running.lock
flock -n 7 || {
    echo "NOT STARTED: a restore or another server is at work on this data." >&2
    exit 1
}
[[ ! -e ${PGDATA%/*}/restore-in-progress ]] || {
    echo "NOT STARTED: a restore was cut off before its end. Run restore.sh again, or 'restore.sh back' for the data from before." >&2
    exit 1
}
# Data that was put back by hand has the timeline that it had before, and the archive would take what a later one did for the present:
# old backups would go away with files that are needed, and the next restore would bring the other data. restore.sh gives it a new one.
if [[ -f $PGDATA/PG_VERSION ]]; then
    tool=$(dirname "$0")/archive.pl
    # The database also starts without its backups, and when their disk hangs. "timeout" ends pgBackRest as well; without the lock,
    # because a process that a disk holds up does not end.
    newest=$(timeout -k 5 30 gosu postgres "$tool" highest 2>/dev/null 7>&-) || {
        newest=0
        echo "WARNING: the backups cannot be read, or their disk does not answer. The database starts without them." >&2
    }
    if (($(gosu postgres "$tool" own "$PGDATA") < newest)); then
        echo "NOT STARTED: this data was put here by hand, and the archive has gone on without it. Run: restore.sh back current" >&2
        exit 1
    fi
fi
exec docker-entrypoint.sh "$@"
