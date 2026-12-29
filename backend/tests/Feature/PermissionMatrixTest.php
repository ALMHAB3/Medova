<?php

namespace Tests\Feature;

use App\Modules\Accounts\Invitations;
use App\Modules\Accounts\User;
use App\Modules\Accounts\VerificationCodes;
use App\Modules\Shared\Actor;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\Actors;
use Tests\Support\AddsOrganizations;
use Tests\Support\CommitsData;
use Tests\Support\OpensRecords;
use Tests\Support\RegistersPatients;
use Tests\Support\SignedIn;
use Tests\Support\SignsIn;
use Tests\Support\SignsInStaff;
use Tests\TestCase;

/**
 * Who may do what: every address of the server, tried by every kind of person.
 *
 * What a person becomes later is tested elsewhere: a suspended institution, someone who was removed and a contract that ended in
 * IsolationTest, a consent that ended in RecordAccessTest and ConsentTest, a session that ended in SessionsTest.
 */
class PermissionMatrixTest extends TestCase
{
    use AddsOrganizations, CommitsData, OpensRecords, RegistersPatients, SignsIn, SignsInStaff;

    /**
     * How to read it. Each block says who may do what is listed below it. The number before an address is the answer to those who may.
     *
     *   yes  it is done, for the own account, file or institution where there is one
     *   401  refused: log in first
     *   403  refused: finish two-factor first
     *   404  refused, with the same answer as if it did not exist
     *   422  refused with a reason: a manager cannot leave before another one is appointed
     *
     * guest زائر · patient المريض · other-patient مريض آخر · doctor طبيب معه موافقة المريض · doctor-no-consent طبيب دون موافقة ·
     * doctor-elsewhere طبيب في مؤسسة أخرى · reception الاستقبال · manager مدير المؤسسة · laboratory المختبر · pharmacist الصيدلي ·
     * administrator مدير المنصة · support الدعم · finance المالية · before-two-factor موظف لم يكمل التحقق بخطوتين
     *
     * All the people of an institution are in the same one, but for doctor-elsewhere. "doctor" has the consent of "patient". The last
     * one has the right password and would otherwise be allowed the most: an administrator, and a doctor there with the consent.
     */
    private const TABLE = <<<'TABLE'
                                                                  guest  patient  other-patient  doctor  doctor-no-consent  doctor-elsewhere  reception  manager  laboratory  pharmacist  administrator  support  finance  before-two-factor

        Anyone, also without an account                           yes    yes      yes            yes     yes                yes               yes        yes      yes         yes         yes            yes      yes      yes
            200 GET health
            202 POST auth/register
            201 POST auth/register/verify
            200 POST auth/login
            202 POST auth/recover
            204 POST auth/recover/complete
            204 POST auth/invitation/accept

        The server itself, and nobody from outside                404    404      404            404     404                404               404        404      404         404         404            404      404      404
            200 GET ready

        The own sessions, password, phone and email               401    yes      yes            yes     yes                yes               yes        yes      yes         yes         yes            yes      yes      403
            200 GET auth/sessions
            204 DELETE auth/sessions/{id}
            204 POST auth/password
            202 POST auth/contacts
            204 POST auth/contacts/verify

        Logging out                                               401    yes      yes            yes     yes                yes               yes        yes      yes         yes         yes            yes      yes      yes
            204 POST auth/logout

        The own second step                                       401    404      404            yes     yes                yes               yes        yes      yes         yes         yes            yes      yes      yes
            200 POST auth/two-factor/setup
            200 POST auth/two-factor/confirm
            204 POST auth/two-factor/verify

        A patient, about the own file                             401    yes      yes            404     404                404               404        404      404         404         404            404      404      404
            200 GET me
            200 GET me/consent-requests
            200 GET me/consents
            200 GET me/allergies
            201 POST me/allergies
            201 POST me/allergies/none-known
            200 GET me/access-log

        What belongs to the patient of this test                  401    yes      404            404     404                404               404        404      404         404         404            404      404      404
            204 POST me/consent-requests/{consentRequest}/approve
            204 POST me/consent-requests/{consentRequest}/decline
            204 DELETE me/consents/{consent}
            200 DELETE me/allergies/{allergy}

