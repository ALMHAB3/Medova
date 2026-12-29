<?php

namespace Tests\Feature;

use App\Modules\Shared\FileNumber;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\AssertionFailedError;
use stdClass;
use Tests\Support\Actors;
use Tests\Support\CommitsData;
use Tests\Support\Contract;
use Tests\Support\OpensRecords;
use Tests\Support\RegistersPatients;
use Tests\Support\SignedIn;
use Tests\Support\SignsIn;
use Tests\Support\SignsInStaff;
use Tests\TestCase;

/**
 * openapi.yaml against the server. That each answer is one that it describes is asked for every request of every test
 * (Contract::check, called by TestCase). Here are its completeness and strictness, and a walk through all that the screens of
 * the patient and the doctor use.
 */
class OpenApiTest extends TestCase
{
    use CommitsData, OpensRecords, RegistersPatients, SignsIn, SignsInStaff;

    /** What the screens use. */
    private const SCREENS = '#^\w+ (/auth/|/me\b|/organization$|/organization/consent-requests|/organization/patients/)#';

    /** @var array<string, true> each "GET /me 200" that the walk has got */
    private array $got = [];

    public function test_it_describes_the_routes_of_the_server_and_no_others(): void
    {
        $registered = array_map(fn (RegisteredRoute $route) => $route->methods()[0].' '.Contract::path($route), Route::getRoutes()->getRoutes());

        $this->assertEqualsCanonicalizing($registered, array_keys($this->operations()));
        $this->assertSame('/api/v1', Contract::document()->servers[0]->url);
    }

    /** The kind of account, the roles, two-factor and the institution, as routes/api.php asks for them. */
    public function test_it_says_who_may_use_each_route(): void
    {
        foreach (Route::getRoutes() as $route) {
            $name = $route->methods()[0].' '.Contract::path($route);
            $operation = $this->operations()[$name];
            $roles = collect($route->middleware())->map(fn (string $class) => preg_match('/^(?:platform|organization)-role:(.+)$/', $class, $match) ? explode(',', $match[1]) : [])->flatten()->all();
            $staff = in_array('two-factor', $route->excludedMiddleware(), true) ? 'staffBeforeTwoFactor' : 'staff';
            $who = [];
            foreach (in_array('signed-in', $route->excludedMiddleware(), true) ? [] : $route->getAction('accounts') as $kind) {
                array_push($who, ...($kind === 'patient' ? [['patient' => []]] : array_map(fn (?string $role) => [$staff => array_filter([$role])], $roles ?: [null])));
            }
            $ofPath = Contract::document()->paths->{Contract::path($route)}->parameters ?? [];
            $parameters = array_map($this->follow(...), [...$ofPath, ...$operation->parameters ?? []]);
            $named = fn (string $in) => array_column(array_filter($parameters, fn (stdClass $parameter) => $parameter->in === $in), 'name');

            $this->assertSame($who, json_decode(json_encode($operation->security), true), $name);
            $this->assertSame($route->parameterNames(), $named('path'), $name);
            $this->assertSame(str_contains($name, ' /organization') ? ['X-Organization-Id'] : [], $named('header'), $name);
        }
    }

    public function test_every_answer_and_request_has_examples_that_are_valid(): void
    {
        foreach ($this->contents() as $place => $content) {
            $this->assertNotEmpty((array) ($content->examples ?? []), "$place has no example");

            foreach ($content->examples as $name => $example) {
                $this->assertNull(Contract::fault($this->follow($example)->value, "$place/schema"), "$place: $name");
            }
        }
    }

    /** A field that is missing, added or of another type is found, in every answer: each of these changes to an example must fail. */
    public function test_the_answers_are_described_strictly(): void
    {
        $loose = [];

        foreach ($this->contents('responses') as $place => $content) {
            foreach ($content->examples as $name => $example) {
                foreach ($this->broken($this->follow($example)->value) as $change => $value) {
                    if (Contract::fault($value, "$place/schema") === null) {
                        $loose[] = "$place $name $change";
                    }
                }
            }
        }

        $this->assertSame([
            Contract::place('POST', '/auth/login').'/responses/200/content/application~1json staff without two_factor', // Is that of a patient.
        ], $loose);
    }

