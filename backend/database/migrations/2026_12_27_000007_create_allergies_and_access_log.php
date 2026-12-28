<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- THE rule for who may open which part of a patient's record, for the current user in the current institution. The
            -- consent of the patient opens every part. What will open a part without it belongs here: the allergies for the doctor
            -- of a confirmed appointment, and the basics in an emergency. But app.open_record takes the end of the access from
            -- the consents alone, and gives null without one, which is a refusal: such a rule needs an end there too. A new
            -- part is added to the list.
            create or replace function app.may_open_record(p_patient_id uuid, p_part text) returns boolean
                language plpgsql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    if p_part is null or p_part not in ('allergies') then
                        raise exception 'the record has no such part' using errcode = 'invalid_parameter_value';
                    end if;
                    return app.has_active_consent(p_patient_id);
                end $$;

            -- Until when the record is open, or null. Notes for this transaction which part of whose record it is, which
            -- app.require_record asks. A revocation waits until this transaction has ended: once the patient reads "revoked",
            -- nothing is still being read or written. Take no lock on the patient after this one.
            create or replace function app.open_record(p_patient_id uuid, p_part text) returns timestamptz
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                declare
                    until timestamptz;
                begin
                    if current_setting('transaction_isolation') <> 'read committed' then
                        raise exception 'after waiting for a lock the latest must be read' using errcode = 'feature_not_supported';
                    end if;
                    perform pg_advisory_xact_lock_shared(app.record_lock(p_patient_id, app.current_user_id(), app.current_organization_id()));
                    if not app.may_open_record(p_patient_id, p_part) then
                        return null;
                    end if;
                    select max(expires_at) into until from app.consents
                    where patient_id = p_patient_id and doctor_user_id = app.current_user_id() and organization_id = app.current_organization_id()
                        and revoked_at is null and app.doctor_is_at_work(membership_id);
                    perform set_config('app.open_record', p_patient_id || ':' || p_part, true);
                    return until;
                end $$;

            -- Whose rows of a medical table the functions below may touch: the own ones, and those of the record that is open.
            -- The note alone is not enough, because the application could write it. Without an actor it is the owner, at a
            -- migration, a backup or a drill.
            create or replace function app.record_row(p_patient_id uuid, p_part text) returns boolean
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select app.current_user_id() is null
                        or exists (select from app.patients where id = p_patient_id and user_id = app.current_user_id())
                        or (current_setting('app.open_record', true) = p_patient_id || ':' || p_part and app.may_open_record(p_patient_id, p_part))
                $$;

            -- The first line of every function that the application calls to read or write a medical table. It has no right on the
            -- tables themselves: row security would answer a query for a record that nobody opened with an empty list, which reads
            -- as "nothing is recorded". It cannot raise an error instead, because it is not asked at all when there is no row, and
            -- may be asked about rows of others before the filter.
            create or replace function app.require_record(p_patient_id uuid, p_part text) returns void
                language plpgsql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    perform app.may_open_record(p_patient_id, p_part); -- Refuses an unknown part.
                    if app.current_user_id() is null or app.record_row(p_patient_id, p_part) is not true then
                        raise exception 'the record is not open' using errcode = 'MR001';
                    end if;
                end $$;

            -- Why it is closed, from the own consents only. An unknown patient and one of someone else are both 'no_consent'.
            create or replace function app.record_refusal(p_patient_id uuid) returns text
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select case when not app.has_organization_role(app.current_organization_id(), '{doctor}') then 'not_staff_here' else coalesce((
                        select case when revoked_at is not null then 'consent_revoked' when expires_at <= clock_timestamp() then 'consent_expired'
                            else 'consent_ended' end -- With the membership: the doctor left and was added again.
                        from app.consents
                        where patient_id = p_patient_id and doctor_user_id = app.current_user_id() and organization_id = app.current_organization_id()
                        order by granted_at desc, id desc limit 1
                    ), 'no_consent') end
                $$;

            -- An allergy, or that none is known, which is not the same as no entry at all. Never deleted or rewritten. Its author
            -- withdraws it, and a statement that none is known also ends with the first allergy, whoever adds that. The names are
            -- copies from that moment.
            create table app.allergies (
                id uuid primary key default uuidv7(),
                patient_id uuid not null references app.patients (id),
                kind text not null check (kind in ('allergy', 'none_known')),
                substance text check (char_length(substance) between 2 and 120 and substance !~ '^[[:space:]\u00A0]*$'),
                reaction text check (char_length(reaction) between 2 and 300 and reaction !~ '^[[:space:]\u00A0]*$'),
                source text not null check (source in ('patient', 'doctor')),
                recorded_by uuid not null references app.users (id),
                organization_id uuid references app.organizations (id),
                author_name text,
                organization_name text,
                recorded_at timestamptz not null,
                withdrawn_at timestamptz,
                withdrawn_by uuid references app.users (id),
                withdrawn_source text check (withdrawn_source in ('patient', 'doctor')),
                check (case kind when 'allergy' then substance is not null else num_nonnulls(substance, reaction) = 0 end),
                check (num_nonnulls(organization_id, author_name, organization_name) = case source when 'doctor' then 3 else 0 end)
            );
            -- For each author: what one confirmed must stay when another withdraws the own entry.
            create unique index allergies_active on app.allergies
                (patient_id, recorded_by, kind, app.comparable_name(coalesce(substance, '')), app.comparable_name(coalesce(reaction, ''))) where withdrawn_at is null;
            create index allergies_patient on app.allergies (patient_id, id);

            -- Who and when come from here, not from the application. Changes of one patient's allergies come one after another.
            create or replace function app.stamp_allergy() returns trigger
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    if current_setting('transaction_isolation') <> 'read committed' then
                        raise exception 'after waiting for a lock the latest must be read' using errcode = 'feature_not_supported';
                    end if;
                    perform pg_advisory_xact_lock(hashtextextended('allergies:' || new.patient_id, 0));
                    new.recorded_by := app.current_user_id();
                    new.recorded_at := clock_timestamp();
                    if exists (select from app.patients where id = new.patient_id and user_id = app.current_user_id()) then
                        new.source := 'patient';
                    else
                        new.source := 'doctor';
                        new.organization_id := app.current_organization_id();
                        select m.full_name, o.name into new.author_name, new.organization_name
                        from app.staff_memberships m join app.organizations o on o.id = m.organization_id
                        where m.organization_id = new.organization_id and m.user_id = new.recorded_by and m.role = 'doctor' and m.ended_at is null;
                    end if;
                    return new;
                end $$;
            create trigger stamp before insert on app.allergies for each row execute function app.stamp_allergy();

            -- "None known" never stands beside an allergy.
            create or replace function app.settle_allergies() returns trigger
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    if new.kind = 'allergy' then
                        update app.allergies set withdrawn_at = clock_timestamp() where patient_id = new.patient_id and kind = 'none_known' and withdrawn_at is null;
                    elsif exists (select from app.allergies where patient_id = new.patient_id and kind = 'allergy' and withdrawn_at is null) then
                        raise exception 'allergies are recorded' using errcode = 'AL001';
                    end if;
                    if new.source = 'patient' and (select count(*) > 100 from app.allergies where patient_id = new.patient_id and source = 'patient' and withdrawn_at is null) then
                        raise exception 'too many entries of the patient' using errcode = 'AL002';
                    end if;
                    return null;
                end $$;
            create trigger settle after insert on app.allergies for each row execute function app.settle_allergies();

            create or replace function app.keep_allergy() returns trigger
                language plpgsql
                as $$
                begin
                    if old.withdrawn_at is not null or new.withdrawn_at is null
                        or to_jsonb(old) - '{withdrawn_at,withdrawn_by,withdrawn_source}'::text[] <> to_jsonb(new) - '{withdrawn_at,withdrawn_by,withdrawn_source}'::text[] then
                        raise exception 'an entry can only be withdrawn, and once' using errcode = 'insufficient_privilege';
                    end if;
                    new.withdrawn_at := clock_timestamp();
                    new.withdrawn_by := app.current_user_id();
                    new.withdrawn_source := case when new.withdrawn_by is null then null
                        when exists (select from app.patients where id = new.patient_id and user_id = new.withdrawn_by) then 'patient' else 'doctor' end;
                    return new;
                end $$;
            create trigger keep before update on app.allergies for each row execute function app.keep_allergy();

            create or replace function app.refuse_removal() returns trigger
                language plpgsql
                as $$
                begin
                    raise exception 'medical entries are never deleted' using errcode = 'insufficient_privilege';
                end $$;
            create trigger never_deleted before delete or truncate on app.allergies for each statement execute function app.refuse_removal();

            alter table app.allergies enable row level security;
            alter table app.allergies force row level security;
            -- The only policy: the application has no right on the table, and its functions run as the owner. If one of them forgot
            -- the patient in its query, this would still keep the others out.
            create policy allergies_record on app.allergies to current_user using (app.record_row(patient_id, 'allergies')) with check (app.record_row(patient_id, 'allergies'));

            create or replace function app.allergies_of(p_patient_id uuid) returns setof app.allergies
                language plpgsql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    perform app.require_record(p_patient_id, 'allergies');
                    return query select * from app.allergies where patient_id = p_patient_id;
                end $$;

            create or replace function app.add_allergy(p_patient_id uuid, p_kind text, p_substance text, p_reaction text) returns uuid
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                declare
                    added uuid;
                begin
                    perform app.require_record(p_patient_id, 'allergies');
                    insert into app.allergies (patient_id, kind, substance, reaction) values (p_patient_id, p_kind, p_substance, p_reaction) returning id into added;
                    return added;
                end $$;

            -- Whether this call withdrew it: an own entry that was active. The lock comes before that on the row, as when an
            -- allergy is added, or the two could wait for each other.
            create or replace function app.withdraw_allergy(p_patient_id uuid, p_id uuid) returns boolean
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    perform app.require_record(p_patient_id, 'allergies');
                    perform pg_advisory_xact_lock(hashtextextended('allergies:' || p_patient_id, 0));
                    update app.allergies set withdrawn_at = clock_timestamp()
                    where id = p_id and patient_id = p_patient_id and recorded_by = app.current_user_id() and withdrawn_at is null;
                    return found;
                end $$;

            -- Who looked, under the names of that moment. Only entries about a patient's record have them.
            alter table app.audit_logs add column actor_name text, add column organization_name text;
            create index audit_logs_record on app.audit_logs (patient_id, id) where subject_type = 'patient' and outcome = 'allowed';

            create or replace function app.stamp_audit_log() returns trigger
                language plpgsql
                as $$
                begin
                    new.id := uuidv7();
                    new.occurred_at := clock_timestamp();
                    new.actor_user_id := app.current_user_id();
                    new.organization_id := app.current_organization_id();
                    new.actor_name := null;
                    new.organization_name := null;
                    return new;
                end $$;

            -- An entry with the subject 'patient' is about that patient's record. The application does not learn whether there
            -- is such a patient: a refused try at nobody's record keeps what was tried as its subject, and has no patient. The
            -- name also of someone removed a moment ago.
            create or replace function app.stamp_record_audit() returns trigger
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    select id into new.patient_id from app.patients where id = new.subject_id;
                    if new.patient_id is null and (new.outcome = 'allowed' or new.subject_id is null) then
                        raise exception 'the audit names no such patient' using errcode = 'foreign_key_violation';
                    end if;
                    select name into new.organization_name from app.organizations where id = new.organization_id;
                    select full_name into new.actor_name from app.staff_memberships
                    where organization_id = new.organization_id and user_id = new.actor_user_id
                    order by ended_at is null desc, id desc limit 1;
                    return new;
                end $$;
            create trigger stamp_record before insert on app.audit_logs
                for each row when (new.subject_type = 'patient') execute function app.stamp_record_audit();

            -- What others have seen or changed in the current user's record, the newest first. By id, which is made in the order
            -- of time and is never the same twice.
            create or replace function app.my_access_log(p_before uuid, p_size integer)
                returns table (id uuid, occurred_at timestamptz, doctor_name text, organization text, action text)
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select a.id, a.occurred_at, a.actor_name, a.organization_name, a.action
                    from app.patients p join app.audit_logs a on a.patient_id = p.id
                    where p.user_id = app.current_user_id() and a.subject_type = 'patient' and a.outcome = 'allowed'
                        and a.actor_user_id is distinct from p.user_id and (p_before is null or a.id < p_before)
                    order by a.id desc limit p_size
                $$;

            revoke execute on function app.may_open_record(uuid, text), app.open_record(uuid, text), app.record_row(uuid, text), app.require_record(uuid, text),
                app.record_refusal(uuid), app.allergies_of(uuid), app.add_allergy(uuid, text, text, text), app.withdraw_allergy(uuid, uuid), app.stamp_allergy(),
                app.settle_allergies(), app.stamp_record_audit(), app.my_access_log(uuid, integer) from public;
            grant execute on function app.may_open_record(uuid, text), app.open_record(uuid, text), app.record_refusal(uuid),
                app.allergies_of(uuid), app.add_allergy(uuid, text, text, text), app.withdraw_allergy(uuid, uuid),
                app.my_access_log(uuid, integer) to medova_app;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger stamp_record on app.audit_logs;
            drop index app.audit_logs_record;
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
            alter table app.audit_logs drop column actor_name, drop column organization_name;
            drop function app.allergies_of(uuid), app.add_allergy(uuid, text, text, text), app.withdraw_allergy(uuid, uuid), app.require_record(uuid, text);
            drop table app.allergies;
            drop function app.record_row(uuid, text);
            drop function app.my_access_log(uuid, integer), app.stamp_record_audit(), app.refuse_removal(), app.keep_allergy(), app.settle_allergies(),
                app.stamp_allergy(), app.record_refusal(uuid), app.open_record(uuid, text), app.may_open_record(uuid, text);
            SQL);
    }
};