        The list of the own institutions                          401    404      404            yes     yes                yes               yes        yes      yes         yes         yes            yes      yes      403
            200 GET auth/organizations

        Leaving the institution                                   401    404      404            yes     yes                404               yes        422      yes         yes         404            404      404      403
            204 DELETE auth/organizations/{organization}

        The own institution                                       401    404      404            yes     yes                yes               yes        yes      yes         yes         404            404      404      403
            200 GET organization

        The manager, in the own institution                       401    404      404            404     404                404               404        yes      404         404         404            404      404      403
            200 GET organization/contracts
            201 POST organization/branches
            200 PATCH organization/branches/{branch}
            200 GET organization/staff
            201 POST organization/staff
            200 PATCH organization/staff/{membership}
            204 DELETE organization/staff/{membership}
            202 POST organization/staff/{membership}/invitation

        Any doctor, asking a patient for consent                  401    404      404            yes     yes                yes               404        404      404         404         404            404      404      403
            202 POST organization/consent-requests
            200 GET organization/consent-requests

        The doctor to whom the patient said yes                   401    404      404            yes     404                404               404        404      404         404         404            404      404      403
            200 GET organization/consent-requests/{consentRequest}
            200 GET organization/patients/{patient}/allergies
            201 POST organization/patients/{patient}/allergies
            201 POST organization/patients/{patient}/allergies/none-known
            204 DELETE organization/patients/{patient}/allergies/{allergy}

        Administrators of Medova                                  401    404      404            404     404                404               404        404      404         404         yes            404      404      403
            200 GET admin/platform-staff
            201 POST admin/platform-staff
            204 DELETE admin/platform-staff/{user}/roles/{role}
            200 POST admin/platform-staff/{user}/two-factor/reset
            204 POST admin/platform-staff/{user}/invitation
            200 GET admin/security-alerts
            204 POST admin/security-alerts/{alert}/seen
            201 POST admin/organizations
            201 POST admin/organizations/{organization}/contracts
            200 POST admin/organizations/{organization}/manager
            204 POST admin/organizations/{organization}/invitation
            204 POST admin/organizations/{organization}/suspend
            204 POST admin/organizations/{organization}/reactivate
            200 GET admin/organizations/{organization}/staff
            201 POST admin/organizations/{organization}/staff
            200 PATCH admin/organizations/{organization}/staff/{membership}
            204 DELETE admin/organizations/{organization}/staff/{membership}
            200 POST admin/staff/{user}/two-factor/reset

        Administrators and finance                                401    404      404            404     404                404               404        404      404         404         yes            404      yes      403
            200 GET admin/organizations
            200 GET admin/organizations/{organization}
        TABLE;

    /** What succeeds for nobody here, and why. */
    private const NEVER_DONE = ['GET ready' => 'Asked from outside. That the server itself gets an answer is in ReadinessTest.'];

    private const NAMES = ['first_name' => 'مريضةالمصفوفة', 'father_name' => 'والدالمصفوفة', 'family_name' => 'عائلةالمصفوفة'];

    private const SUBSTANCES = ['patient' => 'مادةالمريضة', 'doctor' => 'مادةالطبيب'];

    /** Of both doctors, for the lists of what they asked, got and read. */
    private const DOCTOR = 'طبيبالمصفوفة';

    /** That what must not be seen by others is there to be seen. */
    private const SHOWN = [
        'GET me' => self::NAMES['family_name'],
        'GET me/allergies' => self::SUBSTANCES['doctor'],
        'GET me/consent-requests' => self::DOCTOR,
        'GET me/consents' => self::DOCTOR,
        'GET me/access-log' => self::DOCTOR,
        'GET organization/patients/{patient}/allergies' => self::SUBSTANCES['patient'],
        'GET organization/consent-requests' => self::NAMES['family_name'],
        'GET organization/consent-requests/{consentRequest}' => self::NAMES['family_name'],
    ];

    /** @var array<string, ?SignedIn> */
    private array $people;

    private string $institution;

    private string $patient;

    private int $phones = 0;

