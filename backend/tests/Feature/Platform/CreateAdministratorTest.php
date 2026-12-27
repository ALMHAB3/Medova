<?php

namespace Tests\Feature\Platform;

use App\Modules\Platform\CreateAdministratorCommand;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;
use Tests\Support\CommitsData;
use Tests\Support\RegistersPatients;
use Tests\Support\RunsInParallel;
use Tests\Support\SignsIn;
use Tests\Support\SignsInStaff;
use Tests\TestCase;

class CreateAdministratorTest extends TestCase
{
    use CommitsData, RegistersPatients, RunsInParallel, SignsIn, SignsInStaff;

    private const PHONE = '0920000001';

    public function test_it_creates_an_administrator_who_can_log_in(): void
    {
        [$status, $output] = $this->create([self::PHONE, self::PHONE, 'Admin@Example.com', self::PASSWORD, self::PASSWORD]);

        $this->assertSame(0, $status, $output);
        $row = $this->owner()->table('users')->sole();
        $this->assertSame(['staff', '+218920000001', 'admin@example.com', null], [$row->kind, $row->phone, $row->email, $row->email_verified_at]);
        $this->assertSame([['allowed', 'first_administrator_created', $row->id, null]], $this->audit());
        $token = $this->staffLogin(self::PHONE)->assertOk()->assertJsonPath('two_factor', 'setup')->json('token');
        $this->setUpTwoFactor($token);
        $this->as($token)->getJson('/api/v1/admin/platform-staff')->assertOk()->assertJsonPath('staff.0.roles', ['administrator']);
    }

    public function test_command_never_accepts_password_as_argument(): void
    {
        $definition = app(CreateAdministratorCommand::class)->getDefinition();

        $this->assertSame([], $definition->getArguments());
        $this->assertSame([], $definition->getOptions());
    }

    /** Neither where the operator could be seen, nor in the log. */
    public function test_it_repeats_nothing_personal(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'log');
        config(['logging.default' => 'single', 'logging.channels.single.path' => $file]);
        Log::forgetChannel('single');

        try {
            $output = $this->create([self::PHONE, self::PHONE, 'admin@example.com', 'x 092 0000001', 'x 092 0000001'])[1];
            $output .= $this->create([self::PHONE, self::PHONE, 'admin@example.com', self::PASSWORD, self::PASSWORD])[1];
            $output .= $this->create([self::PHONE, self::PHONE, 'admin@example.com', self::PASSWORD, self::PASSWORD])[1].file_get_contents($file);

            foreach (['92000', 'example.com', self::PASSWORD, 'x 092'] as $private) {
                $this->assertStringNotContainsString($private, $output);
            }
        } finally {
            unlink($file);
        }
    }

    public function test_spaces_around_the_password_count(): void
    {
        $this->assertSame(0, $this->create([self::PHONE, self::PHONE, '', '  spaces count here  ', '  spaces count here  '])[0]);

        $this->staffLogin(self::PHONE, ['password' => 'spaces count here'])->assertStatus(401);
        $this->staffLogin(self::PHONE, ['password' => '  spaces count here  '])->assertOk();
    }

    public function test_second_first_administrator_is_refused(): void
    {
        $this->assertSame(0, $this->create([self::PHONE, self::PHONE, '', self::PASSWORD, self::PASSWORD])[0]);

        $this->assertSame(1, $this->create(['0920000002', '0920000002', '', self::PASSWORD, self::PASSWORD])[0]);

        $this->assertSame([1, 1], [$this->owner()->table('users')->count(), $this->owner()->table('platform_roles')->count()]);
        $this->assertCount(1, $this->audit());
    }

    public function test_two_runs_at_once_create_one(): void
    {
        $results = $this->parallel(array_map(
            fn (string $phone) => fn () => $this->create([$phone, $phone, '', self::PASSWORD, self::PASSWORD])[0],
            ['0920000001', '0920000002', '0920000003'],
        ));

        sort($results);
        $this->assertSame([0, 1, 1], $results);
        $this->assertSame([1, 1], [$this->owner()->table('users')->count(), $this->owner()->table('platform_roles')->count()]);
    }

    public function test_wrong_answers_create_nothing(): void
    {
        foreach ([
            ['0212345678', '0212345678', '', self::PASSWORD, self::PASSWORD],
            [self::PHONE, '0920000002', '', self::PASSWORD, self::PASSWORD],
            [self::PHONE, self::PHONE, 'x', self::PASSWORD, self::PASSWORD],
            [self::PHONE, self::PHONE, '', 'short', 'short'],
            [self::PHONE, self::PHONE, '', 'x 092 0000001', 'x 092 0000001'],
            [self::PHONE, self::PHONE, '', self::PASSWORD, self::NEW_PASSWORD],
        ] as $answers) {
            $this->assertSame(1, $this->create($answers)[0]);
        }
        $this->assertSame(0, $this->owner()->table('users')->count());
    }

    public function test_it_works_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->assertSame(0, $this->create([self::PHONE, self::PHONE, '', self::PASSWORD, self::PASSWORD])[0]);
    }

    /** A password that is piped in stands in the history of the shell. */
    public function test_it_needs_a_person_at_a_terminal(): void
    {
        $answers = implode("\n", [self::PHONE, self::PHONE, '', self::PASSWORD, self::PASSWORD])."\n";

        $piped = new Process([PHP_BINARY, 'artisan', 'medova:create-administrator'], base_path(), input: $answers);
        $this->assertSame(1, $piped->run());
        $this->assertSame([1, ''], [...array_slice($this->create([], ['interactive' => false]), 0, 1), trim($piped->getErrorOutput())]);
        $this->assertSame(0, $this->owner()->table('users')->count());
    }

    /**
     * @param  list<string>  $answers
     * @return array{int, string} status and output
     */
    private function create(array $answers, array $options = []): array
    {
        $command = app(CreateAdministratorCommand::class);
        $command->setLaravel($this->app);
        $tester = new CommandTester($command);
        $tester->setInputs($answers);

        return [$tester->execute([], $options), $tester->getDisplay()];
    }
}
