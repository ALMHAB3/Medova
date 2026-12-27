<?php

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\CodeDeliveryFailed;
use App\Modules\Accounts\KnownDevices;
use App\Modules\Accounts\Patient;
use App\Modules\Shared\Actor;
use App\Modules\Shared\FileNumber;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Normalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\CommitsData;
use Tests\Support\RegistersPatients;
use Tests\Support\RunsInParallel;
use Tests\TestCase;
use TypeError;

class RegistrationTest extends TestCase
{
    use CommitsData, RegistersPatients, RunsInParallel;

    public function test_no_user_exists_before_verification(): void
    {
        $response = $this->register()->assertStatus(202);

        $this->assertSame(['challenge_id'], array_keys($response->json()));
        $this->assertSame([0, 0], $this->counts());
        $this->assertSame([['sms', '+218910000001', $this->sender->lastCode()]], $this->sender->codes);

        $this->verify($response->json('challenge_id'))->assertStatus(201);
        $this->assertSame([1, 1], $this->counts());
    }

    public function test_verification_returns_a_token_and_the_file_number(): void
    {
        $response = $this->verify($this->challenge(['username' => 'Test_User', 'email' => 'Test@Example.com', 'phone' => '٠٩١ ٠٠٠ ٠٠٠١', 'birth_date' => '١٩٩٠-٠٥-٣١']))->assertStatus(201);

        $this->assertSame(['token', 'patient'], array_keys($response->json()));
        $this->assertSame(['file_number'], array_keys($response->json('patient')));
        $this->assertTrue(FileNumber::isValid($response->json('patient.file_number')));

        $user = $this->owner()->table('users')->sole();
        $this->assertSame(['patient', 'test_user', '+218910000001', 'test@example.com'], [$user->kind, $user->username, $user->phone, $user->email]);
        $this->assertTrue(Hash::check('long enough secret', $user->password));
        $this->assertStringStartsWith('$argon2id$', $user->password);

        $token = $this->owner()->table('personal_access_tokens')->sole();
        $this->assertSame([$user->id, KnownDevices::hash('01900000-0000-4000-8000-0000000000d1')], [$token->tokenable_id, $token->name]);
        $this->assertEqualsWithDelta(now()->addDays(90)->timestamp, strtotime($token->expires_at), 60);
        $this->assertStringNotContainsString($token->token, $response->json('token'));

        $this->assertSame('1990-05-31', Actor::run($user->id, null, fn () => Patient::query()->sole()->birth_date));
    }

    #[DataProvider('channels')]
    public function test_verified_channel_only_is_marked(string $channel, bool $phone, bool $email): void
    {
        $this->patient(['channel' => $channel]);

        $user = $this->owner()->table('users')->sole();
        $this->assertSame([$phone, $email], [$user->phone_verified_at !== null, $user->email_verified_at !== null]);
        $this->assertSame($channel, $this->sender->codes[0][0]);
    }

    /** @return array<string, array{string, bool, bool}> */
    public static function channels(): array
    {
        return ['sms' => ['sms', true, false], 'email' => ['email', false, true]];
    }

    #[DataProvider('contacts')]
    public function test_taken_contact_gives_same_202_as_new_one_and_tells_its_owner(string $channel, string $to): void
    {
        $this->patient(['channel' => $channel]);
        $sent = $this->sender->codes;

        $taken = $this->register(['username' => 'someone_else', 'channel' => $channel])->assertStatus(202);
        $this->assertSame($sent, $this->sender->codes);
        $this->assertSame([[$channel, $to, 'account_exists']], $this->sender->notices);

        $new = $this->register(['username' => 'someone_else', 'channel' => $channel, 'phone' => '0910000002', 'email' => 'new@example.com'])->assertStatus(202);
        $this->assertSame(array_keys($new->json()), array_keys($taken->json()));
        $this->assertSame(strlen($new->getContent()), strlen($taken->getContent()));

        // The two challenges are also stored alike, and a wrong code gets the same answer until both are used up.
        $rows = $this->owner()->table('verification_codes')->get();
        $this->assertCount(2, $rows);
        $this->assertSame([0, 0], $rows->pluck('attempts')->all());
        $wrong = $this->wrongCode();
        for ($i = 0; $i < 7; $i++) {
            $this->assertSame(
                $this->verify($new->json('challenge_id'), $wrong)->assertStatus(422)->getContent(),
                $this->verify($taken->json('challenge_id'), $wrong)->assertStatus(422)->getContent(),
            );
        }
        $this->assertSame([5, 5], $this->owner()->table('verification_codes')->pluck('attempts')->all());
    }

