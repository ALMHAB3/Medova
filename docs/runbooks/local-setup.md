# Local setup

You need Docker with Compose, PHP 8.3 with `intl`, `pcntl` (for the tests), `pdo_pgsql`, `redis`, `sodium` and `zlib`, and Composer 2.

## First time

From the repository root:

```sh
infra/dev-env.sh                # writes .env and backend/.env with random passwords
docker compose up -d --wait     # PostgreSQL on 127.0.0.1:54329, Redis on 127.0.0.1:63799
cd backend
composer install
php artisan migrate
php artisan serve               # http://127.0.0.1:8000/api/v1/health
```

Both `.env` files are ignored by Git. Never commit them, and use fake data only: the repository is public.

Notices, recovery codes and the invitations of managers and their staff are sent by a queue worker, so keep one running in a second terminal: `php artisan queue:work`. Locally every message goes to `backend/storage/app/private/dev-codes.log`.

## First administrator

Staff are invited by someone, so the first administrator is made on the server, in production too:

```sh
php artisan medova:create-administrator
```

It asks for everything at the terminal, shows no password, and works only while there is no administrator. The phone counts as verified because you vouch for it, so type your own. Then log in with `app: staff` and set up two-factor at once: until that is done, the password alone is enough.

**Appoint a second administrator before launch.** An administrator who loses the authenticator and the recovery codes is reset by another one. If there is no other, the way back is the server:

```sh
php artisan medova:restore-administrator
```

It asks for the phone of an existing administrator and a new password twice, removes the authenticator and ends all sessions. A notice goes to the administrator's contacts, and the audit has an entry. Log in and set up two-factor at once. It makes nobody an administrator: for any other phone it changes nothing.

## Checks

From `backend/`, the same checks CI runs:

```sh
composer validate --strict
composer audit
vendor/bin/pint --test
php artisan test
```

All tests take about three minutes. While you work, run the part that you change, one part at a time, because they share the database `medova_test`:

```sh
php artisan test --testsuite=Accounts
php artisan test --testsuite=Organizations    # with Platform
php artisan test --testsuite=Records
php artisan test --testsuite=General          # everything else, also the rules for the whole catalog and who may do what
php artisan test --testsuite=Unit
```

A new route, or a new kind of person, must be added to the table in `tests/Feature/PermissionMatrixTest.php`; that test alone takes about half a minute. It must also be described in `backend/openapi.yaml`, with every error code: all tests hold the answers they get against that file. `tests/Feature/IncidentPageTest.php` runs the SQL of [incident.md](incident.md) from the page itself.

`php artisan test --parallel` does not work here: every process would need its own database, and only the superuser can make one with the right roles.

## Databases and roles

| Name | Use |
|---|---|
| `medova` | development database |
| `medova_test` | tests only; wiped on each run |
| `medova_owner` | owns both databases, runs migrations (connection `pgsql_owner`) |
| `medova_app` | runs the application (connection `pgsql`); owns nothing, cannot bypass row-level security |
| `medova_audit` | the commands `audit:*` only (connection `pgsql_audit`); reads no table, and has functions that `medova_app` does not have |

`php artisan migrate` and the other migration commands use `pgsql_owner` by themselves. `medova_app` gets no access by default, so each migration must grant exactly what its table or function needs. Seeders always run as `medova_app`.

In production, give the running application only `DB_PASSWORD`; its role, `medova_app`, is fixed in the code. Set `DB_OWNER_USERNAME` and `DB_OWNER_PASSWORD` only for the migration step, and `DB_AUDIT_PASSWORD` and `AUDIT_ARCHIVE_KEY` only for the scheduler, which needs `DB_PASSWORD` too. A missing value makes the connection fail; it never falls back to the other role.

`medova_app` works under time limits (`server_options` in `backend/config/database.php`): 10 seconds for a transaction, a statement and the wait for a lock, 5 seconds for a transaction that does nothing. They hold for requests, queued jobs and commands; a request that meets one gets a 503 `unavailable`, and nothing of it is saved. `medova_owner` has none, so migrations are not cut off. A pooler between the application and PostgreSQL must pass these settings on.

## Audit copy and alerts

The scheduler runs these. Locally run them by hand, or keep `php artisan schedule:work` open.

| Command | When | What it does |
|---|---|---|
| `php artisan audit:export` | every 15 minutes | copies new audit entries into encrypted files in `AUDIT_ARCHIVE_PATH` |
| `php artisan audit:flag` | every 5 minutes | raises an alert for more than 30 patients' records, or 10 refused tries, by one person in an hour |
| `php artisan audit:verify` | every week, and after a restore | checks every file against the chain, the key and the database |

