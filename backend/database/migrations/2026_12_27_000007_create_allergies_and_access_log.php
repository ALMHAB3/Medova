<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- THE rule for who may open which part of a patient's record, for the current user in the current institution. Row
            -- security of every medical table asks it, and so does RecordAccess. The consent of the patient opens every part.
            -- What opens a part without it belongs here and nowhere else: the allergies for the doctor of a confirmed
            -- appointment, and the basics in an emergency.
            create or replace function app.may_open_record(p_patient_id uuid, p_part text) returns boolean
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$ select app.has_active_consent(p_patient_id) $$;

            -- Until when the record is open, or null. Holds the consent, so that a revocation waits until this transaction has
            -- ended: once the patient reads "revoked", nothing is still being read or written. Take no lock on the patient after
            -- this one, because a revocation takes them the other way round.
            create or replace function app.open_record(p_patient_id uuid, p_part text) returns timestamptz
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                declare
                    until timestamptz;
                begin
                    select expires_at into until from app.consents
                    where patient_id = p_patient_id and doctor_user_id = app.current_user_id() and organization_id = app.current_organization_id()
                        and revoked_at is null and clock_timestamp() < expires_at and app.doctor_is_at_work(membership_id)
                    order by expires_at desc limit 1 for share;
                    return case when app.may_open_record(p_patient_id, p_part) then until end;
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

            -- An allergy, or that none is known, which is not the same as no entry at all. Never deleted or rewritten, only
            -- withdrawn by whoever wrote it. The names are copies from that moment.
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
                check (case kind when 'allergy' then substance is not null else num_nonnulls(substance, reaction) = 0 end),
                check (num_nonnulls(organization_id, author_name, organization_name) = case source when 'doctor' then 3 else 0 end)
            );
            -- A doctor may confirm what the patient said, so that it stays when the patient withdraws it.
            create unique index allergies_active on app.allergies
                (patient_id, source, kind, app.comparable_name(coalesce(substance, '')), app.comparable_name(coalesce(reaction, ''))) where withdrawn_at is null;
            create index allergies_patient on app.allergies (patient_id, id);

            -- Who and when come from here, not from the application. Changes of one patient's allergies come one after another.
            create or replace function app.stamp_allergy() returns trigger
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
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

            -- After the insert, so that only someone whom row security let write learns from the answer what else is there.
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
                        or to_jsonb(old) - '{withdrawn_at,withdrawn_by}'::text[] <> to_jsonb(new) - '{withdrawn_at,withdrawn_by}'::text[] then
                        raise exception 'an entry can only be withdrawn, and once' using errcode = 'insufficient_privilege';
                    end if;
                    new.withdrawn_at := clock_timestamp();
                    new.withdrawn_by := app.current_user_id();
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
            create policy allergies_functions on app.allergies to current_user using (true) with check (true);

            create policy allergies_patient on app.allergies for select to medova_app
                using (exists (select from app.patients p where p.id = patient_id and p.user_id = (select app.current_user_id())));
            create policy allergies_patient_insert on app.allergies for insert to medova_app
                with check (source = 'patient' and recorded_by = (select app.current_user_id())
                    and exists (select from app.patients p where p.id = patient_id and p.user_id = (select app.current_user_id())));
            create policy allergies_patient_withdraw on app.allergies for update to medova_app
                using (source = 'patient' and recorded_by = (select app.current_user_id())
                    and exists (select from app.patients p where p.id = patient_id and p.user_id = (select app.current_user_id())));

            -- Entries from every institution: that is what the patient consented to.
            create policy allergies_doctor on app.allergies for select to medova_app
                using ((select app.has_organization_role(app.current_organization_id(), '{doctor}')) and app.may_open_record(patient_id, 'allergies'));
            create policy allergies_doctor_insert on app.allergies for insert to medova_app
                with check (source = 'doctor' and recorded_by = (select app.current_user_id()) and organization_id = (select app.current_organization_id())
                    and (select app.has_organization_role(app.current_organization_id(), '{doctor}')) and app.may_open_record(patient_id, 'allergies'));
            create policy allergies_doctor_withdraw on app.allergies for update to medova_app
                using (source = 'doctor' and recorded_by = (select app.current_user_id())
                    and (select app.has_organization_role(app.current_organization_id(), '{doctor}')) and app.may_open_record(patient_id, 'allergies'));

            grant select, insert (patient_id, kind, substance, reaction), update (withdrawn_at) on app.allergies to medova_app;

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

            revoke execute on function app.may_open_record(uuid, text), app.open_record(uuid, text), app.record_refusal(uuid), app.stamp_allergy(),
                app.settle_allergies(), app.stamp_record_audit(), app.my_access_log(uuid, integer) from public;
            grant execute on function app.may_open_record(uuid, text), app.open_record(uuid, text), app.record_refusal(uuid),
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
            drop table app.allergies;
            drop function app.my_access_log(uuid, integer), app.stamp_record_audit(), app.refuse_removal(), app.keep_allergy(), app.settle_allergies(),
                app.stamp_allergy(), app.record_refusal(uuid), app.open_record(uuid, text), app.may_open_record(uuid, text);
            SQL);
    }
};
