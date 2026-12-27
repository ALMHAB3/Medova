<?php

namespace App\Modules\Accounts;

use Illuminate\Database\Eloquent\Model;

/** The database shows only the rows that belong to the actor, so this is empty outside Actor::run. */
class Patient extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];
}
