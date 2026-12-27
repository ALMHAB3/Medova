<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- For the exclusion constraint on contracts. In public, which the application cannot use, because everyone may
            -- execute the functions of an extension.
            create extension if not exists btree_gist with schema public;

            create table app.organizations (
                id uuid primary key default uuidv7(),
                name text not null check (char_length(name) between 2 and 120 and name !~ '^[[:space:]\u00A0]*$'),
                type text not null check (type in ('hospital', 'clinic', 'dental_clinic', 'laboratory', 'pharmacy')),
                city text not null check (char_length(city) between 2 and 60 and city !~ '^[[:space:]\u00A0]*$'),
                status text not null default 'active' check (status in ('active', 'suspended')),
                suspension_reason text check (suspension_reason ~ '^[a-z][a-z_]{2,40}$'),
                created_at timestamptz not null default now(),
                check ((status = 'suspended') = (suspension_reason is not null))
            );

            -- Days are calendar days in Tripoli, and ends_on is the last one that is covered. That is the one that was agreed,
            -- or an earlier one if another contract follows. A void contract never came into force: it counts for nothing, but
            -- stays with its rates to be seen.
            create table app.institution_contracts (
                id uuid primary key default uuidv7(),
                organization_id uuid not null references app.organizations (id),
                reference text not null check (char_length(reference) between 1 and 100),
                signed_on date not null,
                starts_on date not null,
                ends_on date check (ends_on >= starts_on),
                agreed_ends_on date,
                voided_at timestamptz,
                created_at timestamptz not null default now(),
                constraint institution_contracts_no_overlap
                    exclude using gist (organization_id with =, daterange(starts_on, ends_on, '[]') with &&) where (voided_at is null)
            );
            create index institution_contracts_organization on app.institution_contracts (organization_id);
            -- The corrected contract may have the reference of the void one.
            create unique index institution_contracts_reference on app.institution_contracts (organization_id, reference) where voided_at is null;

            -- In basis points. There is no default: a service without a row has no agreed rate and cannot be offered.
            create table app.commission_rates (
                contract_id uuid not null references app.institution_contracts (id),
                service_type text not null check (service_type in ('consultation', 'laboratory', 'pharmacy', 'follow_up')),
                rate_bps integer not null check (rate_bps between 1 and 10000),
                primary key (contract_id, service_type)
            );

            -- Task 7 adds the branch and what a member may see. Until then only the manager is here.
            create table app.staff_memberships (
                id uuid primary key default uuidv7(),
                organization_id uuid not null references app.organizations (id),
                user_id uuid not null,
                user_kind text not null generated always as ('staff') stored,
                role text not null check (role in ('manager', 'reception', 'doctor', 'laboratory', 'pharmacist')),
                started_at timestamptz not null default now(),
                ended_at timestamptz check (ended_at >= started_at),
                foreign key (user_id, user_kind) references app.users (id, kind)
            );
            create unique index staff_memberships_one_manager on app.staff_memberships (organization_id) where role = 'manager' and ended_at is null;
            create index staff_memberships_organization on app.staff_memberships (organization_id);
            create index staff_memberships_active_user on app.staff_memberships (user_id) where ended_at is null;

            -- Money is computed from contracts and rates, so a new contract is the only way to change them. This binds the
            -- owner too.
            create or replace function app.refuse_contract_change() returns trigger
                language plpgsql
                as $$
                begin
                    raise exception 'contracts and rates are never changed or deleted' using errcode = 'insufficient_privilege';
                end $$;

            create trigger permanent before delete or truncate on app.institution_contracts
                for each statement execute function app.refuse_contract_change();
            create trigger permanent before update or delete or truncate on app.commission_rates
                for each statement execute function app.refuse_contract_change();

            -- Two changes are possible, and neither touches a day before today: a contract that has not started becomes void,
            -- once, and the end moves among the days from yesterday on, but not beyond the one that was agreed. That
            -- another contract follows an early end is checked at the end of the transaction.
            create or replace function app.check_contract_change() returns trigger
                language plpgsql
                as $$
                declare
                    today constant date := (now() at time zone 'Africa/Tripoli')::date;
                begin
                    if tg_op = 'INSERT' then
                        new.agreed_ends_on := new.ends_on;
                        new.voided_at := null;
                        new.created_at := now();
                        return new;
                    end if;
                    if old.voided_at is null then
                        if new.voided_at is not null and old.starts_on > today and to_jsonb(new) - 'voided_at' = to_jsonb(old) - 'voided_at' then
                            new.voided_at := now();
                            return new;
                        end if;
                        -- least() passes over null, which is no end at all.
                        if to_jsonb(new) - 'ends_on' = to_jsonb(old) - 'ends_on' and coalesce(least(old.ends_on, new.ends_on), today) >= today - 1
                            and coalesce(new.ends_on, 'infinity') <= coalesce(old.agreed_ends_on, 'infinity') then
                            return new;
                        end if;
                    end if;
                    raise exception 'this contract can no longer be changed so' using errcode = 'insufficient_privilege';
                end $$;

            create trigger check_change before insert or update on app.institution_contracts
                for each row execute function app.check_contract_change();

            create or replace function app.check_commission_rate() returns trigger
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                declare
                    contract_created_at timestamptz;
                    organization_type text;
                begin
                    select c.created_at, o.type into contract_created_at, organization_type
                    from app.institution_contracts c join app.organizations o on o.id = c.organization_id where c.id = new.contract_id;

                    -- now() is the start of the transaction: a rate comes in the same one as its contract, or never.
                    if contract_created_at <> now() then
                        raise exception 'the contract is already saved' using errcode = 'insufficient_privilege';
                    end if;
                    if organization_type in ('laboratory', 'pharmacy') and new.service_type <> organization_type then
                        raise exception 'this type of organization does not have this service' using errcode = 'check_violation';
                    end if;
                    return new;
                end $$;

            create trigger check_rate before insert on app.commission_rates
                for each row execute function app.check_commission_rate();

            -- At the end of the transaction, because the rows can only come one after another.
            create or replace function app.check_organization() returns trigger
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    if tg_table_name <> 'staff_memberships' and not exists (
                        select from app.institution_contracts where voided_at is null
                            and organization_id = case when tg_table_name = 'organizations' then new.id else (to_jsonb(new) ->> 'organization_id')::uuid end
                    ) then
                        raise exception 'an organization needs a contract' using errcode = 'check_violation';
                    end if;
                    if tg_table_name = 'institution_contracts' then
                        if not exists (select from app.commission_rates where contract_id = new.id) then
                            raise exception 'a contract needs a rate' using errcode = 'check_violation';
                        end if;
                        if exists (
                            select from app.institution_contracts c
                            where c.organization_id = new.organization_id and c.voided_at is null and c.ends_on is distinct from c.agreed_ends_on
                                and not exists (
                                    select from app.institution_contracts n
                                    where n.organization_id = c.organization_id and n.voided_at is null and n.starts_on = c.ends_on + 1
                                )
                        ) then
                            raise exception 'a contract ends early only when another one follows' using errcode = 'check_violation';
                        end if;
                        return null;
                    end if;
                    if not exists (
                        select from app.staff_memberships
                        where organization_id = case when tg_table_name = 'organizations' then new.id else (to_jsonb(old) ->> 'organization_id')::uuid end
                            and role = 'manager' and ended_at is null
                    ) then
                        raise exception 'an organization needs a manager' using errcode = 'check_violation';
                    end if;
                    return null;
                end $$;

            create constraint trigger complete after insert on app.organizations
                deferrable initially deferred for each row execute function app.check_organization();
            create constraint trigger complete after insert or update on app.institution_contracts
                deferrable initially deferred for each row execute function app.check_organization();
            create constraint trigger complete after update or delete on app.staff_memberships
                deferrable initially deferred for each row when (old.role = 'manager') execute function app.check_organization();

            -- When someone's work ended is history. The time is that of the change, not of its transaction, which may have
            -- waited for the one that appointed them.
            create or replace function app.check_membership_end() returns trigger
                language plpgsql
                as $$
                begin
                    if old.ended_at is not null then
                        raise exception 'a membership ends once' using errcode = 'insufficient_privilege';
                    end if;
                    if new.ended_at is not null then
                        new.ended_at := clock_timestamp();
                    end if;
                    return new;
                end $$;

            create trigger check_end before update on app.staff_memberships
                for each row execute function app.check_membership_end();

            -- For everyone whom the application asks for: a member or a patient may not read the contract itself.
            create or replace function app.organization_has_contract(org uuid, day date) returns boolean
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select exists (
                        select from app.institution_contracts
                        where organization_id = org and voided_at is null and daterange(starts_on, ends_on, '[]') @> day
                    )
                $$;

            -- What a person of the staff was invited for: a role in the platform or in an organization.
            create or replace function app.has_work(p_user_id uuid) returns boolean
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select exists (select from app.platform_roles where user_id = p_user_id)
                        or exists (select from app.staff_memberships where user_id = p_user_id and ended_at is null)
                $$;

            -- Both hold the person's row, so that whichever comes second sees what the first one saved. In plpgsql, because
            -- there each statement sees what was saved before it.
            create or replace function app.renew_invitation(p_user_id uuid, p_token_hash text) returns boolean
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    perform from app.users where id = p_user_id and kind = 'staff' and password is null for no key update;
                    if not found or not app.has_work(p_user_id) then
                        return false;
                    end if;
                    insert into app.staff_invitations (user_id, token_hash, expires_at) values (p_user_id, p_token_hash, now() + interval '48 hours')
                    on conflict (user_id) do update set token_hash = excluded.token_hash, expires_at = excluded.expires_at;
                    return true;
                end $$;

            create or replace function app.end_invitation_without_work(p_user_id uuid) returns boolean
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    perform from app.users where id = p_user_id for no key update;
                    delete from app.staff_invitations where user_id = p_user_id and not app.has_work(p_user_id);
                    return found;
                end $$;

            -- For comparing names only: what people write differently, such as hamza, ta marbuta, harakat and digits, is the same.
            create or replace function app.comparable_name(p_name text) returns text
                language sql immutable parallel safe
                as $$
                    select translate(regexp_replace(lower(p_name), '[\u064B-\u065F\u0670]', '', 'g'),
                        'أإآٱةىیک٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹', 'ااااهييك01234567890123456789')
                $$;

            alter table app.organizations enable row level security;
            alter table app.organizations force row level security;
            alter table app.institution_contracts enable row level security;
            alter table app.institution_contracts force row level security;
            alter table app.commission_rates enable row level security;
            alter table app.commission_rates force row level security;
            alter table app.staff_memberships enable row level security;
            alter table app.staff_memberships force row level security;

            create policy organizations_functions on app.organizations to current_user using (true) with check (true);
            create policy institution_contracts_functions on app.institution_contracts to current_user using (true) with check (true);
            create policy commission_rates_functions on app.commission_rates to current_user using (true) with check (true);
            create policy staff_memberships_functions on app.staff_memberships to current_user using (true) with check (true);

            create policy organizations_administrator on app.organizations to medova_app
                using ((select app.has_platform_role('administrator'))) with check ((select app.has_platform_role('administrator')));
            create policy institution_contracts_administrator on app.institution_contracts to medova_app
                using ((select app.has_platform_role('administrator'))) with check ((select app.has_platform_role('administrator')));
            create policy commission_rates_administrator on app.commission_rates to medova_app
                using ((select app.has_platform_role('administrator'))) with check ((select app.has_platform_role('administrator')));
            create policy staff_memberships_administrator on app.staff_memberships to medova_app
                using ((select app.has_platform_role('administrator'))) with check ((select app.has_platform_role('administrator')));

            create policy organizations_finance on app.organizations for select to medova_app using ((select app.has_platform_role('finance')));
            create policy institution_contracts_finance on app.institution_contracts for select to medova_app using ((select app.has_platform_role('finance')));
            create policy commission_rates_finance on app.commission_rates for select to medova_app using ((select app.has_platform_role('finance')));
            create policy staff_memberships_finance on app.staff_memberships for select to medova_app using (role = 'manager' and (select app.has_platform_role('finance')));

            grant select, insert (name, type, city), update (status, suspension_reason) on app.organizations to medova_app;
            grant select, insert (organization_id, reference, signed_on, starts_on, ends_on), update (ends_on, voided_at) on app.institution_contracts to medova_app;
            grant select, insert (contract_id, service_type, rate_bps) on app.commission_rates to medova_app;
            grant select, insert (organization_id, user_id, role), update (ended_at) on app.staff_memberships to medova_app;

            revoke execute on function app.check_commission_rate(), app.check_organization(),
                app.organization_has_contract(uuid, date), app.has_work(uuid) from public;
            grant execute on function app.organization_has_contract(uuid, date), app.has_work(uuid), app.comparable_name(text) to medova_app;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function app.end_invitation_without_work(p_user_id uuid) returns boolean
                language sql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    delete from app.staff_invitations
                    where user_id = p_user_id and not exists (select from app.platform_roles where user_id = p_user_id)
                    returning true
                $$;

            create or replace function app.renew_invitation(p_user_id uuid, p_token_hash text) returns boolean
                language sql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    insert into app.staff_invitations (user_id, token_hash, expires_at)
                    select id, p_token_hash, now() + interval '48 hours' from app.users
                    where id = p_user_id and kind = 'staff' and password is null for update
                    on conflict (user_id) do update set token_hash = excluded.token_hash, expires_at = excluded.expires_at
                    returning true
                $$;

            drop table app.staff_memberships, app.commission_rates, app.institution_contracts, app.organizations;
            drop function app.has_work(uuid), app.organization_has_contract(uuid, date), app.check_organization(),
                app.check_commission_rate(), app.check_contract_change(), app.check_membership_end(), app.refuse_contract_change(),
                app.comparable_name(text);
            drop extension btree_gist;
            SQL);
    }
};
