#!/usr/bin/env bash
# Loses a database and brings it back, with the same scripts as docs/runbooks/backup-restore.md: once completely, and once to the
# moment before a mistake. Then breaks things on purpose, to prove that the checks find it. Ends with 0 only if all went as it
# should. Fake data, in a Compose project of its own; whatever has no label medova.drill=true is never touched.
# shellcheck disable=SC2016 # What is in single quotes is for another shell, SQL or PHP.
# Needs Docker, PHP, Composer's packages with the development ones, and curl. Usage: infra/backup/restore-drill.sh
set -euo pipefail
umask 077
root=$(cd "$(dirname "$0")/../.." && pwd)
cd "$root"

project=medova-drill
compose=(docker compose --env-file /dev/null -p "$project" --project-directory "$root" -f compose.yaml -f compose.backup.yaml -f infra/backup/compose.drill.yaml)
# One more file, for a machine that can build the image only through a proxy.
[[ -z ${MEDOVA_DRILL_COMPOSE:-} ]] || compose+=(-f "$MEDOVA_DRILL_COMPOSE")

say() { printf '\n== %s\n' "$*"; }
die() {
    echo "DRILL FAILED: $*" >&2
    exit 1
}

# --- What may be destroyed ---------------------------------------------------------------------------------------------------

ours() { # container|volume|network, name
    local labels=.Labels
    [[ $1 == container ]] && labels=.Config.Labels
    [[ $(docker "$1" inspect --format "{{ index $labels \"medova.drill\" }}" "$2" 2>/dev/null) == true ]] ||
        { echo "REFUSED: the $1 $2 has no label medova.drill=true." >&2; return 1; }
}

remove() { # container|volume|network, name
    ours "$1" "$2" || return 1
    docker "$1" rm -f "$2" >/dev/null
}

all() { # container|volume|network: ids of everything in the project
    local quiet=(ls -q)
    [[ $1 == container ]] && quiet=(ls -aq)
    docker "$1" "${quiet[@]}" --filter "label=com.docker.compose.project=$project"
}

clear_away() {
    local kind id
    for kind in container volume network; do
        for id in $(all "$kind"); do remove "$kind" "$id" || return 1; done
    done
}

exec 9>"${TMPDIR:-/tmp}/medova-drill.lock"
flock -n 9 || die "Another drill is at work."
[[ -f backend/vendor/autoload.php ]] || die "Run composer install in backend first."
clear_away || die "Something else uses the project name $project." # Left behind by a drill that was killed.
for name in pgdata redisdata backups; do
    ! docker volume inspect "${project}_$name" >/dev/null 2>&1 || die "The volume ${project}_$name is not from a drill."
done

