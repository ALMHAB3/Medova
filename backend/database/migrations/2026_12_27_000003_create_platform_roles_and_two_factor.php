<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Of this session. A new login is a new row, which has not passed.
            alter table app.personal_access_tokens add column two_factor_passed_at timestamptz;
            grant update (two_factor_passed_at) on app.personal_access_tokens to medova_app;

            -- Encrypted by the application. A new app waits in pending_secret until it is confirmed. A time step (30
            -- seconds) that was used, and those before it, cannot be used again.
            create table app.two_factor_secrets (
                user_id uuid primary key references app.users (id) on delete cascade,
                secret text,
                pending_secret text,
                last_used_step bigint,
                check ((secret is null) = (last_used_step is null))
            );
            create table app.two_factor_recovery_codes (
                user_id uuid not null references app.users (id) on delete cascade,
                code_hash text not null check (code_hash ~ '^[0-9a-f]{64}$'),
                primary key (user_id, code_hash)
            );

            alter table app.two_factor_secrets enable row level security;
            alter table app.two_factor_secrets force row level security;
            alter table app.two_factor_recovery_codes enable row level security;
            alter table app.two_factor_recovery_codes force row level security;
            create policy two_factor_secrets_own on app.two_factor_secrets to medova_app
                using (user_id = (select app.current_user_id()))
                with check (user_id = (select app.current_user_id()));
            create policy two_factor_recovery_codes_own on app.two_factor_recovery_codes to medova_app
                using (user_id = (select app.current_user_id()))
                with check (user_id = (select app.current_user_id()));
            create policy two_factor_secrets_functions on app.two_factor_secrets to current_user using (true) with check (true);
            create policy two_factor_recovery_codes_functions on app.two_factor_recovery_codes to current_user using (true) with check (true);

            grant select, insert (user_id, pending_secret), update (secret, pending_secret, last_used_step) on app.two_factor_secrets to medova_app;
            grant select, insert (user_id, code_hash), delete on app.two_factor_recovery_codes to medova_app;

            create table app.platform_roles (
                user_id uuid not null,
                user_kind text not null generated always as ('staff') stored,
                role text not null check (role in ('administrator', 'support', 'finance')),
                granted_at timestamptz not null default now(),
                primary key (user_id, role),
                foreign key (user_id, user_kind) references app.users (id, kind)
            );
            alter table app.platform_roles enable row level security;
            alter table app.platform_roles force row level security;
            create policy platform_roles_functions on app.platform_roles to current_user using (true) with check (true);

            -- A role is void while its person has no password: until the invitation is accepted, and again after a reset.
            create or replace function app.has_platform_role(p_role text) returns boolean
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select exists (
                        select from app.platform_roles r join app.users u on u.id = r.user_id
                        where r.user_id = app.current_user_id() and r.role = p_role and u.password is not null
                    )
                $$;

            create policy platform_roles_select on app.platform_roles for select to medova_app
                using (user_id = (select app.current_user_id()) or (select app.has_platform_role('administrator')));
            grant select on app.platform_roles to medova_app;

            -- The application cannot write to the table. These functions are the only way, one at a time: the lock comes
            -- first, so that each check sees what the change before it left.
            create or replace function app.grant_platform_role(p_user_id uuid, p_role text) returns text
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    lock table app.platform_roles in share row exclusive mode;
                    if not app.has_platform_role('administrator') then
                        return 'forbidden';
                    end if;
                    insert into app.platform_roles (user_id, role) values (p_user_id, p_role) on conflict do nothing;
                    return case when found then 'granted' else 'present' end;
                end $$;

            create or replace function app.remove_platform_role(p_user_id uuid, p_role text) returns text
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    lock table app.platform_roles in share row exclusive mode;
                    if not app.has_platform_role('administrator') then
                        return 'forbidden';
                    end if;
                    -- One who has not accepted yet does not count.
                    if p_role = 'administrator' and not exists (
                        select from app.platform_roles r join app.users u on u.id = r.user_id
                        where r.role = 'administrator' and r.user_id <> p_user_id and u.password is not null
                    ) then
                        return 'last';
                    end if;
                    delete from app.platform_roles where user_id = p_user_id and role = p_role;
                    return case when found then 'removed' else 'absent' end;
                end $$;

            create or replace function app.grant_first_administrator(p_user_id uuid) returns boolean
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    lock table app.platform_roles in share row exclusive mode;
                    if exists (select from app.platform_roles where role = 'administrator') then
                        return false;
                    end if;
                    insert into app.platform_roles (user_id, role) values (p_user_id, 'administrator');
                    return true;
                end $$;

            -- One for each invited person: a new token replaces the earlier one. Closed to the application, as
            -- verification_codes is and for the same reason. It holds a keyed hash only.
            create table app.staff_invitations (
                user_id uuid primary key,
                user_kind text not null generated always as ('staff') stored,
                token_hash text not null unique check (token_hash ~ '^[0-9a-f]{64}$'),
                expires_at timestamptz not null,
                foreign key (user_id, user_kind) references app.users (id, kind) on delete cascade
            );
            alter table app.staff_invitations enable row level security;
            alter table app.staff_invitations force row level security;
            create policy staff_invitations_functions on app.staff_invitations to current_user using (true) with check (true);

            -- Returns nothing for an account that has a password. The lock waits for an acceptance that is under way.
            create or replace function app.renew_invitation(p_user_id uuid, p_token_hash text) returns boolean
                language sql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    insert into app.staff_invitations (user_id, token_hash, expires_at)
                    select id, p_token_hash, now() + interval '48 hours' from app.users
                    where id = p_user_id and kind = 'staff' and password is null for update
                    on conflict (user_id) do update set token_hash = excluded.token_hash, expires_at = excluded.expires_at
                    returning true
                $$;

            create or replace function app.invited_user(p_token_hash text) returns uuid
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$ select user_id from app.staff_invitations where token_hash = p_token_hash and expires_at > now() $$;

            create or replace function app.end_invitation(p_token_hash text) returns boolean
                language sql security definer set search_path = pg_catalog, app, pg_temp
                as $$ delete from app.staff_invitations where token_hash = p_token_hash and expires_at > now() returning true $$;

            -- Only of someone who has never accepted: any other email may be confirmed.
            create or replace function app.set_invited_email(p_user_id uuid, p_email text) returns void
                language sql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    update app.users set email = p_email
                    where id = p_user_id and kind = 'staff' and password is null and phone_verified_at is null
                $$;

            -- Work is a platform role. A later migration that adds other work, such as in an institution, adds it here.
            create or replace function app.end_invitation_without_work(p_user_id uuid) returns boolean
                language sql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    delete from app.staff_invitations
                    where user_id = p_user_id and not exists (select from app.platform_roles where user_id = p_user_id)
                    returning true
                $$;

            -- Leaves the account as if it had been invited only now, but with its verified contacts. An invitation from
            -- before must not work again. The first lock is that of the roles, because this makes them void: two
            -- administrators who reset each other would otherwise leave none. The second holds the person's row until the
            -- caller has ended their sessions as well. Never for oneself.
            create or replace function app.reset_staff_account(p_user_id uuid) returns boolean
                language plpgsql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                begin
                    lock table app.platform_roles in share row exclusive mode;
                    if not app.has_platform_role('administrator') or p_user_id = app.current_user_id() then
                        return false;
                    end if;
                    update app.users set password = null where id = p_user_id and kind = 'staff';
                    if not found then
                        return false;
                    end if;
                    delete from app.two_factor_secrets where user_id = p_user_id;
                    delete from app.two_factor_recovery_codes where user_id = p_user_id;
                    delete from app.staff_invitations where user_id = p_user_id;
                    return true;
                end $$;

            revoke execute on function app.has_platform_role(text), app.grant_platform_role(uuid, text), app.remove_platform_role(uuid, text),
                app.grant_first_administrator(uuid), app.reset_staff_account(uuid), app.renew_invitation(uuid, text),
                app.invited_user(text), app.end_invitation(text),
                app.set_invited_email(uuid, text), app.end_invitation_without_work(uuid) from public;
            grant execute on function app.has_platform_role(text), app.grant_platform_role(uuid, text), app.remove_platform_role(uuid, text),
                app.grant_first_administrator(uuid), app.reset_staff_account(uuid), app.renew_invitation(uuid, text),
                app.invited_user(text), app.end_invitation(text),
                app.set_invited_email(uuid, text), app.end_invitation_without_work(uuid) to medova_app;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop table app.staff_invitations, app.platform_roles, app.two_factor_recovery_codes, app.two_factor_secrets;
            drop function app.has_platform_role(text), app.grant_platform_role(uuid, text), app.remove_platform_role(uuid, text),
                app.grant_first_administrator(uuid), app.reset_staff_account(uuid), app.renew_invitation(uuid, text),
                app.invited_user(text), app.end_invitation(text),
                app.set_invited_email(uuid, text), app.end_invitation_without_work(uuid);

            alter table app.personal_access_tokens drop column two_factor_passed_at;
            SQL);
    }
};
