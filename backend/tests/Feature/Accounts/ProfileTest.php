<?php

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\AccountNotices;
use App\Modules\Accounts\LogCodeSender;
use App\Modules\Shared\Http\LimitPublicRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use LogicException;
use Tests\Support\CommitsData;
use Tests\Support\RegistersPatients;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use CommitsData, RegistersPatients;

    public function test_a_patient_reads_their_own_profile(): void
    {
        $first = $this->patient();
        $second = $this->patient(['username' => 'other_user', 'phone' => '0920000002', 'email' => null, 'first_name' => 'أخرى']);

        $response = $this->me($first)->assertOk();
        $this->assertMatchesRegularExpression('/^MDV-\d{10}$/', $response->json('patient.file_number'));
        $response->assertExactJson([
            'username' => 'test_user',
            'phone' => ['masked' => '+21891*****01', 'verified' => true],
            'email' => ['masked' => 't***@example.com', 'verified' => false],
            'patient' => ['file_number' => $response->json('patient.file_number'), 'first_name' => 'تجربة', 'father_name' => 'عبد الاختبار', 'family_name' => 'المثال'],
        ]);

        $this->me($second)->assertOk()->assertJsonPath('patient.first_name', 'أخرى')->assertJsonPath('email', null);
    }

    public function test_a_bad_token_is_401(): void
    {
        $token = $this->patient();
        [$id, $secret] = explode('|', $token);

        foreach (['', 'x', 'x|y', "1|$secret", $secret, "$id|", "$id|x", Str::uuid()."|$secret", "$id|$secret|"] as $bad) {
            $this->me($bad)->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
        }
        $this->getJson('/api/v1/me')->assertStatus(401);

        $this->owner()->update("update personal_access_tokens set expires_at = now() - interval '1 second'");
        $this->me($token)->assertStatus(401);
    }

    /** It is saved before the request's own transaction, so a request that fails cannot undo it. */
    public function test_last_use_is_kept_when_the_request_fails(): void
    {
        $token = $this->patient();
        Route::group(['accounts' => ['patient']], fn () => Route::middleware('api')->get('/api/v1/_fails', fn () => abort(409)));
        $lastUse = fn () => $this->owner()->table('personal_access_tokens')->value('last_used_at');
        $this->assertNull($lastUse());

        $this->withToken($token)->getJson('/api/v1/_fails')->assertStatus(409);

        $this->assertEqualsWithDelta(time(), strtotime($lastUse()), 30);
    }

    public function test_every_route_needs_a_login_unless_it_is_listed_here(): void
    {
        $public = $withoutActor = [];
        foreach (Route::getRoutes() as $route) {
            $middleware = Route::gatherRouteMiddleware($route);
            $login = array_search('Illuminate\Auth\Middleware\Authenticate:sanctum', $middleware);
            $actor = array_search('App\Modules\Shared\Http\BindActor', $middleware);

            if ($login === false) {
                $public[] = $route->uri();
                // These two read nothing that a client sends, and the second answers the server itself only (ReadinessTest).
                $this->assertSame(! in_array($route->uri(), ['api/v1/health', 'api/v1/ready'], true), in_array(LimitPublicRequests::class, $middleware), $route->uri());
            } elseif ($actor === false || $login > $actor) {
                $withoutActor[] = $route->methods()[0].' '.$route->uri();
            }
        }

        sort($public);
        $this->assertSame([
            'api/v1/auth/invitation/accept', 'api/v1/auth/login', 'api/v1/auth/recover', 'api/v1/auth/recover/complete',
            'api/v1/auth/register', 'api/v1/auth/register/verify', 'api/v1/health', 'api/v1/ready',
        ], $public);
        // These need a login, but start the actor's transaction themselves, because messages are never sent inside one.
        $this->assertSame([
            'POST api/v1/auth/contacts', 'POST api/v1/auth/contacts/verify',
            'POST api/v1/admin/platform-staff', 'POST api/v1/admin/platform-staff/{user}/two-factor/reset', 'POST api/v1/admin/platform-staff/{user}/invitation',
            'POST api/v1/admin/organizations/{organization}/invitation', 'POST api/v1/admin/staff/{user}/two-factor/reset',
        ], $withoutActor);
    }

    public function test_the_development_sender_writes_to_its_own_file_and_not_in_production(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'codes');

        try {
            (new LogCodeSender($file))->send('sms', '+218910000001', '123456');
            $this->assertStringContainsString('sms +218910000001 code 123456', file_get_contents($file));
            (new LogCodeSender($file))->notice('sms', '+218910000001', 'new_device', 'staff');
            $this->assertStringContainsString('notice new_device: '.AccountNotices::text('new_device', 'staff'), file_get_contents($file));
            (new LogCodeSender($file))->invitation('+218910000001', 'TOKEN');
            $this->assertStringContainsString('sms +218910000001 invitation TOKEN', file_get_contents($file));
            $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        } finally {
            unlink($file);
        }

        $this->app['env'] = 'production';
        $this->assertThrows(fn () => new LogCodeSender, LogicException::class);
    }

    /** Each call is a new request, but the guard would otherwise remember the previous user. */
    private function me(string $token)
    {
        Auth::forgetGuards();

        return $this->withToken($token)->getJson('/api/v1/me');
    }
}
