<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- The last backup that was made and then read back without a fault: everything until this moment is in it. Only
            -- infra/backup/backup.sh writes it, as the superuser on the database server, so the application needs no way to the
            -- backups and cannot say that there is one.
            create table app.backup_status (
                one boolean primary key default true check (one),
                covers timestamptz not null
            );
            alter table app.backup_status enable row level security;
            alter table app.backup_status force row level security;
            create policy backup_status_functions on app.backup_status to current_user using (true) with check (true);

            -- For the readiness check, as app.audit_ages(). Null without any backup.
            create or replace function app.backup_age() returns integer
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$ select extract(epoch from clock_timestamp() - covers)::integer from app.backup_status $$;

            -- Whether changes reach the archive as they are made. False if it is off, if the last try failed, or if a file has been
            -- waiting for ten minutes because the try hangs: PostgreSQL then keeps the files until the disk is full. Where nothing
            -- changes no file waits. The grant for the list of files is in infra/postgres/database.sql.
            create or replace function app.wal_archiving() returns boolean
                language plpgsql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    return current_setting('archive_command') not in ('', '(disabled)')
                        and (select coalesce(last_failed_time, '-infinity') <= coalesce(last_archived_time, '-infinity') from pg_stat_archiver)
                        and not exists (select from pg_ls_archive_statusdir() where name like '%.ready' and modification < clock_timestamp() - interval '10 minutes');
                exception when insufficient_privilege then
                    return false; -- A database from before the grant. Nobody can tell, so all is not well.
                end $$;

            revoke execute on function app.backup_age(), app.wal_archiving() from public;
            grant execute on function app.backup_age(), app.wal_archiving() to medova_app;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('drop function app.backup_age(), app.wal_archiving(); drop table app.backup_status;');
    }
};