work=$(mktemp -d)
server='' stranger=''
finish() {
    local result=$?
    trap - EXIT
    [[ -z $server ]] || kill "$server" 2>/dev/null || true
    if ((result != 0)); then
        echo "--- the last lines of the database and of the application" >&2
        "${compose[@]}" logs --no-log-prefix --tail 25 db >&2 2>/dev/null || true
        tail -n 25 "$work"/*.log >&2 2>/dev/null || true
    fi
    [[ -z $stranger ]] || docker rm -v "$stranger" >/dev/null
    clear_away || result=1
    docker image rm "$project-db" >/dev/null 2>&1 || true
    rm -rf "$work"
    exit "$result"
}
trap finish EXIT
trap 'exit 130' INT TERM

# --- Everything random, and nothing from an .env -----------------------------------------------------------------------------

secret() { openssl rand -hex 24; }
POSTGRES_PASSWORD=$(secret) MEDOVA_OWNER_PASSWORD=$(secret) MEDOVA_APP_PASSWORD=$(secret) MEDOVA_AUDIT_PASSWORD=$(secret)
REDIS_PASSWORD=$(secret) BACKUP_CIPHER_KEY=$(secret)
export POSTGRES_PASSWORD MEDOVA_OWNER_PASSWORD MEDOVA_APP_PASSWORD MEDOVA_AUDIT_PASSWORD REDIS_PASSWORD BACKUP_CIPHER_KEY
APP_KEY=base64:$(openssl rand -base64 32) AUDIT_ARCHIVE_KEY=base64:$(openssl rand -base64 32)
export APP_KEY AUDIT_ARCHIVE_KEY AUDIT_ARCHIVE_PREVIOUS_KEYS='' AUDIT_ARCHIVE_PATH=$work/audit-archive
export DB_HOST=127.0.0.1 DB_DATABASE=medova DB_PASSWORD=$MEDOVA_APP_PASSWORD DB_OWNER_USERNAME=medova_owner DB_OWNER_PASSWORD=$MEDOVA_OWNER_PASSWORD DB_AUDIT_PASSWORD=$MEDOVA_AUDIT_PASSWORD
export REDIS_HOST=127.0.0.1 REDIS_URL='' REDIS_DB=0 REDIS_CACHE_DB=1 CACHE_STORE=redis QUEUE_CONNECTION=redis
export APP_ENV=local APP_DEBUG=false LOG_CHANNEL=stderr MEDOVA_DRILL=1
export APP_CONFIG_CACHE=$work/no-config.php # So that a cached configuration of the developer's is not used.

# --- Tools -------------------------------------------------------------------------------------------------------------------

sql() { "${compose[@]}" exec -T -u postgres db psql -qAtX -v ON_ERROR_STOP=1 -d medova; }
artisan() { php backend/artisan "$@" 2>>"$work/application.log"; }
data() { php infra/backup/drill-data.php "$@" 2>>"$work/application.log"; }
backup() { "${compose[@]}" exec -T -u postgres db /opt/medova-backup/backup.sh; }
options=() # More for the container of a restore.
tool() { "${compose[@]}" run -T --rm --no-deps ${options[@]+"${options[@]}"} db "/opt/medova-backup/$1" "${@:2}"; }
restore() { tool restore.sh "$@"; }
choose() { "${compose[@]}" exec -T -u postgres db /opt/medova-backup/archive.pl choose "$@"; }
gaps() { "${compose[@]}" exec -T -u postgres db /opt/medova-backup/archive.pl gaps; }
stop() { "${compose[@]}" stop db 2>/dev/null; }
in_backups() { "${compose[@]}" exec -T -u postgres -w /var/lib/pgbackrest db bash -euo pipefail -c "$1" bash "${@:2}"; }
cut_off() { # signal, what the restore says just before it, and its arguments. Prints the last that it said.
    local id
    id=$("${compose[@]}" run -d --no-deps db /opt/medova-backup/restore.sh "${@:3}" 2>/dev/null)
    until [[ $(docker logs "$id" 2>&1) == *"$2"* ]]; do sleep 0.05; done
    docker kill -s "$1" "$id" >/dev/null
    docker wait "$id" >/dev/null
    docker logs "$id" 2>&1 | tail -1
    remove container "$id"
    return 1
}
log_of_database() { "${compose[@]}" logs --no-log-prefix --tail 3 db; return 1; }
switch() { sql <<<"select pg_logical_emit_message(true, 'drill', ''), pg_switch_wal()" >/dev/null; }
hang() { # The archiver, by its number: STOP or CONT.
    "${compose[@]}" exec -T -u postgres db kill -s "$1" "$(sql <<<"select pid from pg_stat_activity where backend_type = 'archiver'")"
}
# The same for a server that is stopped.
repository() { "${compose[@]}" run --rm --no-deps -u postgres -w /var/lib/pgbackrest db bash -euo pipefail -c "$1" 2>/dev/null; }
now() { sql <<<"select to_char(clock_timestamp() at time zone 'utc', 'YYYY-MM-DD HH24:MI:SS.US') || '+00'"; }
aside() { restore back 2>/dev/null | grep -o 'before-restore-.*' | tail -1; } # The data that was put aside last.
seconds() { awk "BEGIN { printf \"%.1f\", $(date +%s.%N) - $1 }"; }

ports() { # Docker chooses them anew at every start.
    DB_PORT=$("${compose[@]}" port db 5432) REDIS_PORT=$("${compose[@]}" port redis 6379)
    export DB_PORT=${DB_PORT##*:} REDIS_PORT=${REDIS_PORT##*:}
}

start() { # Until the database takes changes: before that it is still reading the archive.
    "${compose[@]}" up -d --wait redis db >"$work/start.log" 2>&1 || return 1
    for _ in {1..300}; do
        case $(sql <<<'select pg_is_in_recovery()' 2>/dev/null) in f) ports && return ;; esac
        [[ -n $("${compose[@]}" ps -q --status running db) ]] || return 1
        sleep 0.2
    done
    return 1
}

archived() { # Everything until now has reached the archive, the last of it in $file.
    file=$(sql <<<'select pg_walfile_name(pg_current_wal_insert_lsn())')
    sql <<<'select pg_switch_wal()' >/dev/null
    for _ in {1..150}; do
        [[ $(sql <<<"select coalesce(last_archived_wal >= '$file', false) from pg_stat_archiver") == f ]] || return 0
        sleep 0.2
    done
    return 1
}

fingerprint() { sql <infra/backup/fingerprint.sql; }

check_database() { # the fingerprint that it must have
    local faults=0 found
    fingerprint >"$work/found" || return 1
    if ! diff "$1" "$work/found" >"$work/difference"; then
        grep '^[<>]' "$work/difference" | head -6
        faults=1
    fi
    # Not only as before, but also right.
    found=$(sql <<<"select string_agg(relname, ' ' order by relname) from pg_class where relnamespace = 'app'::regnamespace and relkind = 'r' and not (relrowsecurity and relforcerowsecurity)")
    [[ $found == 'migrations personal_access_tokens' ]] || { echo "row security is not forced: $found"; faults=1; }
    for found in medova_app medova_owner; do
        if sql <<<"begin; set local role $found; update app.audit_logs set action = 'forged'; rollback" >/dev/null 2>"$work/refusal"; then
            echo "$found can change the audit"
            faults=1
        elif ! grep -q 'permission denied\|append-only' "$work/refusal"; then
            head -1 "$work/refusal"
            faults=1
        fi
    done
    data decrypt || { echo "what the application encrypted cannot be read"; faults=1; }
    return "$faults"
}

request() { # path, and more for curl: prints the status, and leaves the answer in $work/answer
    curl -sS --noproxy '*' -m 20 -o "$work/answer" -w '%{http_code}' -H 'Accept: application/json' "${@:2}" "http://127.0.0.1:$web/api/v1$1"
}

serve() {
    [[ -z $server ]] || { kill "$server" 2>/dev/null; wait "$server" 2>/dev/null || true; }
    web=$(php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo substr(strrchr(stream_socket_get_name($s, false), ":"), 1);')
    (cd backend/public && exec php -S "127.0.0.1:$web" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php) >>"$work/application.log" 2>&1 9>&- &
    server=$!
    for _ in {1..50}; do
        [[ $(request /health 2>/dev/null) == 200 ]] && return
        sleep 0.1
    done
    return 1
}

check_ready() {
    [[ $(request /ready) == 200 ]] || { cat "$work/answer"; return 1; }
}

check_application() { # Starts, is well, and lets someone in with the password from before.
    serve || { echo "the application does not start"; return 1; }
    check_ready || return 1
    local token
    [[ $(request /auth/login --json "{\"app\":\"patient\",\"login\":\"$patient\",\"password\":\"long enough secret\",\"device_id\":\"01900000-0000-4000-8000-0000000000d1\"}") == 200 ]] || { echo "nobody can log in"; return 1; }
    token=$(php -r 'echo json_decode(stream_get_contents(STDIN))->token;' <"$work/answer")
    [[ $(request /me -H "Authorization: Bearer $token") == 200 ]] || { echo "a patient does not see the own account"; return 1; }
}

faults=0
must_fail() { # name, what it must say, command
    local name=$1 words=$2 output
    if output=$("${@:3}" 2>&1); then
        die "the drill does not notice: $name"
    fi
    grep -q -- "$words" <<<"$output" || { echo "$output" | tail -20 >&2; die "$name: it failed, but not with \"$words\""; }
    faults=$((faults + 1))
    echo "found: $name"
}

# --- A server with data ------------------------------------------------------------------------------------------------------

whole=$(date +%s.%N)
say "A database with fake people"
"${compose[@]}" build -q db
start || die "The database does not start."
"${compose[@]}" exec -T -u postgres db pgbackrest version
"${compose[@]}" exec -T -u postgres db pgbackrest --stanza=medova --log-level-console=warn stanza-create
artisan migrate --force >/dev/null
patient=$(data create)
artisan audit:export
artisan audit:flag

say "Backup"
begin=$(date +%s.%N)
backup | tee "$work/backup.txt"
backup_time=$(seconds "$begin")
grep -q -- '--repo1-retention-full=14 --repo1-retention-full-type=time' "$work/backup.txt" || die "The backups are not kept for 14 days."
[[ $(sql <<<'show archive_timeout') == 5min ]] || die "Changes wait longer than five minutes."
serve || die "The application does not start."
check_ready || die "Not ready before anything has happened."

sleep 1.5 # Moments and backups are told apart by the second.
kept=$(data mark kept)
artisan audit:export
fingerprint >"$work/before-mistake"
moment=$(now)
sleep 1
data lose "$kept"
data mark later >/dev/null
number=$(data later)
artisan audit:export
fingerprint >"$work/after-mistake"
later_moment=$(now)
sleep 1
data mark latest >/dev/null
fingerprint >"$work/end"
archived || die "The changes do not reach the archive."
given_up=$file

# --- Everything is lost ------------------------------------------------------------------------------------------------------

say "The server is lost: database, queue and counters"
for name in db redis; do
    remove container "$("${compose[@]}" ps -aq "$name")"
done
remove volume "${project}_pgdata"
remove volume "${project}_redisdata"
begin=$(date +%s.%N)
restore latest
start || die "The restored database does not start."
restore_time=$(seconds "$begin")
check_database "$work/end" || die "The restored database is not the one that was lost."
artisan audit:verify || die "The audit does not fit its archive."
check_application || die "The application does not work with the restored database."
ready_time=$(seconds "$begin")
echo "All of it is back, and the application works with an empty Redis."

say "Back to the moment before the mistake: $moment"
artisan queue:clear redis --force >/dev/null
stop
begin=$(date +%s.%N)
restore "$moment"
start || die "The database does not start at an earlier moment."
moment_time=$(seconds "$begin")
check_database "$work/before-mistake" || die "The database is not as it was before the mistake."
[[ $(sql <<<"select count(*) from app.users where id = '$kept'") == 1 ]] || die "Who was deleted is not back."
# The archive of the audit has a file from after that moment. It is the only copy of what happened then.
must_fail "an audit archive that is ahead of the database" "which the database does not know" artisan audit:verify
mkdir "$work/audit-from-after"
mv "$work/audit-archive/0000000003_"* "$work/audit-from-after/"
artisan audit:verify || die "The audit does not fit its archive."
check_application || die "The application does not work with the earlier database."
echo "The deleted person is back, and the later one is not there."
tool look.sh "$(aside)" "$moment" >"$work/later" 2>"$work/look.log" || die "The data that was put aside cannot be opened."
for part in "$number |" 'مادة لاحقة' REMOVED withdrawn drill_later; do
    grep -qF "$part" "$work/later" || die "It does not show what came after the moment: $part"
done
! grep -q 'drill_kept\|مادة المثال' "$work/later" || die "It shows what was there before the moment."

say "A new backup, because the older ones belong to a past that ended otherwise"
backup | tail -1

say "That was too early, so a later moment: $later_moment"
sql <<<'delete from app.known_devices' # A change after the restore, where PostgreSQL alone would have stopped.
archived || die "The changes do not reach the archive."
fingerprint >"$work/unwanted"
stop
restore latest # Never started, and then not wanted: the next one must not take the number of its timeline.
unwanted=$(aside)
restore "$later_moment"
start || die "The database does not start at a second moment."
[[ $(choose latest 2>/dev/null | cut -d ' ' -f 2) == 5 ]] || die "Two restores have the same timeline."
check_database "$work/after-mistake" || die "The database is not as it was at the later moment."

say "That was wrong as well, so the data from before both, a backup, and then its end"
stop
restore back "$unwanted"
restore latest # Before it was ever started, and without a backup of it.
start || die "The data from before does not start."
check_database "$work/unwanted" || die "The end is not the data that was put back."
data mark returned >/dev/null
backup | tail -1
fingerprint >"$work/end"
archived || die "The changes do not reach the archive."
must_fail "a timeline that was not in use at the moment" "was not in use at that moment" choose "$moment" 2
must_fail "a timeline that does not exist" "There is no timeline 99" choose latest 99
stop
restore latest
start || die "The end of the data that was put back does not start."
check_database "$work/end" || die "This is not the end of the timeline that was last in use."

say "Back to before the newest backup, and then the end without a backup in between"
stop
restore "$moment"
start || die "The database does not start at an earlier moment."
check_database "$work/before-mistake" || die "The database is not as it was before the mistake."
data mark unsaved >/dev/null
fingerprint >"$work/end"
archived || die "The changes do not reach the archive."
stop
restore latest
start || die "Without a backup of its own the timeline cannot be restored."
check_database "$work/end" || die "This is not the end of that timeline."
backup | tail -1
check_application || die "The application does not work after several restores."
# What only the next restore would find out: the first file of the present timeline, and the file with its history.
present=$(choose latest | cut -d ' ' -f 2)
present=$(printf '%08X' "$present")
first=$(in_backups "ls archive/medova/18-1/${present}00000000 | grep zst | head -1")
in_backups "mv archive/medova/18-1/${present}00000000/$first /tmp/part"
must_fail "a missing first file of a timeline" "$present" gaps
in_backups "mv /tmp/part archive/medova/18-1/${present}00000000/$first"
inside=$(in_backups 'inside=$(ls archive/medova/18-1/*/*.backup | tail -1); ls "${inside%%.*}"-*')
in_backups "mv $inside /tmp/part"
must_fail "a file that the newest backup itself needs" "THE NEW BACKUP CANNOT BE RESTORED" gaps
in_backups "mv /tmp/part $inside"
in_backups "rm archive/medova/18-1/$present.history"
must_fail "a missing history of a timeline" "$present.history is missing" gaps
in_backups "pgbackrest --stanza=medova --log-level-console=off archive-push \"\$PGDATA/pg_wal/$present.history\"" # As in the runbook.
in_backups "rm archive/medova/18-1/*/$given_up-*"
gaps >/dev/null || die "A piece of a past that was given up counts as a gap."

