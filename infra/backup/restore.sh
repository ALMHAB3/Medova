#!/usr/bin/env bash
# Brings the database back from the backups, while the service db is stopped:
#   docker compose -f compose.yaml -f compose.backup.yaml run --rm --no-deps db /opt/medova-backup/restore.sh latest
# In place of latest:
#   '2027-01-31 14:05:00+02'   as it was at that moment. After it, or after latest, the number of a timeline if this asks for one.
#   back before-restore-…      the data that an earlier restore put aside. Without a name: only undoes a restore that was cut off.
#   back current               for data that someone put in its place by hand.
# What is there now is only put aside, and comes back if this fails or is stopped. Nothing is deleted.
# Whatever comes back begins a new timeline, with the highest number of all: see archive.pl.
# MEDOVA_BACKUP=<label> takes an older backup, if the newest is damaged.
set -euo pipefail

tools=$(dirname "$0")
home=${PGDATA%/*}
state=$home/restore-in-progress # Only while the data is not whole. In it: where the data from before is, and where that of "back" was.
child=

usage() {
    echo "Usage: restore.sh latest [timeline] | '2027-01-31 14:05:00+02' [timeline] | back [before-restore-…|current]" >&2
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

put_aside() { # with "back": where the data is that is to come in its place
    aside=
    [[ ! -e $PGDATA || ${1:-} == "$PGDATA" ]] || aside=$(name before-restore)
    printf '%s\n' "$aside" "${1:-}" >"$state.new"
    mv "$state.new" "$state"
    sync "$home"
    [[ -z $aside ]] || mv "$PGDATA" "$aside"
}

put_back() { # keep|delete: what to do with the part that was restored
    [[ -e $state ]] || return 0
    local from source
    { read -r from && read -r source; } <"$state" || return 1
    if [[ -n $source ]]; then # Data that was there before as well: never to be deleted.
        [[ -e $source ]] || mv "$PGDATA" "$source" || return 1
        rm -f "$source/recovery.signal"
        [[ $source != "$PGDATA" ]] || { rm "$state"; return; }
    fi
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

# --- A server for the restore alone ------------------------------------------------------------------------------------------

begin() { # In the background, because a signal would otherwise wait for its end. In a group of its own, to stop all of it.
    setsid gosu postgres "$@" &
    child=$!
}
query() { gosu postgres psql -qAtX -d postgres -c "$1" 2>/dev/null; }

count() { # The new timeline must be higher than all, also than one that never reached the archive.
    local all=("$home"/*/)
    [[ -e ${all[0]} ]] || all=()
    highest=$(gosu postgres "$tools/archive.pl" highest "${all[@]%/}")
}