    /** Without this the checks of all other tests could be worth nothing. */
    public function test_an_answer_that_is_not_described_fails_the_test_that_got_it(): void
    {
        $changes = [
            'a new field' => fn (array $answer) => $answer + ['new' => 1],
            'a field that is gone' => fn (array $answer) => array_diff_key($answer, ['username' => 0]),
            'another type' => fn (array $answer) => ['username' => 7] + $answer,
        ];
        $patient = Actors::patient();

        foreach ($changes as $what => $change) {
            $answer = $this->as($patient)->getJson('/api/v1/me')->assertOk();
            $answer->setContent(json_encode($change($answer->json())));

            $this->assertRefused($what, $answer);
        }
    }

    public function test_another_message_or_a_wrong_field_name_fails_the_test_too(): void
    {
        $patient = Actors::patient();
        $url = '/api/v1/me/allergies';

        $this->as($patient)->postJson($url, ['substance' => 'مادة المثال'])->assertStatus(201);
        $answer = $this->as($patient)->postJson("$url/none-known")->assertStatus(422);
        $answer->setContent(json_encode(['error' => ['message' => 'نص آخر'] + $answer->json('error')]));
        $this->assertRefused('another message', $answer);

        // The server ignores the name that it does not know, and the reaction would be lost.
        $this->unknownFields = ['effect'];
        $answer = $this->as($patient)->postJson($url, ['substance' => 'مادة أخرى', 'effect' => 'طفح'])->assertStatus(201);
        $this->assertRefused('a wrong field name', $answer);
    }

    /** What the last request got. */
    private function assertRefused(string $what, TestResponse $answer): void
    {
        try {
            Contract::check($this->app['request'], $answer);
        } catch (AssertionFailedError) {
            return;
        }
        $this->fail("$what was not found");
    }

    public function test_the_answers_to_the_screens_are_as_described(): void
    {
        $this->patientScreens();
        $this->staffScreens();
        $this->doctorScreens();

        $expected = [];
        foreach ($this->operations() as $name => $operation) {
            if (preg_match(self::SCREENS, $name) === 1) {
                array_push($expected, ...array_map(fn (string $status) => "$name $status", preg_grep('/^2/', array_map(strval(...), array_keys((array) $operation->responses)))));
            }
        }
        $this->assertSame([], array_values(array_diff($expected, array_keys($this->got))), 'never answered');
    }

    private function patientScreens(): void
    {
        $this->ask('POST /auth/register', 422, 'validation_failed', null, ['phone' => '1']);
        $challenge = $this->ask('POST /auth/register', 202, null, null, $this->form())->json('challenge_id');
        $this->ask('POST /auth/register/verify', 422, 'invalid_code', null, ['challenge_id' => $challenge, 'code' => $this->wrongCode()]);
        $patient = $this->ask('POST /auth/register/verify', 201, null, null, ['challenge_id' => $challenge, 'code' => $this->sender->lastCode()])->json('token');
        $this->ask('POST /auth/register', 422, 'username_taken', null, $this->form());
        $this->sender->down = true;
        $this->ask('POST /auth/register', 503, 'delivery_failed', null, $this->form(['phone' => '0910000002', 'username' => 'other_user']));
        $this->sender->down = false;

        $login = ['app' => 'patient', 'login' => '0910000001', 'password' => self::PASSWORD, 'device_id' => self::NEW_DEVICE];
        $this->ask('POST /auth/login', 401, 'invalid_login', null, ['password' => 'wrong password'] + $login);
        $second = $this->ask('POST /auth/login', 200, null, null, $login)->assertJsonMissingPath('two_factor')->json('token');
        $this->ask('GET /me', 401, 'unauthenticated');
        $this->ask('GET /me', 200, null, $patient);
        $sessions = $this->ask('GET /auth/sessions', 200, null, $patient)->assertJsonCount(2, 'sessions');
        $this->ask('DELETE /auth/sessions/{id}', 204, null, $patient, ids: ['id' => $sessions->json('sessions.0.id')]);
        $this->ask('DELETE /auth/sessions/{id}', 404, 'not_found', $patient, ids: ['id' => $sessions->json('sessions.0.id')]);
        $this->ask('POST /auth/logout', 401, 'unauthenticated', $second);

        $contact = ['channel' => 'email', 'to' => 'other@example.com', 'password' => self::PASSWORD];
        $this->ask('POST /auth/contacts', 422, 'wrong_password', $patient, ['password' => 'wrong password'] + $contact);
        $challenge = $this->ask('POST /auth/contacts', 202, null, $patient, $contact)->json('challenge_id');
        $this->ask('POST /auth/contacts/verify', 422, 'invalid_code', $patient, ['challenge_id' => $challenge, 'code' => $this->wrongCode()]);
        $this->ask('POST /auth/contacts/verify', 204, null, $patient, ['challenge_id' => $challenge, 'code' => $this->sender->lastCode()]);
        $this->ask('POST /auth/contacts', 422, 'contact_in_use', $patient, $contact);
        $this->ask('GET /me', 200, null, $patient)->assertJsonPath('email.verified', true);

        $this->ask('POST /auth/password', 422, 'same_password', $patient, ['current' => self::PASSWORD, 'new' => self::PASSWORD]);
        $this->ask('POST /auth/password', 204, null, $patient, ['current' => self::PASSWORD, 'new' => self::NEW_PASSWORD]);
        $this->ask('POST /auth/logout', 204, null, $patient);
        $challenge = $this->ask('POST /auth/recover', 202, null, null, ['app' => 'patient', 'login' => '0910000001'])->json('challenge_id');
        $recover = ['app' => 'patient', 'challenge_id' => $challenge, 'password' => self::PASSWORD];
        $this->ask('POST /auth/recover/complete', 422, 'invalid_code', null, $recover + ['code' => $this->wrongCode()]);
        $this->ask('POST /auth/recover/complete', 204, null, null, $recover + ['code' => $this->sender->lastCode()]);
        foreach (range(1, 3) as $i) {
            $answer = $this->as(null)->postJson('/api/v1/auth/recover', ['app' => 'patient', 'login' => '0910000001']);
        }
        $this->assertSame('too_many_requests', $answer->json('error.code'));
    }