say "Old backups go away after a return to the old data"
sleep 1.5
early=$(now)
sleep 1
data mark goes_on >/dev/null
archived || die "The changes do not reach the archive."
hang STOP
data mark kept_on >/dev/null
switch
switch
data mark kept_on_too >/dev/null
fingerprint >"$work/end"
"${compose[@]}" kill db 2>/dev/null # A crash, with files that were never sent.
restore "$early"
wanted=$(aside)
start || die "The database does not start at an earlier moment."
data mark given_up >/dev/null
backup | tail -1
data mark not_sent >/dev/null
sleep 1
crashed=$(now)
sleep 1
data mark not_sent_either >/dev/null
"${compose[@]}" kill db 2>/dev/null # Its last changes are only on its disk.
restore back "$wanted"
start || die "The data from before does not start."
check_database "$work/end" || die "The data from before is not as it was."
backup | tail -1
gaps || die "Files that waited when the database crashed are not in the archive."
in_backups "pgbackrest --stanza=medova --log-level-console=off --repo1-retention-full-type=count --repo1-retention-full=2 expire"
gaps || die "Files that are needed went away with the old backups."
data mark after_expiry >/dev/null
fingerprint >"$work/end"
archived || die "The changes do not reach the archive."
stop
must_fail "a moment that never reached the archive" "ends before that moment" restore "$crashed"
restore latest
start || die "After old backups went away the database does not start."
check_database "$work/end" || die "After old backups went away the end is something else."

