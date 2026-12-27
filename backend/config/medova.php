<?php

return [
    'accounts' => [
        'minimum_age' => 16,
    ],

    // A client is one address, which a mobile network may share among many customers.
    'limits' => [
        'auth_requests_per_client_per_minute' => 30,
        'sends_per_client_per_hour' => 60,
        'sends_per_destination_per_hour' => 3, // For each purpose.
    ],
];