    private function staffScreens(): void
    {
        $manager = Actors::manager();
        $this->as($manager)->postJson('/api/v1/organization/staff', ['phone' => '0920000005', 'full_name' => 'طبيب المثال', 'role' => 'doctor'])->assertStatus(201);
        $this->ask('POST /auth/invitation/accept', 422, 'invalid_invitation', null, ['token' => 'x', 'password' => self::PASSWORD]);
        $this->ask('POST /auth/invitation/accept', 204, null, null, ['token' => $this->sender->lastInvitation(), 'password' => self::PASSWORD]);

        $login = ['app' => 'staff', 'login' => '0920000005', 'password' => self::PASSWORD, 'device_id' => self::NEW_DEVICE];
        $token = $this->ask('POST /auth/login', 200, null, null, $login)->assertJsonPath('two_factor', 'setup')->json('token');
        $this->ask('GET /auth/organizations', 403, 'two_factor_required', $token);
        parse_str(parse_url($this->ask('POST /auth/two-factor/setup', 200, null, $token)->json('otpauth_url'), PHP_URL_QUERY), $query);
        $this->ask('POST /auth/two-factor/confirm', 422, 'invalid_code', $token, ['code' => $this->wrongTotp($query['secret'])]);
        $codes = $this->ask('POST /auth/two-factor/confirm', 200, null, $token, ['code' => $this->totp($query['secret'])])->json('recovery_codes');
        $token = $this->ask('POST /auth/login', 200, null, null, $login)->assertJsonPath('two_factor', 'verify')->json('token');
        $this->ask('POST /auth/two-factor/setup', 403, 'two_factor_required', $token);
        $this->ask('POST /auth/two-factor/verify', 422, 'invalid_code', $token, ['code' => $this->wrongTotp($query['secret'])]);
        $this->ask('POST /auth/two-factor/verify', 204, null, $token, ['code' => $codes[0]]);

        $this->ask('GET /auth/organizations', 200, null, $token)->assertJsonCount(1, 'organizations');
        $this->ask('GET /me', 404, 'not_found', $token);
        $this->ask('GET /organization', 422, 'organization_required', $token);
        $this->ask('GET /organization', 200, null, $here = new SignedIn('', $token, $manager->organization));
        $this->ask('DELETE /auth/organizations/{organization}', 422, 'last_manager', $manager, ids: ['organization' => $manager->organization]);
        $this->ask('DELETE /auth/organizations/{organization}', 204, null, $token, ids: ['organization' => $manager->organization]);
        $this->ask('GET /auth/organizations', 200, null, $token)->assertExactJson(['organizations' => []]);
        $this->ask('GET /organization', 404, 'not_found', $here);
    }