    /** @return array<string, array{string, string}> */
    public static function contacts(): array
    {
        return ['phone' => ['sms', '+218910000001'], 'email' => ['email', 'test@example.com']];
    }

    public function test_the_notice_shares_the_limit_of_the_owner(): void
    {
        $this->patient();

        $this->register(['username' => 'other_one'])->assertStatus(202);
        $this->register(['username' => 'other_two'])->assertStatus(202);
        $this->register(['username' => 'other_three'])->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests')->assertHeader('Retry-After');
        $this->assertCount(2, $this->sender->notices);
    }

    public function test_unverified_contacts_block_nobody(): void
    {
        $this->patient(['channel' => 'email']);

        // The first account typed this phone but never proved it, so its real holder can use it.
        $this->patient(['username' => 'real_holder', 'email' => null]);
        // And the reverse: a phone that is someone's stays unverified in another account.
        $this->patient(['username' => 'third_user', 'email' => 'third@example.com', 'channel' => 'email']);

        $this->assertSame([], $this->sender->notices);
        $this->assertSame(3, $this->owner()->table('users')->where('phone', '+218910000001')->count());
        $this->assertSame(['real_holder'], $this->owner()->table('users')->whereNotNull('phone_verified_at')->pluck('username')->all());
    }

    public function test_taken_username_is_422_username_taken(): void
    {
        $this->patient();
        $sent = count($this->sender->codes);

        $this->register(['username' => 'TEST_USER', 'phone' => '0910000002'])->assertStatus(422)->assertJsonPath('error.code', 'username_taken');
        $this->assertCount($sent, $this->sender->codes);
    }