    /** @param  array<string, string>  $expected */
    #[DataProvider('routes')]
    public function test_each_person_gets_the_answer_of_the_table(string $route, int $done, array $expected): void
    {
        $this->people = $this->people();
        $this->patient = $this->patientId($this->people['patient']);
        if (! str_ends_with($route, 'none-known')) { // Which is refused beside an allergy.
            foreach (self::SUBSTANCES as $author => $substance) {
                $who = $this->people[$author];
                Actor::run($who->id, $who->organization, function () use ($author, $substance) {
                    $author === 'doctor' && DB::select("select app.open_record(?, 'allergies')", [$this->patient]);
                    $this->allergy($this->patient, $substance);
                });
            }
        }

        // First those who are refused, so that what they ask for is still there.
        asort($expected);
        foreach ($expected as $person => $answer) {
            [$ids, $body] = $this->request($route, $person);
            $before = $this->everything();

            $response = $this->ask($person, $route, $ids, $body);

            $what = "$person: $route";
            $this->assertSame($answer === 'yes' ? $done : (int) $answer, $response->status(), "$what\n".$response->getContent());
            $this->assertSame($answer !== 'yes' || str_starts_with($route, 'GET '), $before === $this->everything(), "$what: what was saved or sent");
            $this->assertSame([], $this->leaks($person, $response), $what);

            if ($answer === 'yes') {
                if (in_array($person, ['patient', 'doctor'], true) && isset(self::SHOWN[$route])) {
                    $this->assertStringContainsString(self::SHOWN[$route], $this->text($response), $what);
                }
            } elseif ($answer !== '422') {
                // As if nothing of this were there: other ids, or an address that does not exist.
                $unknown = array_map(fn (string $id) => Str::isUuid($id) ? (string) Str::uuid7() : $id, $ids);
                $other = $answer === '404' && $ids === [] ? $this->ask($person, 'GET no-such-address') : $this->ask($person, $route, $unknown, $body);
                $this->assertSame($this->whole($other), $this->whole($response), "$what: tells what exists");
            }
        }
    }

    /** A new route or kind of person must be added to the table. */
    public function test_the_table_names_every_route_and_person_once(): void
    {
        $this->assertSame([], $this->faults(self::TABLE));
    }

    /** @param  list<string>  $faults */
    #[DataProvider('gaps')]
    public function test_a_gap_in_the_table_is_found(string $from, string $to, array $faults): void
    {
        $this->assertSame($faults, $this->faults(preg_replace($from, $to, self::TABLE, 1, $count)));
        $this->assertSame(1, $count);
    }

    /** @return array<string, array{string, string, list<string>}> */
    public static function gaps(): array
    {
        return [
            'a route that is not named' => ['/^ +200 GET me\n/m', '', ['GET me: not in the table']],
            'a route that is gone' => ['/^( +)200 GET me\n/m', "$0\${1}200 GET me/old\n", ['GET me/old: no such route']],
            'a route twice' => ['/^( +)200 GET me\n/m', '$0$0', ['GET me: twice']],
            'a person who is missing' => ['/ support /', ' ', ['the people are not those of this test', ...array_fill(0, 15, '14 answers for 13 people')]],
            'an answer that is missing' => ['/^(The own institution +401 +)404/m', '$1', ['13 answers for 14 people', 'GET organization: not in the table']],
            'an answer that means nothing' => ['/^(The own institution +)401/m', '${1}200', ['200: not an answer']],
            'something that nobody may do' => ['/^(Logging out +401).*$/m', '$1'.str_repeat(' 404', 13), ['POST auth/logout: done for nobody']],
            'a line that is neither' => ['/^( +)200 GET me\n/m', "$0$1GET me/new\n", ['not a line of the table: GET me/new']],
        ];
    }

    /** @return iterable<string, array{string, int, array<string, string>}> */
    public static function routes(): iterable
    {
        foreach (self::read(self::TABLE)['routes'] as $route => [$done, $answers]) {
            yield $route => [$route, $done, $answers];
        }
    }

