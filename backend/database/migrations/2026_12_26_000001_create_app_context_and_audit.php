<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Set by App\Modules\Shared\Actor for one transaction. PostgreSQL leaves an empty text, not null, afterwards.
            create or replace function app.current_user_id() returns uuid
                language sql stable parallel safe
                as $$ select nullif(current_setting('app.user_id', true), '')::uuid $$;

            create or replace function app.current_organization_id() returns uuid
                language sql stable parallel safe
                as $$ select nullif(current_setting('app.organization_id', true), '')::uuid $$;

            grant execute on function app.current_user_id(), app.current_organization_id() to medova_app;

            -- action, subject_type and reason must be constants in the code, never input: the pattern keeps out
            -- free text, but would accept a username.
            -- No foreign keys: an entry must outlive whatever it describes.
            -- Two limits of this table: medova_app can name any actor by SQL, and the owner can remove the
            -- triggers. The protection against both is the copy kept off the server.
            create table app.audit_logs (
                id uuid primary key,
                occurred_at timestamptz not null,
                actor_user_id uuid,
                organization_id uuid,
                action text not null check (action ~ '^[a-z][a-z0-9_]{2,63}$'),
                patient_id uuid,
                subject_type text check (subject_type ~ '^[a-z][a-z0-9_]{2,63}$'),
                subject_id uuid,
                outcome text not null check (outcome in ('allowed', 'denied')),
                reason text check (reason ~ '^[a-z][a-z0-9_]{2,63}$'),
                ip inet,
                request_id uuid not null,
                check ((outcome = 'denied') = (reason is not null)),
                check (subject_id is null or subject_type is not null)
            );

            create index audit_logs_patient on app.audit_logs (patient_id, occurred_at) where patient_id is not null;
            create index audit_logs_actor on app.audit_logs (actor_user_id, occurred_at) where actor_user_id is not null;
            create index audit_logs_export on app.audit_logs (occurred_at, id);

            create or replace function app.stamp_audit_log() returns trigger
                language plpgsql
                as $$
                begin
                    new.id := uuidv7();
                    new.occurred_at := clock_timestamp();
                    new.actor_user_id := app.current_user_id();
                    new.organization_id := app.current_organization_id();
                    return new;
                end $$;

            create trigger stamp before insert on app.audit_logs
                for each row execute function app.stamp_audit_log();

            create or replace function app.refuse_audit_change() returns trigger
                language plpgsql
                as $$
                begin
                    raise exception 'audit_logs is append-only' using errcode = 'insufficient_privilege';
                end $$;

            -- Per statement: a row trigger never fires for truncate, or when row security hides every row.
            create trigger append_only before update or delete or truncate on app.audit_logs
                for each statement execute function app.refuse_audit_change();

            alter table app.audit_logs enable row level security;
            alter table app.audit_logs force row level security;
            grant insert on app.audit_logs to medova_app;

            -- The stamp trigger has already replaced whatever the caller said about who and when.
            create policy audit_logs_insert on app.audit_logs for insert to medova_app with check (true);
            -- The owner reads, for the export and for functions that show a patient their own access log.
            create policy audit_logs_owner_read on app.audit_logs for select to current_user using (true);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop table app.audit_logs;
            drop function app.stamp_audit_log(), app.refuse_audit_change(), app.current_user_id(), app.current_organization_id();
            SQL);
    }
};
