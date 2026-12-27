<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Login must still find any account before anyone is the actor, so every row can be read. But an account
            -- can now be changed, and only by itself: an update that forgets its condition reaches one row at most.
            alter table app.users enable row level security;
            alter table app.users force row level security;
            create policy users_select on app.users for select to medova_app using (true);
            create policy users_insert on app.users for insert to medova_app with check (true);
            create policy users_own_update on app.users for update to medova_app
                using (id = (select app.current_user_id()))
                with check (id = (select app.current_user_id()));
            create policy users_owner on app.users to current_user using (true) with check (true);
            grant update (phone, phone_verified_at, email, email_verified_at, password) on app.users to medova_app;

            -- One session per device. The name is the keyed hash of the device id. The label is what the client says it is.
            alter table app.personal_access_tokens
                add column device_label text check (char_length(device_label) between 1 and 200),
                add constraint personal_access_tokens_device unique (tokenable_id, name);
            drop index app.personal_access_tokens_user; -- The new one starts with the same column.
            grant delete on app.personal_access_tokens to medova_app;

            -- Never emptied, not even by a recovery: it only decides about a notice and which failures are counted together.
            create table app.known_devices (
                user_id uuid not null references app.users (id) on delete cascade,
                device_hash text not null check (device_hash ~ '^[0-9a-f]{64}$'),
                first_seen_at timestamptz not null default now(),
                last_seen_at timestamptz not null default now(),
                primary key (user_id, device_hash)
            );

            alter table app.known_devices enable row level security;
            alter table app.known_devices force row level security;
            create policy known_devices_own on app.known_devices to medova_app
                using (user_id = (select app.current_user_id()))
                with check (user_id = (select app.current_user_id()));

            grant select, insert (user_id, device_hash), update (last_seen_at) on app.known_devices to medova_app;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop table app.known_devices;

            revoke delete on app.personal_access_tokens from medova_app;
            create index personal_access_tokens_user on app.personal_access_tokens (tokenable_id);
            alter table app.personal_access_tokens drop constraint personal_access_tokens_device, drop column device_label;

            revoke update (phone, phone_verified_at, email, email_verified_at, password) on app.users from medova_app;
            drop policy users_select on app.users;
            drop policy users_insert on app.users;
            drop policy users_own_update on app.users;
            drop policy users_owner on app.users;
            alter table app.users no force row level security;
            alter table app.users disable row level security;
            SQL);
    }
};
