<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create table app.branches (
                id uuid primary key default uuidv7(),
                organization_id uuid not null references app.organizations (id),
                name text not null check (char_length(name) between 2 and 120 and name !~ '^[[:space:]\u00A0]*$'),
                created_at timestamptz not null default now(),
                unique (organization_id, id) -- For foreign keys, so that a row and its branch have the same institution.
            );
            create unique index branches_name on app.branches (organization_id, app.comparable_name(name));

            -- The name is the one under which the person works here, as this institution wrote it.
            -- What another institution wrote stays there.
            alter table app.staff_memberships
                add column branch_id uuid,
                add column full_name text not null check (char_length(full_name) between 2 and 120 and full_name !~ '^[[:space:]\u00A0]*$'),
                add foreign key (organization_id, branch_id) references app.branches (organization_id, id);
            create unique index staff_memberships_active_role on app.staff_memberships (organization_id, user_id, role) where ended_at is null;

            -- Nobody works at what the type of the institution does not offer. The application has the same table.
            create or replace function app.check_membership_role() returns trigger
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    if exists (
                        select from app.organizations where id = new.organization_id
                            and ((type = 'laboratory' and new.role in ('doctor', 'pharmacist')) or (type = 'pharmacy' and new.role in ('doctor', 'laboratory')))
                    ) then
                        raise exception 'this type of organization does not have this role' using errcode = 'check_violation';
                    end if;
                    return new;
                end $$;
            create trigger check_role before insert on app.staff_memberships
                for each row execute function app.check_membership_role();

            -- Whether the current user works there now in one of these roles. The institution must be active; whether it has a
            -- contract plays no part, because the records of its patients must stay within reach. Void without a password, as
            -- a platform role is.
            create or replace function app.has_organization_role(p_organization_id uuid, p_roles text[]) returns boolean
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select exists (
                        select from app.staff_memberships m
                            join app.organizations o on o.id = m.organization_id
                            join app.users u on u.id = m.user_id
                        where m.organization_id = p_organization_id and m.user_id = app.current_user_id() and m.ended_at is null
                            and m.role = any (p_roles) and o.status = 'active' and u.password is not null
                    )
                $$;

            -- Whoever acts in an institution is there only what they are there. Otherwise an administrator who also works
            -- in one would see all the others from it.
            create or replace function app.has_platform_role(p_role text) returns boolean
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select app.current_organization_id() is null and exists (
                        select from app.platform_roles r join app.users u on u.id = r.user_id
                        where r.user_id = app.current_user_id() and r.role = p_role and u.password is not null
                    )
                $$;

            -- Before an institution is chosen no policy shows a membership, so these two are for the person's own ones only.
            create or replace function app.my_memberships() returns table (id uuid, name text, type text, city text, status text, full_name text, role text, branch_id uuid)
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select o.id, o.name, o.type, o.city, o.status, m.full_name, m.role, m.branch_id
                    from app.staff_memberships m join app.organizations o on o.id = m.organization_id
                    where m.user_id = app.current_user_id() and m.ended_at is null
                    order by o.id, m.id
                $$;

            -- All roles at once, also while the institution is suspended. Its manager is replaced by an administrator only.
            create or replace function app.leave_organization(p_organization_id uuid) returns text
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    if exists (
                        select from app.staff_memberships
                        where organization_id = p_organization_id and user_id = app.current_user_id() and role = 'manager' and ended_at is null
                    ) then
                        return 'manager';
                    end if;
                    update app.staff_memberships set ended_at = now()
                    where organization_id = p_organization_id and user_id = app.current_user_id() and ended_at is null;
                    return case when found then 'left' else 'absent' end;
                end $$;

            -- Patients read the name of a doctor, so the institution vouches for it and nobody changes the own one. The policy
            -- for the update cannot say that, because a manager may end an own role.
            create or replace function app.check_membership_name() returns trigger
                language plpgsql
                as $$
                begin
                    if old.user_id = app.current_user_id() and not app.has_platform_role('administrator') then
                        raise exception 'nobody changes the own name' using errcode = 'insufficient_privilege';
                    end if;
                    return new;
                end $$;
            create trigger check_name before update on app.staff_memberships
                for each row when (old.full_name <> new.full_name) execute function app.check_membership_name();

            alter table app.branches enable row level security;
            alter table app.branches force row level security;
            create policy branches_functions on app.branches to current_user using (true) with check (true);

            -- The setting names the institution and grants nothing: the application could give it any value. So each of these
            -- policies asks for the role as well.
            create policy organizations_member on app.organizations for select to medova_app
                using (id = (select app.current_organization_id())
                    and (select app.has_organization_role(app.current_organization_id(), '{manager,reception,doctor,laboratory,pharmacist}')));
            create policy branches_member on app.branches for select to medova_app
                using (organization_id = (select app.current_organization_id())
                    and (select app.has_organization_role(app.current_organization_id(), '{manager,reception,doctor,laboratory,pharmacist}')));
            -- Colleagues see each other through functions, once something needs that, and with only what it needs.
            create policy staff_memberships_member on app.staff_memberships for select to medova_app
                using (organization_id = (select app.current_organization_id()) and user_id = (select app.current_user_id()) and ended_at is null
                    and (select app.has_organization_role(app.current_organization_id(), '{manager,reception,doctor,laboratory,pharmacist}')));

            create policy branches_manager_insert on app.branches for insert to medova_app
                with check (organization_id = (select app.current_organization_id())
                    and (select app.has_organization_role(app.current_organization_id(), '{manager}')));
            create policy branches_manager_update on app.branches for update to medova_app
                using (organization_id = (select app.current_organization_id())
                    and (select app.has_organization_role(app.current_organization_id(), '{manager}')))
                with check (organization_id = (select app.current_organization_id())
                    and (select app.has_organization_role(app.current_organization_id(), '{manager}')));

            -- With the ended ones, because an update may only leave a row that can still be read.
            create policy staff_memberships_manager on app.staff_memberships for select to medova_app
                using (organization_id = (select app.current_organization_id())
                    and (select app.has_organization_role(app.current_organization_id(), '{manager}')));
            -- A manager gives no role to themselves, but may end one that an administrator gave.
            create policy staff_memberships_manager_insert on app.staff_memberships for insert to medova_app
                with check (organization_id = (select app.current_organization_id()) and role <> 'manager' and user_id <> (select app.current_user_id())
                    and (select app.has_organization_role(app.current_organization_id(), '{manager}')));
            create policy staff_memberships_manager_update on app.staff_memberships for update to medova_app
                using (organization_id = (select app.current_organization_id()) and role <> 'manager'
                    and (select app.has_organization_role(app.current_organization_id(), '{manager}')))
                with check (organization_id = (select app.current_organization_id()) and role <> 'manager'
                    and (select app.has_organization_role(app.current_organization_id(), '{manager}')));

            -- What was agreed is between Medova and the manager. A void contract never came into force.
            create policy institution_contracts_manager on app.institution_contracts for select to medova_app
                using (organization_id = (select app.current_organization_id()) and voided_at is null
                    and (select app.has_organization_role(app.current_organization_id(), '{manager}')));
            create policy commission_rates_manager on app.commission_rates for select to medova_app
                using (exists (select from app.institution_contracts c
                        where c.id = contract_id and c.organization_id = (select app.current_organization_id()) and c.voided_at is null)
                    and (select app.has_organization_role(app.current_organization_id(), '{manager}')));

            grant select, insert (organization_id, name), update (name) on app.branches to medova_app;
            grant insert (branch_id, full_name), update (full_name) on app.staff_memberships to medova_app;

            revoke execute on function app.check_membership_role(), app.has_organization_role(uuid, text[]), app.my_memberships(),
                app.leave_organization(uuid) from public;
            grant execute on function app.has_organization_role(uuid, text[]), app.my_memberships(),
                app.leave_organization(uuid) to medova_app;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop policy organizations_member on app.organizations;
            drop policy institution_contracts_manager on app.institution_contracts;
            drop policy commission_rates_manager on app.commission_rates;
            drop policy staff_memberships_member on app.staff_memberships;
            drop policy staff_memberships_manager on app.staff_memberships;
            drop policy staff_memberships_manager_insert on app.staff_memberships;
            drop policy staff_memberships_manager_update on app.staff_memberships;
            drop trigger check_role on app.staff_memberships;
            drop trigger check_name on app.staff_memberships;
            drop index app.staff_memberships_active_role;
            alter table app.staff_memberships drop column branch_id, drop column full_name;
            drop table app.branches;

            create or replace function app.has_platform_role(p_role text) returns boolean
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select exists (
                        select from app.platform_roles r join app.users u on u.id = r.user_id
                        where r.user_id = app.current_user_id() and r.role = p_role and u.password is not null
                    )
                $$;
            drop function app.check_membership_role(), app.has_organization_role(uuid, text[]), app.my_memberships(),
                app.leave_organization(uuid), app.check_membership_name();
            SQL);
    }
};
