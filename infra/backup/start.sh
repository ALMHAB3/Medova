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
exec docker-entrypoint.sh "$@"
