<?php

use App\Modules\Accounts\User;

// Bearer tokens only: the API has no sessions, cookies or password-reset links of the framework's.
return [
    'defaults' => ['guard' => 'sanctum'],
    'guards' => ['sanctum' => ['driver' => 'sanctum', 'provider' => 'users']],
    'providers' => ['users' => ['driver' => 'eloquent', 'model' => User::class]],
];
