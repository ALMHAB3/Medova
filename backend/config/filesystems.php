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
        // The encrypted copies of the audit (AuditArchive), outside the application. Local, so not yet the copy off the server.
        'audit-archive' => [
            'driver' => 'local',
            'root' => env('AUDIT_ARCHIVE_PATH'),
            'serve' => false,
            'throw' => true,
        ],
    ],
];