    private function doctorScreens(): void
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $file = ['patient' => $this->patientId($patient)];
        $ask = fn (?string $number = null) => $this->ask('POST /organization/consent-requests', 202, null, $doctor, ['file_number' => $number ?? $this->fileNumber($patient)])->json('request_id');
        $own = fn (string $id, string $status) => $this->ask('GET /organization/consent-requests/{consentRequest}', 200, null, $doctor, ids: ['consentRequest' => $id])->assertJsonPath('status', $status);
        $listed = fn (int $count) => $this->ask('GET /organization/consent-requests', 200, null, $doctor)->assertJsonCount($count, 'requests');

        $listed(0);
        $this->ask('GET /me/consent-requests', 200, null, $patient)->assertExactJson(['requests' => []]);
        $this->ask('GET /me/consents', 200, null, $patient)->assertExactJson(['consents' => []]);
        $this->ask('GET /me/access-log', 200, null, $patient)->assertExactJson(['entries' => [], 'next' => null]);
        $this->ask('POST /organization/consent-requests', 422, 'invalid_file_number', $doctor, ['file_number' => 'MDV-1']);
        $this->ask('GET /organization/consent-requests/{consentRequest}', 404, 'not_found', $doctor, ids: ['consentRequest' => (string) Str::uuid7()]);
        $this->ask('GET /organization/patients/{patient}/allergies', 404, 'record_closed', $doctor, ids: $file);

        $declined = $ask();
        $this->ask('POST /me/consent-requests/{consentRequest}/decline', 204, null, $patient, ids: ['consentRequest' => $declined]);
        $this->ask('POST /me/consent-requests/{consentRequest}/approve', 422, 'already_answered', $patient, ids: ['consentRequest' => $declined]);
        $own($declined, 'declined');
        $late = $ask();
        $this->age('consent_requests', $late, '15 minutes');
        $this->ask('POST /me/consent-requests/{consentRequest}/approve', 422, 'request_expired', $patient, ids: ['consentRequest' => $late]);
        $own($late, 'expired');

        $ask(FileNumber::generate());
        $request = $ask();
        $own($request, 'pending');
        $listed(2);
        $this->ask('GET /me/consent-requests', 200, null, $patient)->assertJsonCount(1, 'requests');
        $this->ask('POST /me/consent-requests/{consentRequest}/approve', 204, null, $patient, ids: ['consentRequest' => $request]);
        $own($request, 'approved')->assertJsonPath('patient.id', $file['patient']);
        $listed(2)->assertJsonPath('requests.0.patient.id', $file['patient']);

        // Each list of the record with nothing, with "none known", and with allergies of both and withdrawn ones.
        $overviews = function (string $status) use ($doctor, $patient, $file) {
            $this->ask('GET /me/allergies', 200, null, $patient)->assertJsonPath('status', $status);
            $this->ask('GET /organization/patients/{patient}/allergies', 200, null, $doctor, ids: $file)->assertJsonPath('status', $status);
        };
        $overviews('not_recorded');
        $this->ask('POST /organization/patients/{patient}/allergies/none-known', 201, null, $doctor, ids: $file);
        $this->ask('POST /organization/patients/{patient}/allergies/none-known', 422, 'already_recorded', $doctor, ids: $file);
        $this->ask('POST /me/allergies/none-known', 201, null, $patient);
        $overviews('none_known');
        $theirs = $this->ask('POST /organization/patients/{patient}/allergies', 201, null, $doctor, ['substance' => 'غبار الاختبار', 'reaction' => null], $file)->json('id');
        $mine = $this->ask('POST /me/allergies', 201, null, $patient, ['substance' => 'مادة المثال', 'reaction' => 'طفح'])->json('id');
        $overviews('listed');
        $this->ask('POST /me/allergies', 422, 'already_recorded', $patient, ['substance' => 'مادة المثال', 'reaction' => 'طفح']);
        $this->ask('POST /me/allergies', 422, 'validation_failed', $patient, ['substance' => '1']);
        $this->ask('POST /me/allergies/none-known', 422, 'allergies_recorded', $patient);
        $this->ask('POST /organization/patients/{patient}/allergies/none-known', 422, 'allergies_recorded', $doctor, ids: $file);
        $this->ask('DELETE /me/allergies/{allergy}', 422, 'not_your_entry', $patient, ids: ['allergy' => $theirs]);
        $this->ask('DELETE /organization/patients/{patient}/allergies/{allergy}', 422, 'not_your_entry', $doctor, ids: $file + ['allergy' => $mine]);
        $this->ask('DELETE /me/allergies/{allergy}', 200, null, $patient, ids: ['allergy' => $mine]);
        $this->ask('DELETE /organization/patients/{patient}/allergies/{allergy}', 204, null, $doctor, ids: $file + ['allergy' => $theirs]);
        $this->ask('POST /organization/patients/{patient}/allergies', 422, 'already_withdrawn', $doctor, ['substance' => 'غبار آخر', 'replaces' => $theirs], $file);
        $overviews('not_recorded');