A setup from before the role `medova_audit` gets the role, the passwords, the key and the path with `infra/add-audit-role.sh`, before `php artisan migrate`. It keeps the data, and may run again.

**The key.** `AUDIT_ARCHIVE_KEY` is 32 random bytes (`echo "base64:$(openssl rand -base64 32)"`), and never `APP_KEY`. Whoever loses it loses every copy, so keep it off the server as well. To change it, put the old one into `AUDIT_ARCHIVE_PREVIOUS_KEYS`; each file says which key it needs.

**Never one configuration for all.** `php artisan config:cache` writes `DB_AUDIT_PASSWORD` and `AUDIT_ARCHIVE_KEY` in plain text into `bootstrap/cache/config.php`. If the web server reads that file, whoever takes over the application can read the whole audit and its copies. So on a real server the scheduler and the web server (with the queue workers) each have their own environment and their own cache, best in separate releases or containers under separate users, or with `APP_CONFIG_CACHE` set to a different path for each. The web server's environment has neither value. Locally both are in `backend/.env`; do not cache there.

**The directory.** The export makes `AUDIT_ARCHIVE_PATH` for its own user alone (0700) and refuses one that others can open. `audit:verify` changes nothing and also works on a read-only copy.

**If a command fails**, the log says `Audit not exported` or `Audit archive not verified` with the file, and nothing is lost: the next run goes on from the same place. Look closer at these:

- *"is not in the archive"*: `AUDIT_ARCHIVE_PATH` is wrong or its disk is missing. If the archive is really lost, the database still has every entry: with an empty directory, run as `medova_owner` `delete from app.audit_progress where task = 'export'`, and the next export begins again with the first entry.
- *"has file …, which the database does not know"*: the database was restored from an older backup. The later files hold entries that it has lost. **Move them to a safe place, never delete them**, and the export goes on from the last file that both have.
- *"the position in the audit is ahead of this database"*: the database was loaded from a dump into a new server, where transactions are counted from the beginning. Restore a physical backup instead.
- *"does not have the same entries as the database"* or *"was changed"*: someone changed the audit or the archive. Copy both before anything else.
- The age in `select * from app.audit_ages()` grows although the runs succeed: something holds the lock of the command (`select pid, usename, application_name from pg_locks join pg_stat_activity using (pid) where locktype = 'advisory'`), or a transaction has been open for that long, also in another database of the same server. Find it with `select pid, datname, usename, xact_start from pg_stat_activity where backend_xid is not null order by xact_start`.

**Not done:** the archive is a directory on the same server. Whoever takes over the server can delete it. A copy elsewhere that cannot be changed needs real hosting. Also open: how long the audit and its copies are kept.

## Backups

Locally there are none, so `curl http://127.0.0.1:8000/api/v1/ready` says 503 with `wal_archiving` and `last_backup_age_seconds` failed: that is right. Backups, restoring and what `/ready` means are in [backup-restore.md](backup-restore.md) (Arabic).

`infra/backup/restore-drill.sh` proves that a lost database comes back. It makes a server of its own, needs about five minutes, and leaves `medova-foundation` alone. Run it after a change in `infra/` or the migrations; GitHub does too. If your machine builds images only through a proxy, name a Compose file with your build settings in `MEDOVA_DRILL_COMPOSE`.

The image has pgBackRest since then: `docker compose build db` renews an older one, and no data is lost. A database from before 2026-12-28 also needs this once, or `wal_archiving` stays failed even with an archive:

```sh
docker compose exec -T -u postgres db psql -d medova -c 'grant execute on function pg_ls_archive_statusdir() to medova_owner'
```

## If something bad happens

What to do about a stolen account, a lost phone or a break-in is in [incident.md](incident.md) (Arabic).

## Start again from empty

This deletes the local databases, and moves the copy of their audit away: the new database does not know it, and `audit:export` would refuse. The roles and passwords are created only when the volume is empty, so do this after changing `.env` or `infra/postgres/`.

```sh
docker compose down --volumes
archive=$(sed -n 's/^AUDIT_ARCHIVE_PATH=//p' backend/.env)
[ ! -d "$archive" ] || mv "$archive" "$archive-old-$(date +%Y%m%d-%H%M%S)"
docker compose up -d --wait --build
cd backend && php artisan migrate
```

If tests stop with "Tests must use medova_test", run `php artisan config:clear`.