# The server reads the archive here already, and not only when it is started: so a restore that does not get there is found while the
# data from before can still come back. It sends nothing to the archive: until the end all of this can still be undone.
run_alone() { # the timeline to follow, and more settings
    log=$(mktemp)
    echo "Reading the archive. This can take long."
    begin postgres -c listen_addresses= -c hot_standby=off -c archive_mode=on -c archive_command= -c log_timezone=Etc/GMT-2 \
        -c "recovery_target_timeline=$1" -c "restore_command=$tools/get.sh $1 $highest %f \"%p\"" "${@:2}" >"$log" 2>&1
    until [[ $(query 'select pg_is_in_recovery()') == f ]]; do
        if ! kill -0 "$child" 2>/dev/null; then
            grep -E 'FATAL|PANIC|last completed transaction' "$log" >&2 || tail -n 5 "$log" >&2
            if grep -q 'recovery ended before configured recovery target' "$log"; then
                echo "The archive of timeline $1 ends before that moment, or a piece of it is missing. All that there is: restore.sh latest $1" >&2
                echo "If the database had crashed and its disk is fine, its last minutes are only there: start it once, stop it, and try again." >&2
            fi
            exit 1
        fi
        sleep 0.3
    done

    # Is it what was asked for? The file with the history of the new timeline tells where the server left the old one.
    new=$(query 'select substr(pg_walfile_name(pg_current_wal_insert_lsn()), 1, 8)')
    read -r left at _ < <(tail -n 1 <(grep '^[0-9]' "$PGDATA/pg_wal/$new.history"))
    [[ $left == "$1" ]] || { echo "The server went along timeline $left, not $1." >&2; exit 1; }
    high=${at%/*} low=${at#*/}
    reached=$((16#$high * 256 + 16#$low / 16777216))
    last=$(sed -n 's/.*last completed transaction was at log time //p' "$log")

    kill -INT "$child"
    wait "$child"
    child=
}

send() { # Into the archive, at once and not only when the database is started: another restore could come before that.
    local file history
    # From here on it is in use: not before, because one that is undone never was. PostgreSQL does not read the end of this line, and
    # passes it on to every later history.
    history=$(<"$PGDATA/pg_wal/$new.history")
    echo "$history, in use since $(date +%s.%3N)" >"$PGDATA/pg_wal/$new.history"
    for file in "$PGDATA"/pg_wal/archive_status/{*.history,*}.ready; do
        [[ -e $file ]] || continue
        gosu postgres pgbackrest --stanza=medova --log-level-console=off --log-level-stderr=error archive-push "$PGDATA/pg_wal/$(basename "$file" .ready)" || {
            echo "WARNING: THE BACKUPS DO NOT KNOW OF THIS YET, for the reason above. Mend that, then start the database: it sends the rest"
            echo "itself. Until /api/v1/ready says that wal_archiving is ok, do not delete anything in $home."
            return
        }
        mv "$file" "${file%.ready}.done"
    done
}

# --- What was cut off, and what was put aside --------------------------------------------------------------------------------

if [[ -e $state ]]; then
    put_back keep || { echo "An earlier restore was cut off, and its data cannot be put back. Nothing was changed: see $home and $state." >&2; exit 1; }
    echo "An earlier restore was cut off. The data from before it is back in its place."
fi

if [[ $1 == back ]]; then
    (($# == 2)) || list
    if [[ $2 == current ]]; then
        source=$PGDATA
    else
        [[ $2 =~ ^before-restore-[0-9TZ]+$ ]] || usage
        source=$home/$2
    fi
    [[ -f $source/PG_VERSION ]] || { echo "There is no $2. Without a name this lists what there is." >&2; exit 1; }
    exec 6<"$source"
    flock -n 6 || { echo "Someone is looking at $2 (look.sh). End that first." >&2; exit 1; }
    own=$(gosu postgres "$tools/archive.pl" own "$source")
    count
    trap undo EXIT
    trap 'exit 1' TERM HUP INT
    put_aside "$source"
    [[ $source == "$PGDATA" ]] || mv "$source" "$PGDATA"
    # To its own end, also if it had crashed, and from there on a new timeline. What it was once to be restored to counts no more.
    # "always", or PostgreSQL would take it that the archive has all, and delete files that were never sent.
    install -o postgres -g postgres -m 600 /dev/null "$PGDATA/recovery.signal"
    run_alone "$own" -c archive_mode=always -c recovery_target= -c recovery_target_time= -c recovery_target_name= -c recovery_target_lsn= -c recovery_target_xid=
    trap - EXIT
    trap '' TERM HUP INT
    rm "$state"
    send
    echo "Restored: $2 is the database again.${aside:+ What was there is in ${aside##*/}.}"
    echo "Now start it, and make a new backup at once."
    exit 0
fi

# --- Restoring ---------------------------------------------------------------------------------------------------------------

choice=$(gosu postgres "$tools/archive.pl" choose "$@")
read -r backup timeline end beginning <<<"$choice"
count
echo "From backup $backup along timeline $timeline."
target=(--type=default)
[[ $1 == latest ]] || target=(--type=time "--target=$1" --target-action=promote)

trap undo EXIT
trap 'exit 1' TERM HUP INT
put_aside
install -d -o postgres -g postgres -m 700 "$PGDATA"

begin pgbackrest --stanza=medova "--set=$backup" "--target-timeline=$timeline" "${target[@]}" restore
wait "$child"
child=

run_alone "$timeline"
# PostgreSQL stops at the first change with a later time. If the clock was once ahead, that can be one from long before.
if [[ $1 != latest ]] && ((16#$high * 4294967296 + 16#$low < beginning)); then
    echo "The clock of the server was wrong at some time: by the times of the changes this moment comes before timeline $timeline, which was" >&2
    echo "in use then. So it cannot be found by its time. All of that timeline, up to its end: restore.sh latest $timeline" >&2
    exit 1
fi

trap - EXIT
trap '' TERM HUP INT
rm "$state"
send
echo "Restored. The last change in it is from ${last:-before the backup}. Now start the database: medova up -d --wait db"
[[ -z $aside ]] || echo "The data from before is in ${aside##*/}. Do not delete it yet: see the runbook."
if [[ $1 == latest ]] && ((reached < end)); then
    echo "WARNING: NOT EVERYTHING IS HERE. A piece of the archive is missing, and later changes could not be read."
    exit 3
fi
