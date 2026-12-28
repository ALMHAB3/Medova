#!/usr/bin/env bash
# Brings the database back from the backups, while the service db is stopped:
#   docker compose -f compose.yaml -f compose.backup.yaml run --rm --no-deps db /opt/medova-backup/restore.sh latest
# In place of latest:
#   '2027-01-31 14:05:00+02'   as it was at that moment. After it, or after latest, the number of a timeline if this asks for one.
#   back before-restore-…      the data that an earlier restore put aside. Without a name: only undoes a restore that was cut off.
# What is there now is only put aside, and comes back if this fails or is stopped. Nothing is deleted.
# MEDOVA_BACKUP=<label> takes an older backup, if the newest is damaged.
set -euo pipefail

tools=$(dirname "$0")
home=${PGDATA%/*}
state=$home/restore-in-progress # Only while the data is not whole. In it: where the data from before is.
child=

usage() {
    echo "Usage: restore.sh latest [timeline] | '2027-01-31 14:05:00+02' [timeline] | back [before-restore-…]" >&2
    exit 1
}
(($# == 1 || $# == 2)) || usage
[[ $1 != latest && $1 != back ]] || [[ $# == 1 || $1 == back || $2 =~ ^[0-9]+$ ]] || usage

list() {
    echo "These were put aside, with the time (UTC) when that was:"
    find "$home" -maxdepth 1 \( -name 'before-restore-*' -o -name 'cut-off-restore-*' \) -printf '  %f\n' | sort
    exit 0
}
[[ $* != back || -e $state ]] || list # Also while the database is running.

# --- Alone with the data -----------------------------------------------------------------------------------------------------

exec 8>/var/lib/postgresql/.restore.lock
flock -n 8 || { echo "Another restore is at work." >&2; exit 1; }
# start.sh holds it for as long as the server lives. A server without start.sh (compose.yaml alone) must at least not answer: only 2
# means that nobody is there, because one that is starting gives 1.
exec 7>/var/lib/postgresql/.running.lock
answer=0
pg_isready -q -h db || answer=$?
if ! flock -n 7 || ((answer != 2)); then
    echo "The database is running, or starting. Stop it first: medova stop db" >&2
    exit 1
fi
install -d "$home"

# --- Putting aside, and back -------------------------------------------------------------------------------------------------

name() { # A name that is free.
    while [[ -e $home/$1-$(date -u +%Y%m%dT%H%M%SZ) ]]; do sleep 1; done
    echo "$home/$1-$(date -u +%Y%m%dT%H%M%SZ)"
}

put_aside() {
    aside=
    [[ ! -e $PGDATA ]] || aside=$(name before-restore)
    echo "$aside" >"$state.new"
    mv "$state.new" "$state"
    sync "$home"
    [[ -z $aside ]] || mv "$PGDATA" "$aside"
}

put_back() { # keep|delete: what to do with the part that was restored
    [[ -e $state ]] || return 0
    local from
    from=$(<"$state")
    if [[ -z $from || -e $from ]]; then
        if [[ -e $PGDATA ]]; then
            if [[ $1 == keep ]]; then mv "$PGDATA" "$(name cut-off-restore)" || return 1; else rm -rf "$PGDATA" || return 1; fi
        fi
        [[ -z $from ]] || mv "$from" "$PGDATA" || return 1
    elif [[ ! -e $PGDATA ]]; then
        return 1
    fi # Otherwise it was not moved yet, or is back already.
    rm "$state"
}

undo() { # At every end but the good one, also by a signal.
    trap - EXIT
    trap '' TERM HUP INT
    set +e
    if [[ -n $child ]]; then # With all that it has started, or it would go on writing.
        kill -TERM -- "-$child" 2>/dev/null
        for _ in {1..50}; do
            kill -0 -- "-$child" 2>/dev/null || break
            sleep 0.1
        done
        kill -KILL -- "-$child" 2>/dev/null
        wait "$child" 2>/dev/null
        while kill -0 -- "-$child" 2>/dev/null; do sleep 0.1; done
    fi
    if put_back delete; then
        echo "FAILED: nothing was restored, and the data is as it was before." >&2
    else
        echo "FAILED, AND THE DATA IS NOT BACK IN ITS PLACE. It is not lost: see $home. Run this to try again: restore.sh back" >&2
    fi
    exit 1
}

if [[ -e $state ]]; then
    put_back keep || { echo "An earlier restore was cut off, and its data cannot be put back. Nothing was changed: see $home and $state." >&2; exit 1; }
    echo "An earlier restore was cut off. The data from before it is back in its place."
fi

if [[ $1 == back ]]; then
    (($# == 2)) || list
    [[ $2 =~ ^before-restore-[0-9TZ]+$ && -f $home/$2/PG_VERSION ]] || { echo "There is no $2. Without a name this lists what there is." >&2; exit 1; }
    exec 6<"$home/$2"
    flock -n 6 || { echo "Someone is looking at $2 (look.sh). End that first." >&2; exit 1; }
    trap undo EXIT
    trap 'exit 1' TERM HUP INT
    put_aside
    mv "$home/$2" "$PGDATA"
    trap - EXIT
    trap '' TERM HUP INT
    rm "$state"
    echo "$2 is the database again.${aside:+ What was there is in ${aside##*/}.}"
    echo "Now start it, and make a new backup at once."
    exit 0
