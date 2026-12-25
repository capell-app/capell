<?php

declare(strict_types=1);

return [
    'authorisation' => [
        'required' => ':package needs valid Marketplace authorisation. Connect your account and activate it before installing or enabling.',
    ],
    'receipt_import' => [
        'unreadable' => 'The receipt bundle at :path cannot be read. Check the path and file permissions, then run the import again.',
        'invalid' => 'This file is not a Marketplace receipt bundle. Download a new bundle for this installation from the Marketplace.',
        'wrong_instance' => 'This bundle was issued for a different installation. Check CAPELL_MARKETPLACE_INSTANCE_ID, or download the bundle issued for this installation.',
        'summary' => 'Imported :accepted receipts; :rejected were refused because they are not valid for this installation.',
        'catalogue_rejected' => 'The commercial catalogue was refused: it is older than the current one or its signature does not verify. Package classifications are unchanged.',
    ],
    'install_plan' => [
        'bundle_members' => 'Installs the bundle members first: :members',
        'schema_migrations' => 'Publishes and runs the extension database migrations.',
        'settings_migrations' => 'Publishes and runs the extension settings migrations.',
        'setup' => 'Runs the setup :setup when the extension is new to this site.',
        'install_command' => 'Runs the install command :command.',
        'install_action' => 'Runs the install Action :action.',
        'nothing_declared' => 'Declares no migrations and no install command or Action.',
    ],
    'public_files_left' => 'These files of an extension that is no longer installed could not be deleted, and your web server may still show them to visitors: :paths. Check the folder permissions, then delete them.',
    'uninstall_needed_by' => ':package cannot be uninstalled because these installed extensions need it: :dependents. Uninstall those first, then run this again.',
    'already_installed' => ':extension is already installed and on, with its data. Nothing to do. To run its install steps again, add --include-installed.',
    'setup' => [
        'failed' => 'Installed, but not ready to use yet: the setup of :extensions did not finish, so pages, page types or menus can be missing. Run :command to finish it. The reason is in the site log.',
        'kept' => ':extension was on this site before, so its setup was not run and its content stays as you left it. To run it on purpose: :command --include-installed --setup. It can change pages, layouts and menus.',
        'healthy' => 'Every active extension has finished its setup.',
        'unfinished' => 'The setup of these extensions did not finish, so pages, page types or menus can be missing: :extensions.',
        'remediation' => 'Run :commands on the server. If it fails again, the reason is in the site log.',
    ],
    'files' => [
        'copied' => '{0} Every public file of your extensions was in place.|{1} Put :count public file of your extensions in place.|[2,*] Put :count public files of your extensions in place.',
        'not_copied' => 'Could not put the public files of :extension in place: :reason',
        'failed' => 'Some of the files that pages or the admin load for your extensions could not be put in place. Run :command on the server.',
        'upgrade_task' => 'Put the public files of your extensions in place',
        'healthy' => 'The public files of every active extension are in place.',
        'out_of_date' => 'Pages or the admin load files that are missing or older than the extension: :extensions.',
        'unknown' => 'Capell could not find out whether the public files of your extensions are in place.',
        'remediation' => 'Run :command on the server.',
    ],
    'quarantine' => [
        'unavailable' => 'Quarantine state unavailable. Restore access to the quarantine store before enabling extensions.',
        'doctor' => ':package is quarantined after :failing failed verification; quarantined with it: :set',
        'not_quarantined' => ':package is not quarantined.',
        'released' => ':package passed verification and has been released from quarantine.',
        'release_refused' => ':package stays quarantined because it does not verify: :reason',
    ],
    'verification' => [
        'quarantined' => ['message' => ':package is quarantined because a package changed with it failed verification.', 'next_action' => 'Resolve the failing package, then run php artisan capell:extensions:release-quarantine :package.'],
        'content_hash_mismatch' => ['message' => 'Installed contents for :package do not match the release content hash.', 'next_action' => 'Obtain the intended release from a trusted source before retrying.'],
        'release_digest_not_compared' => ['message' => 'The release for :package supplied no content hash or checksum to compare, so its installed contents could not be checked.', 'next_action' => 'Install a release that publishes a content hash, or ask the publisher to add one.'],
        'release_digest_missing_for_installed_version' => ['message' => 'The Marketplace published no single digest for the version of :package that Composer installed, so its contents could not be checked.', 'next_action' => 'Install a version the Marketplace publishes a digest for, or ask the publisher to have this version reviewed.'],
        'quarantine_evidence_still_fails' => ['message' => 'The installed contents of :package still do not match the digest recorded when it was quarantined.', 'next_action' => 'Reinstall :package from a trusted release, then release the quarantine again.'],
        'content_hash_unreadable' => ['message' => 'Installed contents for :package could not be verified.', 'next_action' => 'Check the package files and retry with a trusted release.'],
        'hash_failed' => 'Unable to hash the extension directory. Check that it is readable and contains no symbolic links.',
        'manifest_invalid_safe' => 'The manifest for :package is invalid, so the extension cannot be verified.',
        'skipped' => 'Verification is not required for the trusted package :package.',
        'passed' => 'Verification passed for :package.',
        'failed' => 'Verification failed for :package.',
        'continued' => 'Verification failed for :package; continuing under the current policy.',
        'not_installed' => [
            'message' => 'The package :package is not installed, so it cannot be verified.',
            'next_action' => 'Install the package and try again.',
        ],
        'version_outside_constraint' => [
            'message' => 'The installed version of :package does not meet the requested version, so it cannot be accepted.',
            'next_action' => 'Install a version matching the requested constraint.',
        ],
        'not_an_upgrade' => [
            'message' => 'The installed version of :package is not newer than the previous version, so the upgrade cannot be accepted.',
            'next_action' => 'Install a newer version and try again.',
        ],
        'composer_plugin' => [
            'message' => 'The package :package declares a Composer plugin, so it cannot be accepted under the current policy.',
            'next_action' => 'Review the package and plugin policy before trying again.',
        ],
        'manifest_missing' => [
            'message' => 'The manifest for :package is missing, so the extension cannot be verified.',
            'next_action' => 'Reinstall the package with its manifest.',
        ],
        'manifest_invalid' => [
            'message' => 'The manifest for :package is invalid, so the extension cannot be verified: :reason',
            'next_action' => 'Correct the manifest and try again.',
        ],
        'manifest_identity_mismatch' => [
            'message' => 'The manifest identity for :package does not match the requested extension, so it cannot be accepted.',
            'next_action' => 'Install the intended package and try again.',
        ],
        'autoload_escapes_package' => [
            'message' => 'An autoload entry for :package is missing or points outside the package, so it cannot be accepted.',
            'next_action' => 'Correct the package autoload entries and try again.',
        ],
        'provider_file_missing' => [
            'message' => 'A class declared by :package has no matching file inside the package, so it cannot be accepted.',
            'next_action' => 'Restore the declared class file and try again.',
        ],
        'checksum_not_for_installed_release' => [
            'message' => 'The checksum for :package does not apply to the installed release.',
            'next_action' => 'Obtain a checksum for the installed release.',
        ],
        'checksum_missing' => [
            'message' => 'The distribution checksum for :package is missing, so it cannot be compared.',
            'next_action' => 'Reinstall the package with its expected checksum.',
        ],
        'checksum_mismatch' => [
            'message' => 'The distribution checksum for :package differs from the expected value, so it cannot be accepted.',
            'next_action' => 'Obtain the package from a trusted source and try again.',
        ],
    ],
    'migration_cleanup_blocked' => 'Uninstall is incomplete: these published migrations could not be removed: :paths. Fix their file permissions, then retry: :command. Uninstall hooks, data deletion and package removal have not run.',
    'auto_update_policies' => [
        'none' => 'Never update automatically',
        'patch' => 'Patch releases only',
        'minor' => 'Patch and minor releases',
        'security' => 'Security releases only',
    ],
    'release_kinds' => [
        'patch' => 'Patch release',
        'minor' => 'Minor release',
        'major' => 'Major release',
        'unknown' => 'Unknown release',
    ],
];
