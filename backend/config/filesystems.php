<?php

// Everything else is the framework's default. Without this it adds public /storage routes.
return [
    'disks' => [
        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => false,
            'throw' => true,
        ],
    ],
];