fi

# --- Restoring ---------------------------------------------------------------------------------------------------------------

choice=$(gosu postgres "$tools/archive.pl" choose "$@")
read -r backup timeline end <<<"$choice"
echo "From backup $backup along timeline $timeline."
target=(--type=default)
[[ $1 == latest ]] || target=(--type=time "--target=$1" --target-action=promote)

trap undo EXIT
trap 'exit 1' TERM HUP INT
put_aside
install -d -o postgres -g postgres -m 700 "$PGDATA"

begin() { # In the background, because a signal would otherwise wait for its end. In a group of its own, to stop all of it.
    setsid gosu postgres "$@" &
    child=$!
}
begin pgbackrest --stanza=medova "--set=$backup" "--target-timeline=$timeline" "${target[@]}" restore
wait "$child"
child=

# The server reads the archive here already, and not only when it is started: so a restore that does not get there is found while the
# data from before can still come back. It sends nothing to the archive: what waits is sent once the database is really started.
log=$(mktemp)
echo "Reading the archive. This can take long."
begin postgres -c listen_addresses= -c hot_standby=off -c archive_mode=on -c archive_command= -c log_timezone=Etc/GMT-2 >"$log" 2>&1
query() { gosu postgres psql -qAtX -d postgres -c "$1" 2>/dev/null; }
until [[ $(query 'select pg_is_in_recovery()') == f ]]; do
    if ! kill -0 "$child" 2>/dev/null; then
        grep -E 'FATAL|PANIC|last completed transaction' "$log" >&2 || tail -n 5 "$log" >&2
        if grep -q 'recovery ended before configured recovery target' "$log"; then
            echo "The archive of timeline $timeline ends before that moment, or a piece of it is missing. All that there is: restore.sh latest $timeline" >&2
        fi
        exit 1
    fi
    sleep 0.3
done

# Is it what was asked for? The file with the history of the new timeline tells where the server left the old one.
new=$(query 'select substr(pg_walfile_name(pg_current_wal_insert_lsn()), 1, 8)')
read -r left at _ < <(tail -n 1 <(grep '^[0-9]' "$PGDATA/pg_wal/$new.history"))
[[ $left == "$timeline" ]] || { echo "The server went along timeline $left, not $timeline." >&2; exit 1; }
high=${at%/*} low=${at#*/}
reached=$((16#$high * 256 + 16#$low / 16777216))
last=$(sed -n 's/.*last completed transaction was at log time //p' "$log")

kill -INT "$child"
wait "$child"
child=

trap - EXIT
trap '' TERM HUP INT
rm "$state"
# At once, and not only when the database is started: another restore before that would give its own timeline the same number.
gosu postgres pgbackrest --stanza=medova --log-level-console=off archive-push "$PGDATA/pg_wal/$new.history" ||
    echo "WARNING: the new timeline cannot be written into the archive. Start the database before any other restore."
echo "Restored. The last change in it is from ${last:-before the backup}. Now start the database: medova up -d --wait db"
[[ -z $aside ]] || echo "The data from before is in ${aside##*/}. Do not delete it yet: see the runbook."
if [[ $1 == latest ]] && ((reached < end)); then
    echo "WARNING: NOT EVERYTHING IS HERE. A piece of the archive is missing, and later changes could not be read."
    exit 3
fi