say "Times that mislead: a clock that was ahead, and a disk that hangs"
sleep 1.5
early=$(now)
sleep 1
data mark by_a_wrong_clock >/dev/null
fingerprint >"$work/end"
stop
restore latest
start || die "The database does not start."
# As if the timeline had begun before the last changes of the one before it: so it looks after a clock that was ahead.
present=$(printf '%08X' "$(choose latest 2>/dev/null | cut -d ' ' -f 2)")
history_says() { # since when
    in_backups "file=\$PGDATA/pg_wal/$present.history; sed -i 's/in use since [0-9.]*\$/in use since $1/' \"\$file\"; pgbackrest --stanza=medova --log-level-console=off archive-push \"\$file\""
}
since=$(in_backups "sed -n 's/.*in use since \([0-9.]*\)\$/\1/p' \"\$PGDATA/pg_wal/$present.history\" | tail -1")
history_says "$(sql <<<"select extract(epoch from '$early'::timestamptz) - 0.2")"
stop
must_fail "a moment that a wrong clock puts before its timeline" "The clock of the server was wrong" restore "$early"
start || die "After a restore that was refused the database does not start."
check_database "$work/end" || die "After a restore that was refused the data is not as it was."
history_says "$since"
stop
repository 'cd backup/medova; mv backup.info backup.info.good; mkfifo backup.info'
start || die "The database does not start while the disk of the backups hangs."
[[ $("${compose[@]}" logs --no-log-prefix --since 2m db 2>&1) == *'their disk does not answer'* ]] || die "Nobody says that the disk of the backups hangs."
! "${compose[@]}" exec -T db pgrep pgbackrest || die "What waited for the disk of the backups is still there."
in_backups 'cd backup/medova; mv backup.info.good backup.info'