    /** @return array{people: list<string>, routes: array<string, array{int, array<string, string>}>, faults: list<string>} */
    private static function read(string $table): array
    {
        $lines = array_values(array_filter(explode("\n", $table), fn (string $line) => trim($line) !== ''));
        $people = preg_split('/\s+/', trim(array_shift($lines)));
        [$routes, $faults, $answers] = [[], [], null];

        foreach ($lines as $line) {
            if (preg_match('/^ {4}(\d{3}) ([A-Z]+ \S+)$/D', $line, $route) === 1) {
                isset($routes[$route[2]]) && $faults[] = "$route[2]: twice";
                $answers !== null && $routes[$route[2]] = [(int) $route[1], $answers];
            } elseif (preg_match('/^(\S.*?) {2,}(\S.*)$/D', $line, $block) === 1) {
                $values = preg_split('/\s+/', $block[2]);
                foreach (array_diff($values, ['yes', '401', '403', '404', '422']) as $value) {
                    $faults[] = "$value: not an answer";
                }
                $fits = count($values) === count($people);
                $fits || $faults[] = count($values).' answers for '.count($people).' people';
                $answers = $fits ? array_combine($people, $values) : null;
            } else {
                $faults[] = 'not a line of the table: '.trim($line);
            }
        }

        return ['people' => $people, 'routes' => $routes, 'faults' => $faults];
    }

    /** @return list<string> */
    private function faults(string $table): array
    {
        ['people' => $people, 'routes' => $routes, 'faults' => $faults] = self::read($table);

        if ($people !== array_keys($this->people())) {
            return ['the people are not those of this test', ...$faults]; // Then no route has its answers.
        }
        $registered = array_map(fn ($route) => $route->methods()[0].' '.Str::after($route->uri(), 'api/v1/'), Route::getRoutes()->getRoutes());

        foreach (array_diff($registered, array_keys($routes)) as $route) {
            $faults[] = "$route: not in the table";
        }
        foreach (array_diff(array_keys($routes), $registered) as $route) {
            $faults[] = "$route: no such route";
        }
        foreach ($routes as $route => [, $answers]) {
            if (in_array('yes', $answers, true) === isset(self::NEVER_DONE[$route])) {
                $faults[] = "$route: done for nobody";
            }
        }

        return $faults;
    }

    /** @return array<string, ?SignedIn> */
    private function people(): array
    {
        $this->institution = $here = Actors::organization(name: 'مستشفى المصفوفة');
        $people = [
            'guest' => null,
            'patient' => Actors::patient(self::NAMES),
            'other-patient' => Actors::patient(),
            'doctor' => Actors::doctor($here),
            'doctor-no-consent' => Actors::doctor($here),
            'doctor-elsewhere' => Actors::doctor(Actors::organization(name: 'مستشفى آخر')),
            'reception' => Actors::reception($here),
            'manager' => Actors::manager($here),
            'laboratory' => Actors::laboratory($here),
            'pharmacist' => Actors::pharmacist($here),
            'administrator' => Actors::administrator(),
            'support' => Actors::support(),
            'finance' => Actors::finance(),
            'before-two-factor' => Actors::administrator()->in($here),
        ];
        $last = $people['before-two-factor'];
        Actors::member($here, 'doctor', $last->id);
        $this->owner()->table('staff_memberships')->whereIn('user_id', [$people['doctor']->id, $people['doctor-elsewhere']->id])->update(['full_name' => self::DOCTOR]);
        $this->consent($people['doctor'], $people['patient']);
        $this->consent($last, $people['patient']);
        $this->owner()->table('personal_access_tokens')->where('tokenable_id', $last->id)->update(['two_factor_passed_at' => null]);

        return $people;
    }

