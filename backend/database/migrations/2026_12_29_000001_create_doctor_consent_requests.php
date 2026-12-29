<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create index consent_requests_doctor on app.consent_requests (doctor_user_id, organization_id, created_at);

            -- What the doctor asked for in the current institution and can still use: pending, or approved with a consent that is
            -- active. Each row is what app.consent_request_status says, so that the list never tells more than the single request.
            -- A consent begins within 15 minutes of its request and lasts 24 hours, so nothing older counts; now() is never later
            -- than the clock that app.consent_request_status reads. A doctor may ask 20 times in an hour, so 500 leaves none out.
            create or replace function app.doctor_consent_requests()
                returns table (id uuid, status text, expires_at timestamptz, patient_id uuid, patient_name text, consent_expires_at timestamptz)
                language sql stable security definer set search_path = pg_catalog, app, pg_temp
                as $$
                    select r.id, s.status, s.expires_at, s.patient_id, s.patient_name, s.consent_expires_at
                    from app.consent_requests r cross join lateral app.consent_request_status(r.id) s
                    where r.doctor_user_id = app.current_user_id() and r.organization_id = app.current_organization_id()
                        and r.created_at > now() - interval '24 hours 15 minutes'
                        and (s.status = 'pending' or s.consent_expires_at is not null)
                    order by r.id desc limit 500
                $$;

            revoke execute on function app.doctor_consent_requests() from public;
            grant execute on function app.doctor_consent_requests() to medova_app;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop function app.doctor_consent_requests();
            drop index app.consent_requests_doctor;
            SQL);
    }
};
