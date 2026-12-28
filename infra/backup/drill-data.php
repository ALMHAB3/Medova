<?php

// Fake people for restore-drill.sh, and what only the application itself can tell of a restored database. Needs the
// development packages of Composer. The drill sets every value of the environment, so this reaches its own database only.

use App\Modules\Shared\Actor;
use App\Modules\Shared\Audit;
use App\Modules\Shared\KeyedHash;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actors;
use Tests\Support\CommitsData;
use Tests\Support\OpensRecords;

if (getenv('MEDOVA_DRILL') !== '1') {
    fwrite(STDERR, "Only for infra/backup/restore-drill.sh.\n");
    exit(1);
}

require __DIR__.'/../../backend/vendor/autoload.php';
$app = require __DIR__.'/../../backend/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$people = new class
{
    use CommitsData, OpensRecords;

    private const SECRET = 'not a real two-factor secret';

    /** One of each kind of person, a consent, an opened record and an administrator with two-factor. */
    public function create(): void
    {
        [$patient, $doctor, $administrator] = [Actors::patient(), Actors::doctor(), Actors::administrator()];
        $this->consent($doctor, $patient);
        $id = $this->patientId($patient);
        Actor::run($patient->id, null, fn () => $this->allergy($id, 'مادة المثال'));
        Actor::run($doctor->id, $doctor->organization, fn () => Audit::allowed('allergies_read', $id, 'patient', $id));
        $this->owner()->table('two_factor_secrets')->insert(['user_id' => $administrator->id, 'secret' => Crypt::encryptString(self::SECRET), 'last_used_step' => 0]);
        // For something that only the right APP_KEY gives again, without anything encrypted.
        $this->owner()->table('users')->where('id', $administrator->id)->update(['email' => KeyedHash::of('drill', 'value').'@example.com']);
        echo Actors::phone($patient->id), "\n";
    }

    /** A person by whom one can tell to which moment the database went back, and an entry of the audit about them. */
    public function mark(string $name): void
    {
        $id = $this->owner()->scalar('select uuidv7()');
        $this->owner()->table('users')->insert(['id' => $id, 'kind' => 'staff', 'phone' => sprintf('+21894%07d', crc32($name) % 10_000_000)]);
        Actor::run($id, null, fn () => Audit::allowed("drill_$name"));
        echo $id, "\n";
    }

    /** The mistake that the drill undoes. */
    public function lose(string $id): void
    {
        $this->owner()->delete('delete from users where id = ?', [$id]);
    }

    /** What people do after the mistake, and what look.sh has to show of it: a new patient, allergies, a consent and someone who leaves. */
    public function later(): void
    {
        Closure::bind(fn () => self::$people = 100, null, Actors::class)(); // It counts from 1 again, and those names are taken.
        $patient = Actors::patient();
        $id = $this->patientId($patient);
        Actor::run($patient->id, null, fn () => $this->allergy($id, 'مادة لاحقة'));
        $this->owner()->update('update consents set revoked_at = now()');
        $this->owner()->update("update staff_memberships set ended_at = now() where role = 'doctor'");
        echo $this->owner()->scalar('select file_number from patients where id = ?', [$id]), "\n";
    }

    /** With the key of the application, what it encrypted can be read again. */
    public function decrypt(): void
    {
        $administrator = $this->owner()->table('platform_roles')->where('role', 'administrator')->value('user_id');
        $secret = Actor::run($administrator, null, fn () => DB::table('two_factor_secrets')->where('user_id', $administrator)->value('secret'));

        if (Crypt::decryptString($secret) !== self::SECRET || $this->owner()->table('users')->where('id', $administrator)->value('email') !== KeyedHash::of('drill', 'value').'@example.com') {
            throw new RuntimeException('What the application encrypted cannot be read.');
        }
    }
};

// Laravel shows an error that nobody catches, but then ends as if all were well.
try {
    $people->{$argv[1]}(...array_slice($argv, 2));
} catch (Throwable $e) {
    fwrite(STDERR, $e::class.': '.$e->getMessage()."\n");
    exit(1);
}
