<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- No row security: login must find an account before anyone is the actor. Only the Accounts module
            -- queries this table. Staff have no username, and no password until they accept their invitation.
            create table app.users (
                id uuid primary key,
                kind text not null check (kind in ('patient', 'staff')),
                username text check (username ~ '^[a-z][a-z0-9_]{3,29}$'),
                phone text not null check (phone ~ '^\+2189[0-9]{8}$'),
                phone_verified_at timestamptz,
                email text check (email = lower(email) and char_length(email) <= 254),
                email_verified_at timestamptz,
                password text check (password like '$argon2id$%'),
                created_at timestamptz not null default now(),
                check (kind = 'staff' or (username is not null and password is not null and (phone_verified_at is not null or email_verified_at is not null))),
                check (email is not null or email_verified_at is null)
            );

            -- Registration.php knows these three by name. An unverified contact never blocks anyone.
            create unique index users_username on app.users (username);
            create unique index users_verified_phone on app.users (phone) where phone_verified_at is not null;
            create unique index users_verified_email on app.users (lower(email)) where email_verified_at is not null;

            grant select on app.users to medova_app;
            grant insert (id, kind, username, phone, phone_verified_at, email, email_verified_at, password) on app.users to medova_app;

            -- user_id is null for a person without an account of their own, such as a child.
            -- 50 letters, with up to three marks each and single separators, need less than 250 characters.
            create table app.patients (
                id uuid primary key default uuidv7(),
                user_id uuid unique references app.users (id),
                file_number text not null unique check (file_number ~ '^MDV-[0-9]{10}$'),
                first_name text not null check (char_length(first_name) between 2 and 250 and first_name !~ '^[[:space:]\u00A0]*$'),
                father_name text not null check (char_length(father_name) between 2 and 250 and father_name !~ '^[[:space:]\u00A0]*$'),
                family_name text not null check (char_length(family_name) between 2 and 250 and family_name !~ '^[[:space:]\u00A0]*$'),
                birth_date date not null,
                sex text not null check (sex in ('male', 'female')),
                created_at timestamptz not null default now()
            );

            alter table app.patients enable row level security;
            alter table app.patients force row level security;
            create policy patients_own_select on app.patients for select to medova_app
                using (user_id = (select app.current_user_id()));
            create policy patients_own_insert on app.patients for insert to medova_app
                with check (user_id = (select app.current_user_id()));
            -- Without effect until a form that edits the profile grants update on its columns.
            create policy patients_own_update on app.patients for update to medova_app
                using (user_id = (select app.current_user_id()))
                with check (user_id = (select app.current_user_id()));

            grant select on app.patients to medova_app;
            grant insert (user_id, file_number, first_name, father_name, family_name, birth_date, sex) on app.patients to medova_app;

            -- Sanctum's table, with uuids. No row security: it is what identifies the actor. It holds hashes only.
            create table app.personal_access_tokens (
                id uuid primary key default uuidv7(),
                tokenable_type text not null check (tokenable_type = 'user'),
                tokenable_id uuid not null references app.users (id) on delete cascade,
                name text not null,
                token text not null unique check (token ~ '^[0-9a-f]{64}$'),
                abilities text not null,
                last_used_at timestamptz,
                expires_at timestamptz not null,
                created_at timestamptz not null default now()
            );
            create index personal_access_tokens_user on app.personal_access_tokens (tokenable_id);
            create index personal_access_tokens_expiry on app.personal_access_tokens (expires_at);
            grant select, insert, update (last_used_at) on app.personal_access_tokens to medova_app;

            -- Someone with a challenge is nobody yet, so no policy could say whose row it is. The application gets no
            -- access to the table at all, only to the functions below. They reach one row by its id, and none
            -- of them lists rows. The payload is encrypted, and the destination and code are keyed hashes. Without
            -- a code_hash no code fits.
            create table app.verification_codes (
                id uuid primary key default uuidv7(),
                purpose text not null check (purpose ~ '^[a-z][a-z0-9_]{2,63}$'),
                destination_hash text not null check (destination_hash ~ '^[0-9a-f]{64}$'),
                code_hash text check (code_hash ~ '^[0-9a-f]{64}$'),
                payload text,
                attempts smallint not null default 0 check (attempts between 0 and 5),
                expires_at timestamptz not null,
                check ((attempts = 5) = (payload is null))
            );
            create index verification_codes_destination on app.verification_codes (destination_hash);
            create index verification_codes_expiry on app.verification_codes (expires_at);

            alter table app.verification_codes enable row level security;
            alter table app.verification_codes force row level security;
            -- The owner, because the functions run as it and row security is forced on it too.
            create policy verification_codes_functions on app.verification_codes to current_user using (true) with check (true);

            -- The lifetime is decided here, so that the application cannot ask for a longer one.
            create or replace function app.issue_verification_code(p_purpose text, p_destination_hash text, p_code_hash text, p_payload text) returns uuid
                language sql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    insert into app.verification_codes (purpose, destination_hash, code_hash, payload, expires_at)
                    values (p_purpose, p_destination_hash, p_code_hash, p_payload,
                        now() + case p_purpose when 'invitation' then interval '48 hours' else interval '10 minutes' end)
                    returning id
                $$;

            -- Gives a challenge that is still open its code, or a new one. The destination stays the one it was made for.
            create or replace function app.fulfil_verification_code(p_id uuid, p_purpose text, p_destination_hash text, p_code_hash text, p_payload text) returns boolean
                language sql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    update app.verification_codes set code_hash = p_code_hash, payload = p_payload
                    where id = p_id and purpose = p_purpose and destination_hash = p_destination_hash and attempts < 5 and expires_at > now()
                    returning true
                $$;

            -- Older ones only, so that two sent at the same moment cannot remove each other.
            create or replace function app.replace_earlier_invitations(p_id uuid) returns void
                language sql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    delete from app.verification_codes earlier using app.verification_codes new
                    where new.id = p_id and new.purpose = 'invitation' and earlier.purpose = 'invitation'
                        and earlier.destination_hash = new.destination_hash and earlier.id < new.id
                $$;

            -- Counts a try and returns what is needed to check it, or nothing when no try is left. The caller must
            -- commit before it compares. The fifth try takes the payload out of the table, whatever its result.
            create or replace function app.try_verification_code(p_id uuid, p_purpose text) returns table (destination_hash text, code_hash text, payload text)
                language sql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    update app.verification_codes v
                    set attempts = v.attempts + 1, payload = case when v.attempts < 4 then v.payload end
                    where v.id = p_id and v.purpose = p_purpose and v.attempts < 5 and v.expires_at > now()
                    returning old.destination_hash, old.code_hash, old.payload
                $$;

            create or replace function app.remove_verification_code(p_id uuid) returns boolean
                language sql security definer set search_path = pg_catalog, app, pg_temp
                as $$ delete from app.verification_codes where id = p_id returning true $$;

            create or replace function app.purge_verification_codes() returns bigint
                language sql security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    with gone as (delete from app.verification_codes where expires_at <= now() returning 1)
                    select count(*) from gone
                $$;

            revoke execute on function app.issue_verification_code(text, text, text, text), app.fulfil_verification_code(uuid, text, text, text, text),
                app.replace_earlier_invitations(uuid), app.try_verification_code(uuid, text),
                app.remove_verification_code(uuid), app.purge_verification_codes() from public;
            grant execute on function app.issue_verification_code(text, text, text, text), app.fulfil_verification_code(uuid, text, text, text, text),
                app.replace_earlier_invitations(uuid), app.try_verification_code(uuid, text),
                app.remove_verification_code(uuid), app.purge_verification_codes() to medova_app;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop function app.issue_verification_code(text, text, text, text), app.fulfil_verification_code(uuid, text, text, text, text),
                app.replace_earlier_invitations(uuid), app.try_verification_code(uuid, text),
                app.remove_verification_code(uuid), app.purge_verification_codes();
            drop table app.verification_codes, app.personal_access_tokens, app.patients, app.users;
            SQL);
    }
};