        $this->ask('GET /me/access-log', 200, null, $patient);
        config(['medova.page_size' => 1]);
        $next = $this->ask('GET /me/access-log', 200, null, $patient)->assertJsonCount(1, 'entries')->json('next');
        $this->assertNotNull($next);
        $this->as($patient)->getJson("/api/v1/me/access-log?before=$next")->assertOk();
        $consent = $this->ask('GET /me/consents', 200, null, $patient)->json('consents.0.id');
        $this->ask('DELETE /me/consents/{consent}', 204, null, $patient, ids: ['consent' => $consent]);
        $this->ask('GET /me/consents', 200, null, $patient)->assertJsonPath('consents.0.status', 'revoked');
        $this->ask('GET /organization/patients/{patient}/allergies', 404, 'record_closed', $doctor, ids: $file);
        $own($request, 'approved')->assertJsonPath('patient', null);
        $listed(1);
    }

    /**
     * One request, whose answer Contract::check has then looked at.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $ids
     */
    private function ask(string $operation, int $status, ?string $code, SignedIn|string|null $who = null, array $body = [], array $ids = []): TestResponse
    {
        [$method, $path] = explode(' ', $operation);
        $response = $this->as($who)->json($method, '/api/v1'.preg_replace_callback('/\{(\w+)}/', fn (array $name) => $ids[$name[1]], $path), $body);
        $this->assertSame([$status, $code], [$response->status(), $response->getContent() === '' ? null : $response->json('error.code')], "$operation\n".$response->getContent());
        $this->got["$operation $status"] = true;

        return $response;
    }

    /** @return array<string, stdClass> by "GET /me" */
    private function operations(): array
    {
        $operations = [];
        foreach (Contract::document()->paths as $path => $methods) {
            foreach ($methods as $method => $operation) {
                if ($method !== 'parameters') {
                    $operations[strtoupper($method)." $path"] = $operation;
                }
            }
        }

        return $operations;
    }

    /** @return array<string, stdClass> all contents of answers, or of requests as well, by their place */
    private function contents(string ...$of): array
    {
        $contents = [];
        foreach (array_keys($this->operations()) as $name) {
            $place = Contract::place(...explode(' ', $name));
            $places = $of === [] ? ["$place/requestBody"] : [];
            foreach (array_keys((array) Contract::at("$place/responses")[0]) as $status) {
                $places[] = "$place/responses/$status";
            }
            foreach ($places as $part) {
                [$found, $at] = Contract::at($part);
                if (isset($found->content)) {
                    $contents["$at/content/application~1json"] = $found->content->{'application/json'};
                }
            }
        }

        return $contents;
    }

    /** What it is a $ref to, if it is one. */
    private function follow(stdClass $part): stdClass
    {
        return isset($part->{'$ref'}) ? Contract::at(substr($part->{'$ref'}, 1))[0] : $part;
    }

    /** @return iterable<string, mixed> the value with one change each, at any depth */
    private function broken(mixed $value, string $in = ''): iterable
    {
        if ($value instanceof stdClass) {
            // Two are maps with some of their possible keys.
            if (! in_array($in, ['fields', 'rates'], true)) {
                foreach (array_keys((array) $value) as $key) {
                    $changed = clone $value;
                    unset($changed->$key);
                    yield "without $key" => $changed;
                }
                $changed = clone $value;
                $changed->surprise = 'x';
                yield 'with a surprise' => $changed;
            }
            foreach ($value as $key => $item) {
                foreach ($this->broken($item, $key) as $change => $other) {
                    $changed = clone $value;
                    $changed->$key = $other;
                    yield "$key: $change" => $changed;
                }
            }
        } elseif (is_array($value)) {
            foreach ($value as $key => $item) {
                foreach ($this->broken($item) as $change => $other) {
                    yield "$key: $change" => array_replace($value, [$key => $other]);
                }
            }
        }
        yield 'as another type' => is_string($value) || $value === null ? 7 : 'x';
        yield 'as a list' => [[]];
    }
}
