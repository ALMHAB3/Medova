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

            -- Whether changes reach the archive as they are made. False if it is off, or if the last try failed: PostgreSQL then keeps
            -- the files and tries again without end, until the disk is full.
            create or replace function app.wal_archiving() returns boolean
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select current_setting('archive_command') not in ('', '(disabled)')
                        and coalesce(last_failed_time, '-infinity') <= coalesce(last_archived_time, '-infinity') from pg_stat_archiver
                $$;

            revoke execute on function app.backup_age(), app.wal_archiving() from public;
            grant execute on function app.backup_age(), app.wal_archiving() to medova_app;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('drop function app.backup_age(), app.wal_archiving(); drop table app.backup_status;');
    }
};