    /**
     * What this person would send to succeed, if they may: the ids in the address, and the body. Makes what is needed for that.
     *
     * @return array{array<string, string>, array<string, mixed>}
     */
    private function request(string $route, string $person): array
    {
        $own = $this->people[$person] ?? $this->people['patient']; // A guest tries with what belongs to the patient.
        $here = ['organization' => $this->institution];
        $entry = fn (string $author) => $this->owner()->table('allergies')->where('recorded_by', $this->people[$author]->id)->value('id');
        $consent = fn (string $column) => $this->owner()->table('consents')->where('doctor_user_id', $this->people['doctor']->id)->value($column);

        return match ($route) {
            'GET health', 'GET auth/sessions', 'POST auth/logout', 'GET me', 'GET me/consents', 'GET me/allergies',
            'POST me/allergies/none-known', 'POST auth/two-factor/setup', 'GET auth/organizations', 'GET organization', 'GET organization/contracts', 'GET organization/staff',
            'GET organization/consent-requests',
            'GET admin/platform-staff', 'GET admin/organizations' => [[], []],
            'GET ready' => $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5']) ? [[], []] : [],

            'POST auth/register' => [[], $this->newPatient()],
            'POST auth/register/verify' => [[], ['challenge_id' => $this->as(null)->challenge($this->newPatient()), 'code' => $this->sender->lastCode()]],
            'POST auth/login' => [[], ['app' => 'patient', 'login' => Actors::phone(Actors::patient()->id), 'password' => self::PASSWORD, 'device_id' => self::NEW_DEVICE]],
            'POST auth/recover' => [[], ['app' => 'patient', 'login' => Actors::phone(Actors::patient()->id)]],
            'POST auth/recover/complete' => [[], ['app' => 'patient', 'challenge_id' => $this->recover(Actors::phone(Actors::patient()->id)), 'code' => $this->sender->lastCode(), 'password' => self::NEW_PASSWORD]],
            'POST auth/invitation/accept' => [[], ['token' => $this->invited(Actors::member($this->institution, 'reception')), 'password' => self::PASSWORD]],

            'DELETE auth/sessions/{id}' => [['id' => $this->secondSession($own)], []],
            'POST auth/password' => [[], ['current' => self::PASSWORD, 'new' => self::NEW_PASSWORD]],
            'POST auth/contacts' => [[], ['channel' => 'sms', 'to' => $this->phone(), 'password' => self::PASSWORD]],
            'POST auth/contacts/verify' => [[], ['challenge_id' => $this->contactChallenge($own), 'code' => $this->sender->lastCode()]],
            'POST auth/two-factor/confirm' => [[], ['code' => $this->authenticator($own, 'pending_secret')]],
            'POST auth/two-factor/verify' => [[], ['code' => $this->authenticator($own, 'secret')]],
            'DELETE auth/organizations/{organization}' => [$here, []],

            'POST me/consent-requests/{consentRequest}/approve', 'POST me/consent-requests/{consentRequest}/decline' => [['consentRequest' => $this->openRequest()], []],
            'DELETE me/consents/{consent}' => [['consent' => $consent('id')], []],
            'GET me/consent-requests' => $this->openRequest() ? [[], []] : [],
            'GET me/access-log' => $this->ask('doctor', 'GET organization/patients/{patient}/allergies', ['patient' => $this->patient])->isOk() ? [[], []] : [],
            'POST me/allergies' => [[], ['substance' => 'غبار الاختبار']],
            'DELETE me/allergies/{allergy}' => [['allergy' => $entry('patient')], []],

            'POST organization/branches' => [[], ['name' => 'فرع الاختبار']],
            'PATCH organization/branches/{branch}' => [['branch' => $this->owner()->table('branches')->insertGetId(['organization_id' => $this->institution, 'name' => 'فرع '.$this->letters()])], ['name' => 'فرع جديد']],
            'POST organization/staff' => [[], ['phone' => $this->phone(), 'full_name' => 'موظف جديد', 'role' => 'reception']],
            'PATCH organization/staff/{membership}' => [['membership' => $this->colleague()], ['full_name' => 'اسم آخر']],
            'DELETE organization/staff/{membership}' => [['membership' => $this->colleague()], []],
            'POST organization/staff/{membership}/invitation' => [['membership' => $this->colleague(pending: true)], []],
            'POST organization/consent-requests' => [[], ['file_number' => $this->fileNumber($this->people['patient'])]],
            'GET organization/consent-requests/{consentRequest}' => [['consentRequest' => $consent('request_id')], []],
            'GET organization/patients/{patient}/allergies', 'POST organization/patients/{patient}/allergies/none-known' => [['patient' => $this->patient], []],
            'POST organization/patients/{patient}/allergies' => [['patient' => $this->patient], ['substance' => 'غبار الاختبار']],
            'DELETE organization/patients/{patient}/allergies/{allergy}' => [['patient' => $this->patient, 'allergy' => $entry('doctor')], []],

            'POST admin/platform-staff' => [[], ['phone' => $this->phone(), 'role' => 'support']],
            'DELETE admin/platform-staff/{user}/roles/{role}' => [['user' => Actors::support()->id, 'role' => 'support'], []],
            'POST admin/platform-staff/{user}/two-factor/reset' => [['user' => Actors::support()->id], []],
            'POST admin/platform-staff/{user}/invitation' => [['user' => $this->pending(Actors::support()->id)], []],
            'GET admin/security-alerts' => $this->alert() ? [[], []] : [],
            'POST admin/security-alerts/{alert}/seen' => [['alert' => $this->alert()], ['changed_at' => '2026-12-01T10:00:00.000000Z']],
            'POST admin/organizations' => [[], $this->valid(['manager_phone' => $this->phone()])],
            'GET admin/organizations/{organization}', 'GET admin/organizations/{organization}/staff' => [$here, []],
            'POST admin/organizations/{organization}/contracts' => [$here, ['contract' => $this->contract(['reference' => 'T-2', 'starts_on' => $this->day(5)]), 'rates' => ['consultation' => 777]]],
            'POST admin/organizations/{organization}/manager' => [$here, ['phone' => $this->phone(), 'manager_name' => 'مدير جديد']],
            'POST admin/organizations/{organization}/invitation' => [['organization' => $new = Actors::organization(), 'manager' => $this->pending(Actors::manager($new)->id)], []],
            'POST admin/organizations/{organization}/suspend' => [$here, ['reason' => 'contract_breach']],
            'POST admin/organizations/{organization}/reactivate' => [['organization' => $this->suspended()], []],
            'POST admin/organizations/{organization}/staff' => [$here, ['phone' => $this->phone(), 'full_name' => 'موظف جديد', 'role' => 'reception']],
            'PATCH admin/organizations/{organization}/staff/{membership}' => [$here + ['membership' => $this->colleague()], ['full_name' => 'اسم آخر']],
            'DELETE admin/organizations/{organization}/staff/{membership}' => [$here + ['membership' => $this->colleague()], []],
            'POST admin/staff/{user}/two-factor/reset' => [['user' => Actors::member($this->institution, 'reception')], []],
        };
    }

