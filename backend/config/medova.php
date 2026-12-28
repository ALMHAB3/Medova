<?php

return [
    'accounts' => [
        'minimum_age' => 16,
    ],

    'audit' => [
        // The owner's number: whoever opens the records of more patients than this in any 60 minutes raises an alert.
        'patients_per_hour' => 30,
        'refusals_per_hour' => 10, // This many refused tries at records in any 60 minutes raise one.
        'batch' => 5000, // Entries in one transaction, and in one file of the archive.
        'archive_path' => env('AUDIT_ARCHIVE_PATH'), // Outside the application. On this server, so not yet the copy off it.
        'archive_key' => env('AUDIT_ARCHIVE_KEY'),
        'previous_archive_keys' => array_filter(explode(',', (string) env('AUDIT_ARCHIVE_PREVIOUS_KEYS', ''))), // To read older files.
    ],

    'page_size' => 50, // Of the lists that come in pages.

    // What belongs to an account or destination, and the password failures of a client, are counted apart for patients and
    // staff. The requests and sends of a client are counted together. A client is one address, which a mobile network
    // may share among many customers.
    'limits' => [
        'auth_requests_per_client_per_minute' => 30,
        'sends_per_client_per_hour' => 60,
        'sends_per_destination_per_hour' => 3, // For each purpose.
        'password_failures_per_account_per_15_minutes' => 10, // Known devices of the account each have their own.
        'password_failures_per_client_per_15_minutes' => 50, // Known devices do not count here.
        'two_factor_failures_per_account_per_15_minutes' => 5,
        'notices_per_account_and_kind_per_hour' => 5, // For each institution, if the notice names one.
        'institution_notices_per_account_per_hour' => 10, // Over all institutions. Notices about security do not count.
        'staff_invitations_per_inviter_per_hour' => 30,
        'staff_invitations_per_organization_per_hour' => 60, // Whoever its manager is.
        'consent_requests_per_doctor_per_hour' => 20, // In all institutions together.
        // For a number that nobody has as well. The first is well below the second, so that no doctor can shut the others out.
        'consent_requests_per_doctor_and_file_number_per_hour' => 3,
        'consent_requests_per_file_number_per_hour' => 15, // By all doctors together.
        'mistyped_file_numbers_per_doctor_per_hour' => 20,
        'record_requests_per_person_per_minute' => 60, // To records of others, refused ones too.
        'own_record_changes_per_patient_per_hour' => 60,
    ],
];
