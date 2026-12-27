<?php

namespace Tests\Support;

use App\Modules\Shared\Actor;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Consents without the way through HTTP, and what each person can do by SQL. Use together with CommitsData. */
trait OpensRecords
{
    /** Asked for and approved so long ago, through the functions of the database. Returns its id. */
    protected function consent(SignedIn $doctor, SignedIn $patient, string $age = '0 seconds'): string
    {
        $number = $this->fileNumber($patient);
        $request = Actor::run($doctor->id, $doctor->organization, fn () => DB::scalar('select request_id from app.request_consent(?, ?)', [$number, hash('sha256', $number)]));
        Actor::run($patient->id, null, fn () => DB::select("select * from app.answer_consent_request(?, 'approved')", [$request]));
        $consent = $this->owner()->table('consents')->where('request_id', $request)->value('id');
        $this->age('consents', $consent, $age);

        return $consent;
    }

    /** Inside Actor::run, by whoever acts there. */
    protected function allergy(string $patientId, string $substance): void
    {
        DB::select("select app.add_allergy(?, 'allergy', ?, null)", [$patientId, $substance]);
    }

    /** A new consent on the connection of the owner, while the application's own is at work. */
    protected function ownerConsent(SignedIn $doctor, SignedIn $patient): void
    {
        $old = (array) $this->owner()->table('consents')->where('doctor_user_id', $doctor->id)->first();
        $request = (array) $this->owner()->table('consent_requests')->where('id', $old['request_id'])->first();
        $id = $this->owner()->table('consent_requests')->insertGetId(array_diff_key($request, ['id' => 0]));
        $this->owner()->insert("insert into consents (request_id, patient_id, membership_id, doctor_user_id, organization_id, granted_at, expires_at)
            select ?, patient_id, membership_id, doctor_user_id, organization_id, now(), now() + interval '24 hours' from consents where id = ?", [$id, $old['id']]);
    }

    /** By the function that the patient's request calls, on a connection of its own. */
    protected function revokeNow(SignedIn $patient, string $consent): void
    {
        Actor::run($patient->id, null, fn () => DB::select('select app.revoke_consent(?)', [$consent]));
    }

    /** Work of the owner's connection as this person, for a trigger that asks who that is. */
    protected function ownerAs(SignedIn $who, Closure $work): mixed
    {
        return $this->owner()->transaction(function ($owner) use ($who, $work) {
            $owner->select("select set_config('app.user_id', ?, true), set_config('app.organization_id', ?, true)", [$who->id, $who->organization ?? '']);

            return $work($owner);
        });
    }

    /** What $then does while $first is not committed: its result, or 55P03 if it had to wait. Nothing is kept. */
    protected function whileOpen(SignedIn $who, Closure $first, SignedIn $other, Closure $then): mixed
    {
        $owner = $this->owner();
        $owner->beginTransaction();

        try {
            $owner->select("select set_config('app.user_id', ?, true), set_config('app.organization_id', ?, true)", [$who->id, $who->organization ?? '']);
            $first($owner);

            return $this->attempt($other, function () use ($then) {
                DB::statement("set local lock_timeout = '150ms'");

                return $then(DB::connection());
            });
        } finally {
            $owner->rollBack();
        }
    }

    protected function patientId(SignedIn $patient): string
    {
        return $this->patientRow($patient)->id;
    }

    protected function fileNumber(SignedIn $patient): string
    {
        return $this->patientRow($patient)->file_number;
    }

    protected function patientRow(SignedIn $patient): object
    {
        return Actor::run($patient->id, null, fn () => DB::table('patients')->where('user_id', $patient->id)->first());
    }

    /** As if it had been made so long ago. */
    protected function age(string $table, string $id, string $age): void
    {
        [$from, $life] = ['consents' => ['granted_at', '24 hours'], 'consent_requests' => ['created_at', '15 minutes']][$table];
        // Minutes and seconds alone would be read as hours and minutes.
        $age = preg_replace('/^([0-9]+:[0-9.]+) minutes$/', '0:$1', $age);
        $answered = $table === 'consent_requests' ? "answered_at = answered_at - interval '$age', " : '';
        $this->owner()->update("update $table set $answered$from = now() - interval '$age', expires_at = now() - interval '$age' + interval '$life' where id = ?", [$id]);
    }

    /** What the work returned, or the state of its error. Nothing is kept. */
    protected function attempt(SignedIn $person, Closure $work): int|string|bool|array|null
    {
        $result = null;

        try {
            Actor::run($person->id ?: null, $person->organization, function () use ($work, &$result) {
                $result = $work();
                throw new \RuntimeException('undo');
            });
        } catch (QueryException $e) {
            return $e->getCode();
        } catch (\RuntimeException) {
            return $result;
        }
    }
}
