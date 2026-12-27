<?php

namespace Tests\Feature\Platform;

use App\Modules\Platform\RestoreAdministratorCommand;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\Support\AnswersCommands;
use Tests\Support\CommitsData;
use Tests\Support\RegistersPatients;
use Tests\Support\SignsIn;
use Tests\Support\SignsInStaff;
use Tests\TestCase;

class RestoreAdministratorTest extends TestCase
{
    use AnswersCommands, CommitsData, RegistersPatients, SignsIn, SignsInStaff;

    private const PHONE = '0920000001';

    private const NEW = '  a new long secret  ';

    /** The only administrator has lost the phone app and the recovery codes, so nobody can reset them. */
    public function test_the_only_administrator_gets_back_in(): void
    {
        $id = $this->staff('+218920000001', 'administrator');
        $token = $this->staffLogin(self::PHONE)->json('token');
        [$secret] = $this->setUpTwoFactor($token);
        foreach (range(1, 5) as $i) {
            $this->twoFactor($token, 'verify', ['code' => $this->wrongTotp($secret)])->assertStatus(422);
        }
        $this->takeNotices();

        [$status, $output] = $this->answer(RestoreAdministratorCommand::class, ['092-000 0001', self::NEW, self::NEW]);

        $this->assertSame(0, $status, $output);
        foreach (['92000', '000 0001', trim(self::NEW)] as $private) {
            $this->assertStringNotContainsString($private, $output);
        }
        $this->as($token)->getJson('/api/v1/auth/sessions')->assertStatus(401);
        $this->assertSame([0, 0], [$this->owner()->table('two_factor_recovery_codes')->count(), $this->owner()->table('two_factor_secrets')->whereNotNull('secret')->count()]);
        $this->assertSame([['allowed', 'administrator_restored', $id, null]], $this->audit('administrator%'));
        $this->assertSame([['sms', '+218920000001', 'administrator_restored']], $this->takeNotices());

        $this->staffLogin(self::PHONE)->assertStatus(401);
        $this->staffLogin(self::PHONE, ['password' => trim(self::NEW)])->assertStatus(401);
        $token = $this->staffLogin(self::PHONE, ['password' => self::NEW])->assertOk()->assertJsonPath('two_factor', 'setup')->json('token');
        $this->setUpTwoFactor($token);
        $this->as($token)->getJson('/api/v1/admin/platform-staff')->assertOk();
    }

    /** One whom another administrator reset, and who has not accepted the new invitation, which is then of no use. */
    public function test_an_administrator_without_a_password_can_be_restored(): void
    {
        $this->staff('+218920000001', 'administrator', ['password' => null]);

        $this->assertSame(0, $this->answer(RestoreAdministratorCommand::class, [self::PHONE, self::NEW, self::NEW])[0]);

        $this->staffLogin(self::PHONE, ['password' => self::NEW])->assertOk();
    }

    public function test_a_phone_that_is_not_an_administrators_gets_one_answer_and_changes_nothing(): void
    {
        $this->patient(['phone' => '0920000002']);
        $this->staff('+218920000003', 'support');
        $this->staff('+218920000004', 'administrator', ['password' => null, 'phone_verified_at' => null]); // Invited, never accepted.
        $before = $this->owner()->table('users')->orderBy('id')->get();
        $outputs = [];

        foreach (['0920000002', '0920000003', '0920000004', '0920000009'] as $phone) {
            [$status, $outputs[]] = $this->answer(RestoreAdministratorCommand::class, [$phone, self::NEW, self::NEW]);
            $this->assertSame(1, $status);
        }

        $this->assertCount(1, array_unique($outputs));
        $this->assertEquals($before, $this->owner()->table('users')->orderBy('id')->get());
        $this->assertSame([], $this->audit('administrator%'));
    }

    #[TestWith([['x', self::NEW, self::NEW]])]
    #[TestWith([[self::PHONE, 'short', 'short']])]
    #[TestWith([[self::PHONE, 'x 092 0000001', 'x 092 0000001']])]
    #[TestWith([[self::PHONE, self::NEW, 'something else']])]
    public function test_wrong_answers_change_nothing(array $answers): void
    {
        $this->staff('+218920000001', 'administrator');

        $this->assertSame(1, $this->answer(RestoreAdministratorCommand::class, $answers)[0]);

        $this->staffLogin(self::PHONE)->assertOk();
    }

    public function test_it_needs_a_person_at_a_terminal_and_takes_no_arguments(): void
    {
        $piped = new Process([PHP_BINARY, 'artisan', 'medova:restore-administrator'], base_path(), input: implode("\n", [self::PHONE, self::NEW, self::NEW])."\n");
        $this->assertSame(1, $piped->run());
        $this->assertStringContainsString('من نافذة أوامر', $piped->getOutput());
        $this->assertSame(1, $this->answer(RestoreAdministratorCommand::class, [], ['interactive' => false])[0]);

        $definition = app(RestoreAdministratorCommand::class)->getDefinition();
        $this->assertSame([[], []], [$definition->getArguments(), $definition->getOptions()]);
    }

    public function test_it_works_in_production(): void
    {
        $this->staff('+218920000001', 'administrator');
        $this->useRedisQueue(); // The message is sent later, by the worker.
        $this->app['env'] = 'production';

        $this->assertSame(0, $this->answer(RestoreAdministratorCommand::class, [self::PHONE, self::NEW, self::NEW])[0]);
    }
}