say "A timeline that the archive does not know of, and data that was put back by hand"
highest() { choose latest 2>/dev/null | cut -d ' ' -f 2; }
number=$(highest)
stop
repository "chmod a-w archive/medova/18-1"
restore latest 2>&1 | tee "$work/not-sent.txt" | tail -8
repository "chmod u+w archive/medova/18-1"
grep -q 'THE BACKUPS DO NOT KNOW' "$work/not-sent.txt" || die "Nobody says that the new timeline is not in the archive."
restore latest
start || die "After two restores the database does not start."
(($(highest) == number + 2)) || die "A timeline has the number of one that is not in the archive."
check_database "$work/end" || die "After two restores it is not the same database."
stop
by_hand=$(aside)
in_data() { "${compose[@]}" run -T --rm --no-deps db bash -euc "cd /var/lib/postgresql/18; $1" 2>/dev/null; }
in_data "mv docker before-restore-20200101T000000Z; mv $by_hand docker"
must_fail "data that was put back by hand" "" start
must_fail "data that was put back by hand, by the log" "put here by hand" log_of_database
restore back current
start || die "Data that was put back by hand does not start with a timeline of its own."
check_database "$work/end" || die "Data that was put back by hand is not as it was."
stop
must_fail "a return that is killed" "" cut_off KILL 'Reading the archive' back before-restore-20200101T000000Z
must_fail "a return that is stopped" "the data is as it was before" cut_off TERM 'Reading the archive' back before-restore-20200101T000000Z
start || die "After a return that was cut off the database does not start."
check_database "$work/end" || die "After a return that was cut off it is not the same database."
stop
restore back before-restore-20200101T000000Z || die "What was cut off cannot be put back any more."
start || die "What was once cut off does not start."
check_database "$work/end" || die "What was once cut off is not as it was."
backup | tail -1
serve || die "The application does not start."

