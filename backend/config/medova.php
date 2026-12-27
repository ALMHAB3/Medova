<?php

return [
    'accounts' => [
        'minimum_age' => 16,
    ],

    // Patients and staff are counted apart, even with the same phone or address.
    // A client is one address, which a mobile network may share among many customers.
    'limits' => [
        'auth_requests_per_client_per_minute' => 30,
        'sends_per_client_per_hour' => 60,
        'sends_per_destination_per_hour' => 3, // For each purpose.
        'password_failures_per_account_per_15_minutes' => 10, // Known devices of the account each have their own.
        'password_failures_per_client_per_15_minutes' => 50, // Known devices do not count here.
        'two_factor_failures_per_account_per_15_minutes' => 5,
        'notices_per_account_and_kind_per_hour' => 5,
    ],
];
