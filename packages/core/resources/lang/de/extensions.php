<?php

declare(strict_types=1);

return [
    'authorisation' => [
        'required' => ':package benötigt eine gültige Marketplace-Autorisierung. Verbinden Sie Ihr Konto und aktivieren Sie das Paket, bevor Sie es installieren oder aktivieren.',
    ],
    'receipt_import' => [
        'unreadable' => 'Das Belegpaket unter :path kann nicht gelesen werden. Prüfen Sie den Pfad und die Dateiberechtigungen und führen Sie den Import erneut aus.',
        'invalid' => 'Diese Datei ist kein Marketplace-Belegpaket. Laden Sie im Marketplace ein neues Paket für diese Installation herunter.',
        'wrong_instance' => 'Dieses Paket wurde für eine andere Installation ausgestellt. Prüfen Sie CAPELL_MARKETPLACE_INSTANCE_ID oder laden Sie das für diese Installation ausgestellte Paket herunter.',
        'summary' => ':accepted Belege importiert; :rejected wurden abgelehnt, weil sie für diese Installation nicht gültig sind.',
        'catalogue_rejected' => 'Der kommerzielle Katalog wurde abgelehnt: Er ist älter als der aktuelle oder seine Signatur ist ungültig. Die Einstufung der Pakete bleibt unverändert.',
    ],
    'install_plan' => [
        'bundle_members' => 'Installiert zuerst die Bestandteile des Bundles: :members',
        'schema_migrations' => 'Veröffentlicht die Datenbankmigrationen der Erweiterung und führt sie aus.',
        'settings_migrations' => 'Veröffentlicht die Einstellungsmigrationen der Erweiterung und führt sie aus.',
        'setup' => 'Führt die Einrichtung :setup aus, wenn die Erweiterung für diese Website neu ist.',
        'install_command' => 'Führt den Installationsbefehl :command aus.',
        'install_action' => 'Führt die Installations-Action :action aus.',
        'nothing_declared' => 'Gibt keine Migrationen und weder Installationsbefehl noch Action an.',
    ],
    'public_files_left' => 'Diese Dateien einer nicht mehr installierten Erweiterung konnten nicht gelöscht werden, und Ihr Webserver zeigt sie Besuchern möglicherweise noch an: :paths. Prüfen Sie die Ordnerberechtigungen und löschen Sie die Dateien dann.',
    'uninstall_needed_by' => ':package kann nicht deinstalliert werden, weil diese installierten Erweiterungen es benötigen: :dependents. Deinstallieren Sie diese zuerst und führen Sie den Vorgang erneut aus.',
    'already_installed' => ':extension ist bereits installiert und aktiv, mit allen Daten. Es gibt nichts zu tun. Um die Installationsschritte erneut auszuführen, fügen Sie --include-installed hinzu.',
    'setup' => [
        'failed' => 'Installiert, aber noch nicht einsatzbereit: Die Einrichtung von :extensions wurde nicht abgeschlossen, daher können Seiten, Seitentypen oder Menüs fehlen. Führen Sie :command aus, um sie abzuschließen. Die Ursache steht im Protokoll der Website.',
        'kept' => ':extension war schon einmal auf dieser Website, daher wurde die Einrichtung nicht ausgeführt und die Inhalte bleiben, wie Sie sie hinterlassen haben. Um sie bewusst auszuführen: :command --include-installed --setup. Dabei können sich Seiten, Layouts und Menüs ändern.',
        'healthy' => 'Alle aktiven Erweiterungen haben ihre Einrichtung abgeschlossen.',
        'unfinished' => 'Die Einrichtung dieser Erweiterungen wurde nicht abgeschlossen, daher können Seiten, Seitentypen oder Menüs fehlen: :extensions.',
        'remediation' => 'Führen Sie :commands auf dem Server aus. Schlägt es erneut fehl, steht die Ursache im Protokoll der Website.',
    ],
    'files' => [
        'copied' => '{0} Alle öffentlichen Dateien Ihrer Erweiterungen waren vorhanden.|{1} :count öffentliche Datei Ihrer Erweiterungen bereitgestellt.|[2,*] :count öffentliche Dateien Ihrer Erweiterungen bereitgestellt.',
        'not_copied' => 'Die öffentlichen Dateien von :extension konnten nicht bereitgestellt werden: :reason',
        'failed' => 'Einige Dateien, die Seiten oder die Verwaltung für Ihre Erweiterungen laden, konnten nicht bereitgestellt werden. Führen Sie :command auf dem Server aus.',
        'upgrade_task' => 'Öffentliche Dateien Ihrer Erweiterungen bereitstellen',
        'healthy' => 'Die öffentlichen Dateien aller aktiven Erweiterungen sind vorhanden.',
        'out_of_date' => 'Seiten oder die Verwaltung laden Dateien, die fehlen oder älter als die Erweiterung sind: :extensions.',
        'unknown' => 'Capell konnte nicht feststellen, ob die öffentlichen Dateien Ihrer Erweiterungen vorhanden sind.',
        'remediation' => 'Führen Sie :command auf dem Server aus.',
    ],
    'quarantine' => [
        'unavailable' => 'Der Quarantänestatus ist nicht verfügbar. Stellen Sie den Zugriff auf den Quarantänespeicher wieder her, bevor Sie Erweiterungen aktivieren.',
        'doctor' => ':package ist in Quarantäne, nachdem die Verifizierung von :failing fehlgeschlagen ist; mit in Quarantäne: :set',
        'not_quarantined' => ':package ist nicht in Quarantäne.',
        'released' => ':package hat die Verifizierung bestanden und wurde aus der Quarantäne entlassen.',
        'release_refused' => ':package bleibt in Quarantäne, weil die Verifizierung nicht gelingt: :reason',
    ],
    'verification' => [
        'quarantined' => [
            'message' => ':package ist in Quarantäne, weil bei einem mit ihm geänderten Paket die Verifizierung fehlgeschlagen ist.',
            'next_action' => 'Beheben Sie das fehlerhafte Paket und führen Sie dann php artisan capell:extensions:release-quarantine :package aus.',
        ],
        'content_hash_mismatch' => [
            'message' => 'Die installierten Inhalte von :package stimmen nicht mit dem Inhalts-Hash der Version überein.',
            'next_action' => 'Beziehen Sie die gewünschte Version aus einer vertrauenswürdigen Quelle, bevor Sie es erneut versuchen.',
        ],
        'release_digest_not_compared' => [
            'message' => 'Die Version von :package lieferte weder Inhalts-Hash noch Prüfsumme zum Vergleich, daher konnten die installierten Inhalte nicht geprüft werden.',
            'next_action' => 'Installieren Sie eine Version, die einen Inhalts-Hash veröffentlicht, oder bitten Sie den Herausgeber, einen zu ergänzen.',
        ],
        'release_digest_missing_for_installed_version' => [
            'message' => 'Der Marketplace hat für die von Composer installierte Version von :package keinen eindeutigen Prüfwert veröffentlicht, daher konnten die Inhalte nicht geprüft werden.',
            'next_action' => 'Installieren Sie eine Version, für die der Marketplace einen Prüfwert veröffentlicht, oder bitten Sie den Herausgeber, diese Version prüfen zu lassen.',
        ],
        'quarantine_evidence_still_fails' => [
            'message' => 'Die installierten Inhalte von :package stimmen weiterhin nicht mit dem Prüfwert überein, der bei der Quarantäne erfasst wurde.',
            'next_action' => 'Installieren Sie :package aus einer vertrauenswürdigen Version neu und heben Sie dann die Quarantäne erneut auf.',
        ],
        'content_hash_unreadable' => [
            'message' => 'Die installierten Inhalte von :package konnten nicht verifiziert werden.',
            'next_action' => 'Prüfen Sie die Paketdateien und versuchen Sie es mit einer vertrauenswürdigen Version erneut.',
        ],
        'hash_failed' => 'Für das Erweiterungsverzeichnis konnte kein Hash berechnet werden. Prüfen Sie, ob es lesbar ist und keine symbolischen Links enthält.',
        'manifest_invalid_safe' => 'Das Manifest von :package ist ungültig, daher kann die Erweiterung nicht verifiziert werden.',
        'skipped' => 'Für das vertrauenswürdige Paket :package ist keine Verifizierung erforderlich.',
        'passed' => 'Verifizierung für :package bestanden.',
        'failed' => 'Verifizierung für :package fehlgeschlagen.',
        'continued' => 'Verifizierung für :package fehlgeschlagen; gemäß der aktuellen Richtlinie wird fortgefahren.',
        'not_installed' => [
            'message' => 'Das Paket :package ist nicht installiert und kann daher nicht verifiziert werden.',
            'next_action' => 'Installieren Sie das Paket und versuchen Sie es erneut.',
        ],
        'version_outside_constraint' => [
            'message' => 'Die installierte Version von :package entspricht nicht der angeforderten Version und kann daher nicht akzeptiert werden.',
            'next_action' => 'Installieren Sie eine Version, die zur angeforderten Versionsvorgabe passt.',
        ],
        'not_an_upgrade' => [
            'message' => 'Die installierte Version von :package ist nicht neuer als die vorherige, daher kann das Upgrade nicht akzeptiert werden.',
            'next_action' => 'Installieren Sie eine neuere Version und versuchen Sie es erneut.',
        ],
        'composer_plugin' => [
            'message' => 'Das Paket :package deklariert ein Composer-Plugin und kann daher nach der aktuellen Richtlinie nicht akzeptiert werden.',
            'next_action' => 'Prüfen Sie das Paket und die Plugin-Richtlinie, bevor Sie es erneut versuchen.',
        ],
        'manifest_missing' => [
            'message' => 'Das Manifest von :package fehlt, daher kann die Erweiterung nicht verifiziert werden.',
            'next_action' => 'Installieren Sie das Paket mit seinem Manifest neu.',
        ],
        'manifest_invalid' => [
            'message' => 'Das Manifest von :package ist ungültig, daher kann die Erweiterung nicht verifiziert werden: :reason',
            'next_action' => 'Korrigieren Sie das Manifest und versuchen Sie es erneut.',
        ],
        'manifest_identity_mismatch' => [
            'message' => 'Die Identität im Manifest von :package passt nicht zur angeforderten Erweiterung, daher kann sie nicht akzeptiert werden.',
            'next_action' => 'Installieren Sie das gewünschte Paket und versuchen Sie es erneut.',
        ],
        'autoload_escapes_package' => [
            'message' => 'Ein Autoload-Eintrag von :package fehlt oder verweist außerhalb des Pakets, daher kann es nicht akzeptiert werden.',
            'next_action' => 'Korrigieren Sie die Autoload-Einträge des Pakets und versuchen Sie es erneut.',
        ],
        'provider_file_missing' => [
            'message' => 'Zu einer von :package deklarierten Klasse gibt es keine passende Datei im Paket, daher kann es nicht akzeptiert werden.',
            'next_action' => 'Stellen Sie die Datei der deklarierten Klasse wieder her und versuchen Sie es erneut.',
        ],
        'checksum_not_for_installed_release' => [
            'message' => 'Die Prüfsumme für :package gilt nicht für die installierte Version.',
            'next_action' => 'Beschaffen Sie eine Prüfsumme für die installierte Version.',
        ],
        'checksum_missing' => [
            'message' => 'Die Distributionsprüfsumme für :package fehlt und kann daher nicht verglichen werden.',
            'next_action' => 'Installieren Sie das Paket mit der erwarteten Prüfsumme neu.',
        ],
        'checksum_mismatch' => [
            'message' => 'Die Distributionsprüfsumme für :package weicht vom erwarteten Wert ab, daher kann das Paket nicht akzeptiert werden.',
            'next_action' => 'Beziehen Sie das Paket aus einer vertrauenswürdigen Quelle und versuchen Sie es erneut.',
        ],
    ],
    'migration_cleanup_blocked' => 'Die Deinstallation ist unvollständig: Diese veröffentlichten Migrationen konnten nicht entfernt werden: :paths. Korrigieren Sie die Dateiberechtigungen und wiederholen Sie dann: :command. Deinstallations-Hooks, Datenlöschung und Paketentfernung wurden noch nicht ausgeführt.',
    'auto_update_policies' => [
        'none' => 'Nie automatisch aktualisieren',
        'patch' => 'Nur Patch-Versionen',
        'minor' => 'Patch- und Minor-Versionen',
        'security' => 'Nur Sicherheitsversionen',
    ],
    'release_kinds' => [
        'patch' => 'Patch-Version',
        'minor' => 'Minor-Version',
        'major' => 'Major-Version',
        'unknown' => 'Unbekannte Version',
    ],
];