# --- Broken on purpose -------------------------------------------------------------------------------------------------------

say "Would anyone notice?"
status() { sql <<<'select covers from app.backup_status'; }
wait_for_archive() { # t|f
    for _ in {1..400}; do
        [[ $(sql <<<'select app.wal_archiving()') != "$1" ]] || return 0
        sleep 0.2
    done
    return 1
}
other_key() { APP_KEY=base64:$(openssl rand -base64 32) check_database "$work/end"; }

stranger=$(docker create redis:8)
unlabelled() { remove container "$stranger"; }
must_fail "a container without the label" "REFUSED" unlabelled
docker inspect "$stranger" >/dev/null || die "The container without the label is gone."
docker rm -v "$stranger" >/dev/null
stranger=

artisan audit:export # Goes on after the restore.
data mark last >/dev/null
artisan audit:export
artisan audit:verify || die "The audit does not go on after a restore."
fingerprint >"$work/end"
archived || die "The changes do not reach the archive."
last=$(status)

hang STOP
sql <<<"select pg_logical_emit_message(true, 'drill', ''), pg_switch_wal()" >/dev/null
check_ready || die "A file that has only just begun to wait counts as a fault."
"${compose[@]}" exec -T -u postgres db bash -c 'touch -d "11 minutes ago" "$PGDATA"/pg_wal/archive_status/*.ready'
must_fail "an archive that hangs, in /ready" '"wal_archiving":"failed"' check_ready
hang CONT
wait_for_archive t || die "The archive does not go on after it was held up."

