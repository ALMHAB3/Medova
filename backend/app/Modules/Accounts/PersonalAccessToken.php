<?php

namespace App\Modules\Accounts;

use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken as SanctumToken;

/**
 * Sanctum writes last_used_at while it authenticates, before the actor middleware opens its transaction. So it
 * is saved even when the request fails. It updates that column only, and an update cannot bring back a deleted token.
 */
class PersonalAccessToken extends SanctumToken
{
    public const UPDATED_AT = null;

    /** The database creates the id. */
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['two_factor_passed_at' => 'immutable_datetime'];
    }

    /** PostgreSQL would raise an error for an id that is not a UUID; it is simply an unknown token. */
    public static function findToken($token)
    {
        return Str::isUuid(Str::before($token, '|')) ? parent::findToken($token) : null;
    }
}
