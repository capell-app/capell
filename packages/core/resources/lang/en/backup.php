<?php

declare(strict_types=1);

return [
    'untrusted_signature' => 'Backup manifest signature is missing, invalid, or signed by an untrusted key.',
    'signing_unavailable' => 'Backup signing requires the Sodium PHP extension.',
    'signing_key_invalid' => 'The backup signing key is not configured or is invalid.',
    'unsafe_source' => 'Backup media artifact has an unsafe source target.',
    'destinations_collide' => 'Backup media destinations collide.',
    'restore_media_failed' => 'Media restore stopped after :restored of :expected files: :reason',
    'restore_doctor_process_failed' => 'The doctor could not run against the scratch database (exit code :exit): :reason',
    'restore_doctor_invalid_json' => 'The doctor ran against the scratch database but did not return a valid JSON report (exit code :exit): :reason',
    'restore_doctor_checks_failed' => '{1} :count doctor check failed against the scratch database.|[2,*] :count doctor checks failed against the scratch database.',
    'restore_failed_check' => ':label (:id): :message',
    'restore_failed_check_remedy' => 'Remedy: :remedy',
    'restore_data_is_back' => 'The data is back, in a database of its own: :snapshot',
    'restore_code_is_newer' => 'The installed code is newer than this backup. The site needs one more step before it can use this database. Choose one:',
    'restore_next_upgrade' => 'Keep the installed versions: let the site use this database, then run php artisan capell:upgrade',
    'restore_next_go_back' => 'Go back to the versions of the backup: let the site use this database, put back composer.json and composer.lock from the same time, then run composer install. The upgrade guide has the full list under Going back.',
    'restore_checks_after_upgrade' => 'These checks can only be judged after that step. Run php artisan capell:doctor then:',
    'restore_retained_targets' => 'The scratch targets were left in place for diagnosis. No live database or media was changed.',
    'restore_retained_database' => 'Scratch database',
    'restore_retained_media' => 'Scratch media',
    'restore_retained_media_value' => ':restored of :expected files written to disk ":disk", prefix ":prefix"',
    'restore_retry' => 'Inspect the scratch targets, then remove them manually. Retry with a new scratch database name and an empty media prefix; the restore refuses a non-empty prefix.',
    'state_key_differs' => 'This snapshot was taken with a different APP_KEY, so its encrypted columns would be unreadable here. Restore with the original key, or pass --accept-key-mismatch to restore anyway.',
    'state_differs_heading' => 'The running application differs from the one this snapshot was taken on:',
    'state_lock_differs' => 'composer.lock is not the one the snapshot was taken with.',
    'state_package_differs' => 'Capell package :change',
    'state_extension_differs' => 'Enabled extension :change',
    'state_migration_differs' => 'Last migration: the snapshot ran :snapshot, this application has :running.',
    'temporary_release_failed' => 'Unable to release a backup temporary file.',
];
