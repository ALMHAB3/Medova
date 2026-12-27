<?php

namespace App\Modules\Accounts;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/** An account. The table has no row security, because login must find it first: only this module may query it. */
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

        return self::query()->where($column, $contact)->whereNotNull("{$column}_verified_at")->first();
    }

    public static function contactColumn(string $channel): string
    {
        return match ($channel) {
            'sms' => 'phone',
            'email' => 'email',
        };
    }
}
