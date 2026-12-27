<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\KeyedHash;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * An account of one kind: patient or staff. Every row can be read, because login must find it before anyone is the actor: only this module may
 * query it. The database lets an account change only itself, inside Actor::run.
 */
class User extends Authenticatable
{
    use HasApiTokens;

    /** For the field app of a request: the patient app and the apps of staff each serve one kind of account. */
    public const KIND_RULES = ['bail', 'required', 'string', 'in:patient,staff'];

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $hidden = ['password'];

    protected $casts = ['phone_verified_at' => 'immutable_datetime', 'email_verified_at' => 'immutable_datetime'];

    /** An unverified contact belongs to nobody: anyone could have typed it. A patient and staff may share a verified one. */
    public static function findByVerified(string $kind, string $channel, string $contact): ?self
    {
        $column = self::contactColumn($channel);

        // lower() is what the unique index of the emails is on; they are stored in lower case.
        return self::query()->where('kind', $kind)->whereRaw($channel === 'email' ? 'lower(email) = ?' : 'phone = ?', [$contact])->whereNotNull("{$column}_verified_at")->first();
    }

    /**
     * For the other modules, which may not query accounts themselves.
     *
     * @param  list<string>  $ids
     * @return Collection<int, self> the oldest first
     */
    public static function staff(array $ids): Collection
    {
        return self::query()->where('kind', 'staff')->whereKey($ids)->orderBy('id')->get();
    }

    /** The account as saved now. Nobody else can change it, or start a session for it, until this transaction ends. */
    public static function lock(string $id): self
    {
        return self::query()->whereKey($id)->lockForUpdate()->sole();
    }

    /** False for staff who have not accepted their invitation yet, or not again since an administrator reset them. */
    public function isActive(): bool
    {
        return $this->password !== null;
    }

    /** Differs after every change of the password or a contact, even one that was changed back. */
    public function credentialsHash(): string
    {
        return KeyedHash::of('credentials', json_encode(array_map(
            $this->getRawOriginal(...),
            ['password', 'phone', 'phone_verified_at', 'email', 'email_verified_at'],
        ), JSON_THROW_ON_ERROR));
    }

    public static function contactColumn(string $channel): string
    {
        return match ($channel) {
            'sms' => 'phone',
            'email' => 'email',
        };
    }
}