    /**
     * @param  array<string, string>  $ids
     * @param  array<string, mixed>  $body
     */
    private function ask(string $person, string $route, array $ids = [], array $body = []): TestResponse
    {
        [$method, $path] = explode(' ', $route);
        $who = $this->people[$person];

        // Everyone names the institution, or nobody but its staff could get past that question.
        return $this->as($who)->withHeader('X-Organization-Id', $who?->organization ?? $this->institution)
            ->json($method, '/api/v1/'.preg_replace_callback('/\{(\w+)}/', fn (array $name) => $ids[$name[1]], $path), $body);
    }

    /** All that is saved, but for the audit, when a session was last used and known_devices, which the owner cannot read; and how much was sent. */
    private function everything(): array
    {
        $tables = array_column($this->owner()->select("select tablename from pg_tables where schemaname = 'app' and tablename not in ('audit_logs', 'migrations') order by 1"), 'tablename');
        $rows = $this->owner()->select(implode(' union all ', array_map(fn (string $table) => "select '$table' as name, md5(string_agg(line, '' order by line)) as rows from (select (to_jsonb(t) - 'last_used_at')::text as line from app.$table t) l", $tables)));

        return array_column($rows, 'rows', 'name') + ['codes' => count($this->sender->codes), 'notices' => count($this->sender->notices), 'invitations' => count($this->sender->invitations)];
    }