"${compose[@]}" exec -T -d -u postgres db flock /tmp/medova-backup.lock sleep 3
sleep 1
must_fail "two backups at once" "Another backup is at work" backup
sleep 3

in_backups 'mv archive away'
sql <<<"select pg_logical_emit_message(true, 'drill', ''), pg_switch_wal()" >/dev/null
wait_for_archive f || die "The database does not say that its archive fails."
must_fail "an archive that cannot be reached, in /ready" '"wal_archiving":"failed"' check_ready
must_fail "an archive that cannot be reached, in the backup" "Changes do not reach the archive" backup
in_backups 'rm -rf archive; mv away archive'
wait_for_archive t || die "The archive does not go on by itself."

in_backups 'cp backup/medova/latest/bundle/1 /tmp/good; readlink -f backup/medova/latest/bundle/1 >/tmp/where; printf broken | dd of=backup/medova/latest/bundle/1 bs=1 seek=60000 conv=notrunc status=none'
must_fail "a damaged backup, in the next backup" "missing or damaged" backup
in_backups 'cp /tmp/good "$(cat /tmp/where)"; piece=$(ls archive/medova/18-1/*/* | grep zst | tail -2 | head -1); echo "$piece" >/tmp/where; mv "$piece" /tmp/piece'
must_fail "a missing piece of the archive, in the next backup" "Changes are missing in the archive" backup
in_backups 'mv /tmp/piece "$(cat /tmp/where)"'
sql <<<"\\connect postgres
create table drill_page as select n from generate_series(1, 1000) n; checkpoint"
"${compose[@]}" exec -T -u postgres db bash -euc 'page=$PGDATA/$(psql -qAtX -d postgres -c "select pg_relation_filepath('"'drill_page'"')"); printf broken | dd of="$page" bs=1 seek=9000 conv=notrunc status=none'
last_good=$(choose latest)
must_fail "a damaged page of the database, in the backup" "has damaged pages" backup
[[ $(choose latest) == "${last_good%% *} "* ]] || die "A backup with damaged pages would be restored."
sql <<<"\\connect postgres
drop table drill_page"
[[ $(status) == "$last" ]] || die "A backup with a fault counts as a good one."
backup >/dev/null || die "All is repaired, and still there is no backup."
[[ $(status) > "$last" ]] || die "The database did not learn of the good backup."

