<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Entries are saved in another order than their times and ids say: one that was written early may be committed late. In
            -- the order of their transactions, and below the oldest one still open, nothing can appear behind a position any more.
            alter table app.audit_logs add column transaction_id xid8 not null default pg_current_xact_id();
            alter table app.audit_logs alter column transaction_id drop default;
            create index audit_logs_position on app.audit_logs (transaction_id, id);
            drop index app.audit_logs_export;

            create or replace function app.stamp_audit_log() returns trigger
                language plpgsql
                as $$
                begin
                    new.id := uuidv7();
                    new.transaction_id := pg_current_xact_id();
                    new.occurred_at := clock_timestamp();
                    new.actor_user_id := app.current_user_id();
                    new.organization_id := app.current_organization_id();
                    new.actor_name := null;
                    new.organization_name := null;
                    return new;
                end $$;

            -- How far each of the two commands has come: the last entry it has dealt with. The export plans a file, writes it, and
            -- only then confirms it here. If it is stopped in between, the plan stays, and the same entries go into the same file.
            create table app.audit_progress (
                task text primary key check (task in ('export', 'flag')),
                transaction_id xid8 not null default '0',
                entry_id uuid not null default '00000000-0000-0000-0000-000000000000',
                done_at timestamptz, -- When nothing was left to do. Entries of transactions still open can have waited all the same.
                number bigint not null default 0, -- Of the last file that is confirmed.
                manifest_hash text check (manifest_hash ~ '^[0-9a-f]{64}$'),
                planned_transaction_id xid8,
                planned_entry_id uuid,
                planned_entries integer,
                planned_at timestamptz,
                told_at timestamptz, -- When administrators last got a notice about alerts.
                check ((number = 0) = (manifest_hash is null)),
                check (num_nonnulls(planned_transaction_id, planned_entry_id, planned_entries, planned_at) in (0, 4))
            );
            alter table app.audit_progress enable row level security;
            alter table app.audit_progress force row level security;
            create policy audit_progress_functions on app.audit_progress to current_user using (true) with check (true);

            -- One person over the limit: how many patients' records they opened, or how often they were refused, at most in any 60
            -- minutes. It says nothing about which patients. The names are copies from the audit.
            create table app.security_alerts (
                id uuid primary key default uuidv7(),
                kind text not null check (kind in ('many_patients', 'many_refusals')),
                actor_user_id uuid not null, -- No foreign key: the application can name anyone to the audit, and that must not stop the watch.
                actor_name text,
                organization_id uuid references app.organizations (id), -- Of the last entry that counted.
                organization_names jsonb not null default '[]', -- All where it happened.
                window_start timestamptz not null,
                last_at timestamptz not null, -- The last time that the person was over the limit.
                count integer not null,
                raised_at timestamptz not null default now(),
                seen_by uuid references app.users (id),
                seen_at timestamptz,
                check ((seen_by is null) = (seen_at is null)),
                check (seen_by <> actor_user_id)
            );
            create index security_alerts_actor on app.security_alerts (actor_user_id, kind, id);

            create or replace function app.keep_alert() returns trigger
                language plpgsql
                as $$
                begin
                    if tg_op <> 'UPDATE' or (new.id, new.kind, new.actor_user_id, new.raised_at) is distinct from (old.id, old.kind, old.actor_user_id, old.raised_at)
                        or (old.seen_at is not null and (new.seen_by, new.seen_at) is distinct from (old.seen_by, old.seen_at)) then
                        raise exception 'an alert stays, and is seen once' using errcode = 'insufficient_privilege';
                    end if;
                    return new;
                end $$;
            create trigger keep before update on app.security_alerts for each row execute function app.keep_alert();
            create trigger never_deleted before delete or truncate on app.security_alerts for each statement execute function app.keep_alert();

            alter table app.security_alerts enable row level security;
            alter table app.security_alerts force row level security;
            create policy security_alerts_functions on app.security_alerts to current_user using (true) with check (true);
            create policy security_alerts_administrator on app.security_alerts for select to medova_app using ((select app.has_platform_role('administrator')));
            grant select on app.security_alerts to medova_app;

            -- The next entries after a position: how many, and the last one. The only place that decides what is ready to be read.
            create or replace function app.next_audit_entries(p_transaction_id xid8, p_entry_id uuid, p_size integer)
                returns table (entries integer, transaction_id xid8, entry_id uuid)
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    -- A database that was loaded from a dump counts its transactions from the beginning again.
                    if p_transaction_id >= pg_snapshot_xmax(pg_current_snapshot()) then
                        raise exception 'the position in the audit is ahead of this database' using errcode = 'object_not_in_prerequisite_state';
                    end if;
                    return query select n::integer, r.transaction_id, r.id from (
                        select a.transaction_id, a.id, row_number() over (order by a.transaction_id, a.id) as n from app.audit_logs a
                        where (a.transaction_id, a.id) > (p_transaction_id, p_entry_id) and a.transaction_id < pg_snapshot_xmin(pg_current_snapshot())
                        order by a.transaction_id, a.id limit p_size
                    ) r order by n desc limit 1;
                end $$;

            -- What the next file holds, the same until it is confirmed. Without a plan nothing is left to do.
            create or replace function app.plan_audit_export(p_size integer) returns app.audit_progress
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                declare
                    progress app.audit_progress;
                    upto record;
                begin
                    insert into app.audit_progress (task) values ('export') on conflict do nothing;
                    select * into progress from app.audit_progress where task = 'export' for update;
                    if progress.planned_at is null then
                        select * into upto from app.next_audit_entries(progress.transaction_id, progress.entry_id, p_size);
                        update app.audit_progress set planned_transaction_id = upto.transaction_id, planned_entry_id = upto.entry_id, planned_entries = upto.entries,
                            planned_at = case when upto.entries is not null then clock_timestamp() end, done_at = case when upto.entries is null then clock_timestamp() else done_at end
                        where task = 'export' returning * into progress;
                    end if;
                    return progress;
                end $$;

            -- The file with this number is safely in the archive.
            create or replace function app.confirm_audit_export(p_number bigint, p_manifest_hash text) returns void
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    update app.audit_progress set number = p_number, manifest_hash = p_manifest_hash, transaction_id = planned_transaction_id, entry_id = planned_entry_id,
                        planned_transaction_id = null, planned_entry_id = null, planned_entries = null, planned_at = null
                    where task = 'export' and number = p_number - 1 and planned_at is not null;
                    if not found then
                        raise exception 'this file was not planned' using errcode = 'object_not_in_prerequisite_state';
                    end if;
                end $$;

            create or replace function app.audit_export_progress() returns app.audit_progress
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$ select p from app.audit_progress p where task = 'export' $$;

            -- Whole entries, each as one line of JSON, after the first position up to and with the second.
            create or replace function app.audit_entries(p_after_transaction_id xid8, p_after_id uuid, p_transaction_id xid8, p_id uuid) returns setof text
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select to_jsonb(a)::text from app.audit_logs a
                    where (transaction_id, id) > (p_after_transaction_id, p_after_id) and (transaction_id, id) <= (p_transaction_id, p_id)
                    order by transaction_id, id
                $$;

            -- Looks at the next entries, and at every hour that one of them belongs to: so nothing depends on when this runs, and an
            -- entry that was saved late completes the hours that were looked at without it. Running over the same hours again
            -- changes nothing. Returns how many entries there were.
            create or replace function app.flag_unusual_access(p_patients integer, p_refusals integer, p_size integer) returns integer
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                declare
                    span constant interval := '1 hour';
                    progress app.audit_progress;
                    upto record;
                    high record;
                    alert app.security_alerts;
                    touched uuid[] := '{}';
                begin
                    insert into app.audit_progress (task) values ('flag') on conflict do nothing;
                    select * into progress from app.audit_progress where task = 'flag' for update;
                    select * into upto from app.next_audit_entries(progress.transaction_id, progress.entry_id, p_size);

                    -- Every opening adds one until an hour later, or until the same person opens the same patient again: so the sum at
                    -- any moment is the number of different patients in the hour before it. Every refusal adds one for an hour.
                    for high in
                        with fresh as materialized (
                            select actor_user_id, min(occurred_at) as since, max(occurred_at) as until from app.audit_logs
                            where (transaction_id, id) > (progress.transaction_id, progress.entry_id) and (transaction_id, id) <= (upto.transaction_id, upto.entry_id)
                                and subject_type = 'patient' and actor_user_id is not null
                            group by actor_user_id
                        ), entry as (
                            select a.actor_user_id, case a.outcome when 'allowed' then 'many_patients' else 'many_refusals' end as kind, a.occurred_at as at,
                                case a.outcome when 'allowed' then lead(a.occurred_at) over (partition by a.actor_user_id, a.outcome, a.subject_id order by a.occurred_at, a.id) end as again
                            from fresh f cross join lateral (
                                select * from app.audit_logs l
                                where l.actor_user_id = f.actor_user_id and l.occurred_at > f.since - span and l.occurred_at < f.until + span and l.subject_type = 'patient'
                                    and l.actor_user_id is distinct from (select user_id from app.patients where id = l.subject_id) -- The own record.
                                offset 0 -- Keeps PostgreSQL, which cannot guess how few people these are, from reading the whole table.
                            ) a
                        ), step as (
                            select actor_user_id, kind, at, 1 as change from entry
                            union all select actor_user_id, kind, least(at + span, again), -1 from entry
                        ), level as (
                            select actor_user_id, kind, at, change, sum(change) over (partition by actor_user_id, kind order by at) as count from step
                        )
                        select distinct l.actor_user_id, l.kind, l.at, l.count from level l join fresh f using (actor_user_id)
                        where l.change = 1 and l.at >= f.since and l.count > case l.kind when 'many_patients' then p_patients else p_refusals - 1 end
                        order by l.at
                    loop
                        -- One alert for as long as it goes on, with less than an hour between. What is new after it was seen is another.
                        select * into alert from app.security_alerts where actor_user_id = high.actor_user_id and kind = high.kind order by id desc limit 1;
                        if alert.id is not null and high.at < alert.last_at + span and (alert.seen_at is null or high.at <= alert.seen_at) then
                            update app.security_alerts set count = greatest(count, high.count), last_at = greatest(last_at, high.at), window_start = least(window_start, high.at - span)
                            where id = alert.id;
                        else
                            insert into app.security_alerts (kind, actor_user_id, window_start, last_at, count) values (high.kind, high.actor_user_id, high.at - span, high.at, high.count)
                            returning * into alert;
                        end if;
                        if alert.id <> all (touched) then
                            touched := touched || alert.id;
                        end if;
                    end loop;

                    update app.security_alerts s set actor_name = n.actor_name, organization_names = n.organization_names,
                        organization_id = (select id from app.organizations where id = n.organization_id)
                    from app.security_alerts t cross join lateral (
                        select (array_agg(a.actor_name order by a.id desc) filter (where a.actor_name is not null))[1] as actor_name,
                            (array_agg(a.organization_id order by a.id desc) filter (where a.organization_id is not null))[1] as organization_id,
                            coalesce(jsonb_agg(distinct a.organization_name) filter (where a.organization_name is not null), '[]') as organization_names
                        from app.audit_logs a
                        where a.actor_user_id = t.actor_user_id and a.occurred_at > t.window_start and a.occurred_at <= t.last_at
                            and a.subject_type = 'patient' and a.outcome = case t.kind when 'many_patients' then 'allowed' else 'denied' end
                    ) n
                    where s.id = t.id and t.id = any (touched);

                    update app.audit_progress set transaction_id = coalesce(upto.transaction_id, transaction_id), entry_id = coalesce(upto.entry_id, entry_id),
                        done_at = case when coalesce(upto.entries, 0) < p_size then clock_timestamp() else done_at end
                    where task = 'flag';
                    return coalesce(upto.entries, 0);
                end $$;

            -- Who gets a notice now: the administrators, if there is an alert that they have not been told of, and at most once an hour.
            create or replace function app.administrators_to_tell() returns setof uuid
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select r.user_id from app.platform_roles r join app.users u on u.id = r.user_id cross join app.audit_progress p
                    where r.role = 'administrator' and u.password is not null and p.task = 'flag' and coalesce(p.told_at, '-infinity') <= now() - interval '1 hour'
                        and exists (select from app.security_alerts a where a.seen_at is null and a.raised_at > coalesce(p.told_at, '-infinity'))
                    order by r.user_id
                $$;

            create or replace function app.administrators_were_told() returns void
                language sql security definer set search_path = pg_catalog, app, pg_temp
                as $$ update app.audit_progress set told_at = now() where task = 'flag' $$;

            -- Never by the person whom it is about.
            create or replace function app.mark_alert_seen(p_id uuid) returns text
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    if not app.has_platform_role('administrator') then
                        return 'forbidden';
                    end if;
                    update app.security_alerts set seen_by = app.current_user_id(), seen_at = clock_timestamp()
                    where id = p_id and seen_at is null and actor_user_id <> app.current_user_id();
                    if found then
                        return 'seen';
                    end if;
                    return coalesce((select case when actor_user_id = app.current_user_id() then 'own' else 'before' end from app.security_alerts where id = p_id), 'absent');
                end $$;

            -- For the readiness check: seconds since each command had nothing left to do, or since the oldest entry that waits, if that
            -- is longer. Null if it has never finished.
            create or replace function app.audit_ages() returns table (export_seconds integer, flag_seconds integer)
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select max(age) filter (where task = 'export'), max(age) filter (where task = 'flag') from (
                        select p.task, case when p.done_at is not null then extract(epoch from clock_timestamp() - least(p.done_at, (
                            select a.occurred_at from app.audit_logs a where (a.transaction_id, a.id) > (p.transaction_id, p.entry_id) order by a.transaction_id, a.id limit 1
                        )))::integer end as age from app.audit_progress p
                    ) ages
                $$;

            revoke execute on function app.next_audit_entries(xid8, uuid, integer), app.plan_audit_export(integer), app.confirm_audit_export(bigint, text),
                app.audit_export_progress(), app.audit_entries(xid8, uuid, xid8, uuid), app.flag_unusual_access(integer, integer, integer),
                app.administrators_to_tell(), app.administrators_were_told(), app.mark_alert_seen(uuid), app.audit_ages() from public;
            -- medova_audit is the role of two commands. An ordinary request runs as medova_app and must not read the audit through these.
            grant execute on function app.plan_audit_export(integer), app.confirm_audit_export(bigint, text), app.audit_export_progress(),
                app.audit_entries(xid8, uuid, xid8, uuid), app.flag_unusual_access(integer, integer, integer), app.administrators_to_tell(),
                app.administrators_were_told() to medova_audit;
            grant execute on function app.mark_alert_seen(uuid), app.audit_ages() to medova_app;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop function app.next_audit_entries(xid8, uuid, integer), app.plan_audit_export(integer), app.confirm_audit_export(bigint, text),
                app.audit_export_progress(), app.audit_entries(xid8, uuid, xid8, uuid), app.flag_unusual_access(integer, integer, integer),
                app.administrators_to_tell(), app.administrators_were_told(), app.mark_alert_seen(uuid), app.audit_ages();
            drop table app.security_alerts, app.audit_progress;
            drop function app.keep_alert();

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
            create index audit_logs_export on app.audit_logs (occurred_at, id);
            drop index app.audit_logs_position;
            alter table app.audit_logs drop column transaction_id;
            SQL);
    }
};