    /** What the answer says of the patient to someone else, or of the institution to someone who works in another. */
    private function leaks(string $person, TestResponse $response): array
    {
        $patient = $this->people['patient'];
        $secrets = in_array($person, ['patient', 'doctor'], true) ? [] : [...self::NAMES, ...self::SUBSTANCES, $this->patient, $patient->id, $this->fileNumber($patient), Actors::phone($patient->id)];
        if ($person === 'other-patient') {
            $secrets[] = self::DOCTOR;
        }
        if ($person === 'doctor-elsewhere') {
            array_push($secrets, $this->institution, 'مستشفى المصفوفة');
        }

        return array_values(array_filter($secrets, fn (string $secret) => str_contains($this->text($response), $secret)));
    }

    /** With the letters as they are, and not as \u0645. */
    private function text(TestResponse $response): string
    {
        return json_encode(json_decode($response->getContent()), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @return list<mixed> all that the client gets, but for the number of the request */
    private function whole(TestResponse $response): array
    {
        return [$response->status(), $response->getContent(), array_diff_key($response->headers->all(), ['x-request-id' => 0, 'date' => 0])];
    }

    private function phone(): string
    {
        return sprintf('+21892%07d', ++$this->phones);
    }

    private function letters(): string
    {
        return strtr((string) ++$this->phones, '0123456789', 'abcdefghij');
    }

    /** @return array<string, mixed> */
    private function newPatient(): array
    {
        return $this->form(['phone' => $this->phone(), 'username' => 'matrix_'.$this->letters(), 'email' => null]);
    }

    /** As someone who has not accepted yet. Returns their id. */
    private function pending(string $person): string
    {
        $this->owner()->table('users')->where('id', $person)->update(['password' => null, 'phone_verified_at' => null]);

        return $person;
    }

    /** The token that they got. */
    private function invited(string $person): string
    {
        $this->assertTrue($this->app->make(Invitations::class)->send(User::query()->findOrFail($this->pending($person)), null));

        return $this->sender->lastInvitation();
    }

    /** The membership of someone else in the institution. */
    private function colleague(bool $pending = false): string
    {
        $person = Actors::member($this->institution, 'reception');

        return $this->owner()->table('staff_memberships')->where('user_id', $pending ? $this->pending($person) : $person)->value('id');
    }

    private function secondSession(SignedIn $who): string
    {
        return $this->owner()->table('personal_access_tokens')->insertGetId(['tokenable_type' => 'user', 'tokenable_id' => $who->id, 'name' => Str::random(20), 'token' => hash('sha256', Str::random()), 'abilities' => '["*"]', 'expires_at' => now()->addHour()]);
    }

    private function contactChallenge(SignedIn $who): string
    {
        $contact = ['user_id' => $who->id, 'channel' => 'sms', 'to' => $this->phone()];

        return $this->app->make(VerificationCodes::class)->issue(User::query()->findOrFail($who->id)->kind.'_contact', 'sms', $contact['to'], $contact);
    }

    /** The code that the app of this person shows now. */
    private function authenticator(SignedIn $who, string $column): string
    {
        $secret = (new Google2FA)->generateSecretKey(32);
        $this->owner()->table('two_factor_secrets')->upsert(['user_id' => $who->id, $column => Crypt::encryptString($secret)] + ($column === 'secret' ? ['last_used_step' => 1] : []), 'user_id');

        return $this->totp($secret);
    }

    /** That the patient can still answer. */
    private function openRequest(): string
    {
        $number = $this->fileNumber($this->people['patient']);
        $doctor = $this->people['doctor-elsewhere'];

        return Actor::run($doctor->id, $doctor->organization, fn () => DB::scalar('select request_id from app.request_consent(?, ?)', [$number, hash('sha256', $number)]));
    }

    private function suspended(): string
    {
        $id = Actors::organization();
        $this->owner()->table('organizations')->where('id', $id)->update(['status' => 'suspended', 'suspension_reason' => 'contract_breach']);

        return $id;
    }

    private function alert(): string
    {
        $moment = '2026-12-01T10:00:00Z';

        return $this->owner()->table('security_alerts')->insertGetId(['kind' => 'many_patients', 'actor_user_id' => $this->people['doctor']->id, 'window_start' => $moment, 'last_at' => $moment, 'changed_at' => $moment, 'count' => 31]);
    }
}