    #[DataProvider('conflicts')]
    public function test_taken_between_register_and_verify_is_422(array $second, string $code): void
    {
        $first = $this->challenge();
        $firstCode = $this->sender->lastCode();
        $second = $this->challenge($second);
        $this->verify($second)->assertStatus(201);

        $this->verify($first, $firstCode)->assertStatus(422)->assertJsonPath('error.code', $code);
        $this->assertSame([1, 1], $this->counts());
        $this->assertSame(1, $this->owner()->table('personal_access_tokens')->count());
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function conflicts(): array
    {
        return ['username' => [['phone' => '0910000002'], 'username_taken'], 'phone' => [['username' => 'other_user'], 'contact_taken']];
    }

    public function test_an_email_taken_between_register_and_verify_is_422(): void
    {
        $first = $this->challenge(['channel' => 'email']);
        $code = $this->sender->lastCode();
        $this->patient(['channel' => 'email', 'username' => 'other_user']);

        $this->verify($first, $code)->assertStatus(422)->assertJsonPath('error.code', 'contact_taken');
    }

    #[DataProvider('sameThing')]
    public function test_two_simultaneous_same_username_or_phone_create_one_user(array $second, string $code): void
    {
        $challenges = [[$this->challenge(), $this->sender->lastCode()], [$this->challenge($second), $this->sender->lastCode()]];

        $results = $this->parallel(array_map(fn (array $c) => function () use ($c) {
            $response = $this->verify(...$c);

            return $response->status() === 201 ? '201' : $response->status().' '.$response->json('error.code');
        }, $challenges));

        sort($results);
        $this->assertSame(['201', "422 $code"], $results);
        $this->assertSame([1, 1], $this->counts());
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function sameThing(): array
    {
        return self::conflicts();
    }

    public function test_sixth_wrong_code_kills_challenge(): void
    {
        $challenge = $this->challenge();
        $code = $this->sender->lastCode();

        for ($i = 0; $i < 5; $i++) {
            $this->verify($challenge, $this->wrongCode())->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        }

        $this->verify($challenge, $code)->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        $this->assertSame([0, 0], $this->counts());
        $this->assertNull($this->owner()->table('verification_codes')->sole()->payload);
    }

    public function test_the_fifth_try_can_still_be_right(): void
    {
        $challenge = $this->challenge();

        for ($i = 0; $i < 4; $i++) {
            $this->verify($challenge, $this->wrongCode())->assertStatus(422);
        }

        $this->verify($challenge)->assertStatus(201);
    }

    public function test_code_works_once(): void
    {
        $challenge = $this->challenge();

        $this->verify($challenge)->assertStatus(201);
        $this->verify($challenge)->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        $this->assertSame(0, $this->owner()->table('verification_codes')->count());
    }

    public function test_the_right_code_sent_many_times_at_once_works_once(): void
    {
        $challenge = $this->challenge();

        $results = $this->parallel(array_fill(0, 4, fn () => $this->verify($challenge)->status()));

        sort($results);
        $this->assertSame([201, 422, 422, 422], $results);
        $this->assertSame([1, 1], $this->counts());
    }

    public function test_expired_code_is_refused(): void
    {
        $challenge = $this->challenge();
        $expires = strtotime($this->owner()->table('verification_codes')->value('expires_at'));
        $this->assertEqualsWithDelta(time() + 600, $expires, 30);

        $this->owner()->update("update verification_codes set expires_at = now() - interval '1 second'");

        $this->verify($challenge)->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
    }

    public function test_an_unknown_challenge_is_a_wrong_code(): void
    {
        $this->verify('01900000-0000-7000-8000-00000000000a', '123456')->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        $this->verify('x', '12345')->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    }

    public function test_the_code_may_be_typed_in_arabic_digits(): void
    {
        $challenge = $this->challenge();

        $this->verify($challenge, strtr($this->sender->lastCode(), array_combine(range(0, 9), mb_str_split('٠١٢٣٤٥٦٧٨٩'))))->assertStatus(201);
    }

    /** In Tripoli the new day starts two hours before it does in UTC. */
    public function test_day_before_16th_birthday_is_refused_and_birthday_is_accepted(): void
    {
        $form = ['birth_date' => '2011-03-10'];

        $this->travelTo('2027-03-09 21:59:00');
        $response = $this->register($form)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->assertStringContainsString('16', $response->json('error.fields.birth_date.0'));

        $this->travelTo('2027-03-09 22:01:00');
        $this->register($form)->assertStatus(202);
    }

    #[TestWith(['sms', CodeDeliveryFailed::class])]
    #[TestWith(['email', CodeDeliveryFailed::class])]
    #[TestWith(['sms', RuntimeException::class])]
    #[TestWith(['sms', TypeError::class])]
    public function test_failed_delivery_returns_503_and_does_not_count(string $channel, string $failure): void
    {
        $this->sender->failure = $failure;
        $this->sender->down = true;
        for ($i = 0; $i < 12; $i++) {
            $this->register(['channel' => $channel])->assertStatus(503)->assertJsonPath('error.code', 'delivery_failed');
        }
        $this->assertSame(0, $this->owner()->table('verification_codes')->count());

        $this->sender->down = false;
        $this->patient(['channel' => $channel]);

        // A notice that fails must look the same, or it would tell that the account exists.
        $this->sender->down = true;
        $this->register(['channel' => $channel, 'username' => 'other_user'])->assertStatus(503)->assertJsonPath('error.code', 'delivery_failed');
    }

    public function test_the_other_contact_is_checked_only_when_it_is_confirmed(): void
    {
        $this->patient();

        $this->register(['username' => 'other_user', 'email' => 'other@example.com', 'channel' => 'email'])->assertStatus(202);
        $this->assertSame([], $this->sender->notices);
    }

    #[DataProvider('invalid')]
    public function test_invalid_field_is_refused(string $field, mixed $value, array $with = []): void
    {
        $response = $this->register([$field => $value] + $with)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

        $this->assertSame([$field], array_keys($response->json('error.fields')));
        $this->assertDoesNotMatchRegularExpression('/[a-z_]{3,}|validation\./', $response->json("error.fields.$field.0"));
        $this->assertSame([], $this->sender->codes);
    }

    /** @return array<string, array{0: string, 1: mixed, 2?: array<string, mixed>}> */
    public static function invalid(): array
    {
        return [
            'no first name' => ['first_name', null],
            'one letter' => ['first_name', 'م'],
            'too long' => ['family_name', str_repeat('م', 51)],
            'digit in name' => ['father_name', 'علي2'],
            'two spaces' => ['first_name', 'عبد  الرحمن'],
            'one letter with marks' => ['first_name', "م\u{064E}\u{0651}"],
            'one letter and tatweel' => ['first_name', 'مـــ'],
            'four marks on a letter' => ['first_name', "م\u{064E}\u{0651}\u{064E}\u{0651}حمد"],
            'mark first' => ['first_name', "\u{064E}محمد"],
            'two scripts' => ['first_name', 'محمد Ali'],
            'two scripts in a word' => ['first_name', 'محمدAli'],
            'cyrillic' => ['first_name', 'Иван'],
            'hebrew mark' => ['first_name', "محم\u{05B0}د"],
            'markup' => ['first_name', '<b>علي</b>'],
            'list' => ['first_name', ['علي']],
            'dash at the end' => ['family_name', 'علي-'],
            'not a date' => ['birth_date', '1990-02-30'],
            'other date format' => ['birth_date', '31/05/1990'],
            'too old' => ['birth_date', '1899-12-31'],
            'future' => ['birth_date', '2999-01-01'],
            'sex' => ['sex', 'other'],
            'landline' => ['phone', '0212345678'],
            'phone as a number' => ['phone', 912345678],
            'short username' => ['username', 'abc'],
            'username starts with digit' => ['username', '1abcd'],
            'arabic username' => ['username', 'مستخدم'],
            'email' => ['email', 'not-an-email'],
            'unicode email' => ['email', 'تجربة@example.com'],
            'no email for its channel' => ['email', null, ['channel' => 'email']],
            'short password' => ['password', 'nine char'],
            'long password' => ['password', str_repeat('a', 129)],
            'password with username' => ['password', 'my TEST_user 1'],
            'password with phone' => ['password', 'abc0910000001'],
            'password with phone in groups' => ['password', 'x 091-000 00.01 y'],
            'password with phone in arabic digits' => ['password', 'كلمة٩١٠٠٠٠٠٠١'],
            'channel' => ['channel', 'whatsapp'],
            'device' => ['device_id', 'my-phone'],
        ];
    }

    #[DataProvider('names')]
    public function test_real_names_are_accepted(string $name, ?string $expected = null): void
    {
        $this->patient(['first_name' => $name]);

        $saved = Actor::run($this->owner()->table('users')->value('id'), null, fn () => Patient::query()->sole()->first_name);
        $this->assertSame($expected ?? Normalizer::normalize(trim($name)), $saved);
        $this->assertTrue(Normalizer::isNormalized($saved));
    }

    /** @return array<string, array{0: string, 1?: string}> */
    public static function names(): array
    {
        return [
            'two words' => ['عبد الرحمن'],
            'marks' => ['مُحَمَّد'],
            'decomposed hamza' => ["\u{0627}\u{0654}حمد"],
            'latin' => ["  O'Neil-Ali "],
            'tifinagh' => ['ⵣⵉⵔⵉ'],
            'latin with marks' => ["Ta\u{0323}\u{0301}ɣa"],
            'farsi letters are kept' => ['علی کریم'],
            'tatweel' => ['محـــمد', 'محمد'],
            'mark after tatweel' => ["\u{0627}\u{0640}\u{0654}حمد", "\u{0623}حمد"],
            'presentation forms' => ["\u{FEFB}\u{FEE1}", 'لام'],
            'mathematical letters' => ['𝐀𝐥𝐢', 'Ali'],
            'fifty letters with marks' => [str_repeat("م\u{064E}\u{0651}", 50)],
            'fifty letters' => [str_repeat('م', 50)],
        ];
    }

    /** bcrypt would ignore everything after byte 72. */
    public function test_the_whole_of_a_long_password_counts(): void
    {
        $password = str_repeat('ك', 127);
        $this->patient(['password' => $password.'أ']);

        $hash = $this->owner()->table('users')->value('password');
        $this->assertTrue(Hash::check($password.'أ', $hash));
        $this->assertFalse(Hash::check($password.'ب', $hash));
    }

    public function test_patient_sees_only_own_patient_row(): void
    {
        $this->patient();
        $this->patient(['username' => 'other_user', 'phone' => '0910000002', 'email' => null, 'first_name' => 'أخرى']);
        [$a, $b] = $this->owner()->table('users')->orderBy('phone')->pluck('id')->all();

        foreach ([[$a, 'تجربة'], [$b, 'أخرى']] as [$user, $name]) {
            $this->assertSame([$name], Actor::run($user, null, fn () => DB::table('patients')->pluck('first_name')->all()));
        }
        $this->assertSame(0, DB::table('patients')->count());

        // Nor can anyone add a row for someone else.
        $row = ['user_id' => $b, 'file_number' => FileNumber::generate(), 'first_name' => 'اسم', 'father_name' => 'اسم', 'family_name' => 'اسم', 'birth_date' => '1990-01-01', 'sex' => 'male'];
        $this->assertThrows(fn () => Actor::run($a, null, fn () => DB::table('patients')->insert($row)), fn (QueryException $e) => $e->getCode() === '42501');

        // A file number in use can be neither seen nor taken, and leaves the transaction usable for another number.
        $used = Actor::run($a, null, fn () => DB::table('patients')->value('file_number'));
        $c = $this->owner()->scalar('select uuidv7()');
        $this->owner()->table('users')->insert(['id' => $c, 'kind' => 'patient', 'username' => 'third_user', 'password' => '$argon2id$fake', 'phone' => '+218910000003', 'phone_verified_at' => now()]);
        $row['user_id'] = $c;
        $this->assertSame([0, 1], Actor::run($c, null, fn () => [
            DB::table('patients')->insertOrIgnore(['file_number' => $used] + $row),
            DB::table('patients')->insertOrIgnore($row),
        ]));
    }

    public function test_nothing_private_reaches_the_log(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'log');
        config(['logging.default' => 'single', 'logging.channels.single.path' => $file]);
        Log::forgetChannel('single');

        try {
            $this->sender->down = true;
            foreach ([CodeDeliveryFailed::class, RuntimeException::class] as $this->sender->failure) {
                $this->register()->assertStatus(503);
            }
            $this->sender->down = false;
            $first = $this->challenge();
            $code = $this->sender->lastCode();
            $this->patient(['username' => 'other_user']);
            $this->verify($first, $code)->assertStatus(422);

            $log = file_get_contents($file);
            $this->assertStringContainsString('RuntimeException', $log); // The kind of outage is worth a line.
            foreach (['910000001', 'Could not send', 'test@example.com', 'test_user', 'تجربة', 'long enough', $code] as $private) {
                $this->assertStringNotContainsString($private, $log);
            }
        } finally {
            unlink($file);
        }
    }

    /** @return array{int, int} */
    private function counts(): array
    {
        return [$this->owner()->table('users')->count(), $this->patients()];
    }

    /** Row security is forced on the owner too, so the count goes user by user. */
    private function patients(): int
    {
        return $this->owner()->table('users')->pluck('id')
            ->sum(fn (string $id) => Actor::run($id, null, fn () => Patient::query()->count()));
    }
}