must_fail "a restore over a running database" "is running" restore latest
fingerprint >"$work/end"
stop
must_fail "a restore over a database that is only starting" "is running, or starting" tool ../../bin/env bash -c 'printf "#!/bin/sh\nexit 1" >/usr/local/bin/pg_isready && chmod +x /usr/local/bin/pg_isready && /opt/medova-backup/restore.sh latest'
must_fail "a moment without its zone" "with its zone" restore '2027-01-31 14:05:00'
options=(-e PGBACKREST_REPO1_CIPHER_PASS=wrong)
must_fail "the wrong key for the backups" "Is this their key" restore latest
options=()
must_fail "a restore that is stopped" "the data is as it was before" cut_off TERM 'restore backup set' latest
must_fail "a restore whose window is closed" "the data is as it was before" cut_off HUP 'restore backup set' latest
must_fail "a restore that is killed" "" cut_off KILL 'restore backup set' latest
must_fail "a database after such a restore" "" start
must_fail "a database after such a restore, by its log" "a restore was cut off" log_of_database
[[ $(restore back) == *'The data from before it is back'* ]] || die "After a restore that was killed the data does not come back."
start || die "After restores that were cut off, the old data does not work."
check_database "$work/end" || die "After restores that were cut off, the old data is not as it was."
stop
repository 'printf broken | dd of=backup/medova/latest/bundle/1 bs=1 seek=60000 conv=notrunc status=none'
must_fail "a damaged backup, in the restore" "FAILED: nothing was restored" restore latest
options=(-e "MEDOVA_BACKUP=$(repository 'ls backup/medova | grep "F$" | tail -3 | head -1')") # The one between them has the damaged page.
restore latest >"$work/restore.log" 2>&1 || die "The backup before a damaged one does not help."
options=()
start || die "The database does not start from an older backup."
check_database "$work/end" || die "From an older backup it is not the same database."

backup >/dev/null 2>&1 || true # A good one, though the damaged one is still there.
data mark between >/dev/null
archived || die "The changes do not reach the archive."
data mark also_lost >/dev/null
fingerprint >"$work/end"
stop
repository "mkdir aside; mv archive/medova/18-1/*/$file-* aside/"
must_fail "a missing piece of the archive, in the restore" "NOT EVERYTHING IS HERE" restore latest
repository "mv aside/* archive/medova/18-1/${file:0:16}/; rmdir aside"
restore back "$(aside)" >/dev/null 2>&1
start || die "After a restore without all changes the data from before does not start."
check_database "$work/end" || die "After a restore without all changes the data from before is not as it was."
data mark lost >/dev/null
fingerprint >"$work/end"
archived || die "The changes do not reach the archive."
stop
repository "for name in archive/medova/18-1/${file:0:16}/*; do [[ \${name##*/} < $file ]] || rm \"\$name\"; done"
restore latest >"$work/restore.log" 2>&1 || die "Without the end of the archive nothing can be restored."
start || die "Without the end of the archive the database does not start."
must_fail "a missing end of the archive, by the rows" "rows users" check_database "$work/end"
fingerprint >"$work/end"
check_database "$work/end" || die "The database is not whole."

must_fail "another APP_KEY" "encrypted cannot be read" other_key
broken() { # name, what it must say, the change, and the way back
    sql <<<"$3"
    must_fail "$1" "$2" check_database "$work/end"
    sql <<<"$4"
    check_database "$work/end" || die "The drill cannot take back: $1"
}
broken "row security that is not forced" "not forced: consents" 'alter table app.consents no force row level security' 'alter table app.consents force row level security'
broken "a trigger that is off" "append_only: D" 'alter table app.audit_logs disable trigger user' 'alter table app.audit_logs enable trigger user'
broken "a right too many" "medova_app can change the audit" 'grant update on app.audit_logs to medova_app; alter table app.audit_logs disable trigger user' 'revoke update on app.audit_logs from medova_app; alter table app.audit_logs enable trigger user'
sql <<<'delete from app.known_devices'
must_fail "missing rows" "rows known_devices" check_database "$work/end"

# --- What it was like --------------------------------------------------------------------------------------------------------

say "Drill passed: $faults faults were found, as they should be"
size=$(sql <<<'select pg_size_pretty(sum(pg_database_size(oid))) from pg_database')
echo "Databases: $size, all of them. A small one with fake data: a real one takes longer."
echo "Backup with all checks: $backup_time s"
echo "Everything lost, until the database takes changes: $restore_time s; until the application was checked: $ready_time s"
echo "Back to an earlier moment: $moment_time s"
echo "The whole drill: $(seconds "$whole") s"
