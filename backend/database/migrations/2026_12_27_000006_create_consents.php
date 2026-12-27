<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- For the foreign keys below, so that a consent and the membership it is for name the same person and institution.
            alter table app.staff_memberships add constraint staff_memberships_person unique (id, organization_id, user_id);

            -- The application may touch neither of these tables, only call the functions: a row says whose file number was
            -- typed, or that it is nobody's, and the doctor must not learn that before the patient has approved.
            -- The keyed hash of the number finds an earlier request also when the number is unknown. A request belongs to
            -- one membership, so it ends with it, and a doctor who is added again starts from nothing. The names are copies: what
            -- the patient was shown must not change when someone is renamed.
            create table app.consent_requests (
                id uuid primary key default uuidv7(),
                patient_id uuid references app.patients (id),
                file_number_hash text not null check (file_number_hash ~ '^[0-9a-f]{64}$'),
                membership_id uuid not null,
                doctor_user_id uuid not null,
                organization_id uuid not null,
                doctor_name text not null,
                organization_name text not null,
                branch_name text,
                created_at timestamptz not null,
                expires_at timestamptz not null,
                answered_at timestamptz,
                answer text check (answer in ('approved', 'declined', 'replaced')), -- Replaced by a later request for the same number.
                foreign key (membership_id, organization_id, doctor_user_id) references app.staff_memberships (id, organization_id, user_id),
                check (expires_at = created_at + interval '15 minutes'),
                check ((answer is null) = (answered_at is null)),
                check (answer = 'replaced' or (patient_id is not null and answered_at < expires_at))
            );
            create unique index consent_requests_open on app.consent_requests (membership_id, file_number_hash) where answer is null;
            create index consent_requests_patient on app.consent_requests (patient_id) where answer is null;

            -- A renewal is another row. revoked_at is set only by the patient.
            create table app.consents (
                id uuid primary key default uuidv7(),
                request_id uuid not null unique references app.consent_requests (id),
                patient_id uuid not null references app.patients (id),
                membership_id uuid not null,
                doctor_user_id uuid not null,
                organization_id uuid not null,
                granted_at timestamptz not null,
                expires_at timestamptz not null,
                revoked_at timestamptz check (revoked_at >= granted_at),
                foreign key (membership_id, organization_id, doctor_user_id) references app.staff_memberships (id, organization_id, user_id),
                check (expires_at = granted_at + interval '24 hours')
            );
            create index consents_pair on app.consents (patient_id, doctor_user_id, organization_id);

            alter table app.consent_requests enable row level security;
            alter table app.consent_requests force row level security;
            alter table app.consents enable row level security;
            alter table app.consents force row level security;
            create policy consent_requests_functions on app.consent_requests to current_user using (true) with check (true);
            create policy consents_functions on app.consents to current_user using (true) with check (true);
            -- The functions find patients and lock their rows, for which an update policy is needed, but change nothing.
            create policy patients_functions_select on app.patients for select to current_user using (true);
            create policy patients_functions_lock on app.patients for update to current_user using (true) with check (false);

            -- In all of these the time is clock_timestamp(): now() is the start of the transaction, which may have waited.

            create or replace function app.doctor_is_at_work(p_membership_id uuid) returns boolean
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select exists (
                        select from app.staff_memberships m
                            join app.organizations o on o.id = m.organization_id
                            join app.users u on u.id = m.user_id
                        where m.id = p_membership_id and m.role = 'doctor' and m.ended_at is null and o.status = 'active' and u.password is not null
                    )
                $$;

            -- Whether the current user may open this patient's record in the current institution now.
            create or replace function app.has_active_consent(patient uuid) returns boolean
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select exists (
                        select from app.consents
                        where patient_id = patient and doctor_user_id = app.current_user_id() and organization_id = app.current_organization_id()
                            and revoked_at is null and clock_timestamp() < expires_at and app.doctor_is_at_work(membership_id)
                    )
                $$;

            -- No row for whoever is not a doctor there. For an unknown number it does the same and says the same. The
            -- membership is held first, so that requests, answers and a removal come one after another, and then the open request.
            -- Last, the foreign key of the new one holds the patient, whom an answer holds before the membership. That is no
            -- deadlock only because the two locks on the patient go together: never lock a patient "for update".
            create or replace function app.request_consent(p_file_number text, p_file_number_hash text) returns table (request_id uuid, valid_until timestamptz)
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                declare
                    membership uuid;
                    patient uuid;
                    moment timestamptz;
                begin
                    select id into membership from app.staff_memberships
                    where organization_id = app.current_organization_id() and user_id = app.current_user_id() and role = 'doctor' and ended_at is null
                    for no key update;
                    if membership is null or not app.doctor_is_at_work(membership) then
                        return;
                    end if;
                    moment := clock_timestamp();
                    select id into patient from app.patients where file_number = p_file_number;
                    update app.consent_requests set answer = 'replaced', answered_at = moment
                    where membership_id = membership and file_number_hash = p_file_number_hash and answer is null;
                    return query insert into app.consent_requests (patient_id, file_number_hash, membership_id, doctor_user_id, organization_id, doctor_name, organization_name, branch_name, created_at, expires_at)
                        select patient, p_file_number_hash, m.id, m.user_id, m.organization_id, m.full_name, o.name, b.name, moment, moment + interval '15 minutes'
                        from app.staff_memberships m join app.organizations o on o.id = m.organization_id left join app.branches b on b.id = m.branch_id
                        where m.id = membership
                        returning id, expires_at;
                end $$;

            -- The doctor's own requests. The patient is there only while the consent that this request led to is active.
            create or replace function app.consent_request_status(p_id uuid)
                returns table (status text, expires_at timestamptz, patient_id uuid, patient_name text, consent_expires_at timestamptz)
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select case when r.answer in ('approved', 'declined') then r.answer
                            when r.answer is null and clock_timestamp() < r.expires_at then 'pending' else 'expired' end,
                        r.expires_at, p.id, p.first_name || ' ' || p.father_name || ' ' || p.family_name, c.expires_at
                    from app.consent_requests r
                        left join app.consents c on c.request_id = r.id and c.revoked_at is null and clock_timestamp() < c.expires_at
                        left join app.patients p on p.id = c.patient_id
                    where r.id = p_id and r.doctor_user_id = app.current_user_id() and r.organization_id = app.current_organization_id()
                        and app.doctor_is_at_work(r.membership_id)
                $$;

            -- What the patient sees of the doctor and the institution: names only, as that institution had them at the request.
            create or replace function app.my_consent_requests() returns table (id uuid, doctor_name text, organization text, branch text, expires_at timestamptz)
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select r.id, r.doctor_name, r.organization_name, r.branch_name, r.expires_at
                    from app.patients p join app.consent_requests r on r.patient_id = p.id
                    where p.user_id = app.current_user_id() and r.answer is null and clock_timestamp() < r.expires_at and app.doctor_is_at_work(r.membership_id)
                    order by r.id desc
                $$;

            -- The active ones first, then the latest, 50 together. One of a suspended institution counts as active, because it
            -- goes on when the suspension ends. One whose doctor has left the institution has ended.
            create or replace function app.my_consents()
                returns table (id uuid, doctor_name text, organization text, branch text, status text, granted_at timestamptz, expires_at timestamptz, revoked_at timestamptz)
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select c.id, r.doctor_name, r.organization_name, r.branch_name, s.status, c.granted_at, c.expires_at, c.revoked_at
                    from app.patients p
                        join app.consents c on c.patient_id = p.id
                        join app.consent_requests r on r.id = c.request_id
                        join app.staff_memberships m on m.id = c.membership_id
                        cross join lateral (select case when c.revoked_at is not null then 'revoked' when m.ended_at < c.expires_at then 'ended'
                            when clock_timestamp() < c.expires_at then 'active' else 'expired' end as status) s
                    where p.user_id = app.current_user_id()
                    order by s.status = 'active' desc, c.id desc
                    limit 50
                $$;

            -- No row if the current user has no such request. Otherwise the answer that the request has now, or 'expired', and
            -- whether this call gave it. Locks: the patient (never "for update", see app.request_consent), the membership, the
            -- request.
            create or replace function app.answer_consent_request(p_id uuid, p_answer text) returns table (result text, changed boolean)
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                declare
                    request app.consent_requests;
                    moment timestamptz;
                begin
                    if p_answer is null or p_answer not in ('approved', 'declined') then
                        raise exception 'not an answer of a patient' using errcode = 'check_violation';
                    end if;
                    select r.* into request from app.consent_requests r join app.patients p on p.id = r.patient_id
                    where r.id = p_id and p.user_id = app.current_user_id();
                    if not found then
                        return;
                    end if;
                    perform from app.patients where id = request.patient_id for no key update;
                    perform from app.staff_memberships where id = request.membership_id for share;
                    select * into request from app.consent_requests where id = p_id for update;
                    moment := clock_timestamp();

                    if request.answer in ('approved', 'declined') then
                        return query select request.answer, false;
                    elsif request.answer is not null or moment >= request.expires_at or not app.doctor_is_at_work(request.membership_id) then
                        return query select 'expired', false;
                    else
                        update app.consent_requests set answer = p_answer, answered_at = moment where id = p_id;
                        if p_answer = 'approved' then
                            insert into app.consents (request_id, patient_id, membership_id, doctor_user_id, organization_id, granted_at, expires_at)
                            values (p_id, request.patient_id, request.membership_id, request.doctor_user_id, request.organization_id, moment, moment + interval '24 hours');
                        end if;
                        return query select p_answer, true;
                    end if;
                end $$;

            -- Held together by those who have the record open, and alone by the revocation, which PostgreSQL lets in by turns: a
            -- lock on the row would let new readers pass a revocation that waits.
            create or replace function app.record_lock(p_patient_id uuid, p_doctor_user_id uuid, p_organization_id uuid) returns bigint
                language sql immutable
                as $$ select hashtextextended('record:' || p_patient_id || p_doctor_user_id || p_organization_id, 0) $$;

            -- Ends every active consent of the same doctor in the same institution, whichever of them is named, so that no
            -- renewal keeps the record open. Returns how many, or null if the current user has no such consent.
            create or replace function app.revoke_consent(p_id uuid) returns integer
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                declare
                    named app.consents;
                    ended integer;
                begin
                    select c.* into named from app.consents c join app.patients p on p.id = c.patient_id
                    where c.id = p_id and p.user_id = app.current_user_id();
                    if not found then
                        return null;
                    end if;
                    -- After whoever has the record open now (app.open_record), and before whoever comes later. The time is that after
                    -- the wait.
                    perform pg_advisory_xact_lock(app.record_lock(named.patient_id, named.doctor_user_id, named.organization_id));
                    -- After an approval that is being saved, which would otherwise not be seen here.
                    perform from app.patients where id = named.patient_id for no key update;
                    update app.consents set revoked_at = clock_timestamp()
                    where patient_id = named.patient_id and doctor_user_id = named.doctor_user_id and organization_id = named.organization_id
                        and revoked_at is null and clock_timestamp() < expires_at;
                    get diagnostics ended = row_count;
                    return ended;
                end $$;

            -- The application does not know the patient of a request, and must not, or a doctor could find out. So the audit
            -- takes the patient and the institution from the row itself.
            create or replace function app.stamp_consent_audit() returns trigger
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    if new.subject_type = 'consent' then
                        select patient_id, organization_id into new.patient_id, new.organization_id from app.consents where id = new.subject_id;
                    else
                        select patient_id, organization_id into new.patient_id, new.organization_id from app.consent_requests where id = new.subject_id;
                    end if;
                    if not found then
                        raise exception 'the audit names no such consent' using errcode = 'foreign_key_violation';
                    end if;
                    return new;
                end $$;
            create trigger stamp_consent before insert on app.audit_logs
                for each row when (new.subject_type in ('consent', 'consent_request')) execute function app.stamp_consent_audit();

            revoke execute on function app.doctor_is_at_work(uuid), app.has_active_consent(uuid), app.request_consent(text, text), app.consent_request_status(uuid),
                app.my_consent_requests(), app.my_consents(), app.answer_consent_request(uuid, text), app.revoke_consent(uuid), app.stamp_consent_audit() from public;
            grant execute on function app.has_active_consent(uuid), app.request_consent(text, text), app.consent_request_status(uuid),
                app.my_consent_requests(), app.my_consents(), app.answer_consent_request(uuid, text), app.revoke_consent(uuid) to medova_app;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger stamp_consent on app.audit_logs;
            drop function app.stamp_consent_audit(), app.revoke_consent(uuid), app.record_lock(uuid, uuid, uuid), app.answer_consent_request(uuid, text), app.my_consents(),
                app.my_consent_requests(), app.consent_request_status(uuid), app.request_consent(text, text), app.has_active_consent(uuid), app.doctor_is_at_work(uuid);
            drop policy patients_functions_select on app.patients;
            drop policy patients_functions_lock on app.patients;
            drop table app.consents, app.consent_requests;
            alter table app.staff_memberships drop constraint staff_memberships_person;
            SQL);
    }
};
