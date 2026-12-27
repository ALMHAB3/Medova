<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\KeyedHash;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * An account. Every row can be read, because login must find it before anyone is the actor: only this module may
 * query it. The database lets an account change only itself, inside Actor::run.
 */
class User extends Authenticatable
{
    use HasApiTokens;

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $hidden = ['password'];

    protected $casts = ['phone_verified_at' => 'immutable_datetime', 'email_verified_at' => 'immutable_datetime'];

    /** An unverified contact belongs to nobody: anyone could have typed it. */
    public static function findByVerified(string $channel, string $contact): ?self
    {
        $column = self::contactColumn($channel);

        // lower() is what the unique index of the emails is on; they are stored in lower case.
        return self::query()->whereRaw($channel === 'email' ? 'lower(email) = ?' : 'phone = ?', [$contact])->whereNotNull("{$column}_verified_at")->first();
    }

    /** The account as saved now. Nobody else can change it, or start a session for it, until this transaction ends. */
    public static function lock(string $id): self
    {
        return self::query()->whereKey($id)->lockForUpdate()->sole();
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
