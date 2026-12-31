<?php

declare(strict_types=1);

return [
    'owning_application_required' => 'Zum Aktivieren der installierten Laufzeit ist die zugehörige Anwendung erforderlich. Installieren Sie außerhalb der Request-Sandbox und laden Sie dauerhaft laufende Worker neu.',
    'failed_application' => 'Die installierte Laufzeit ist fehlgeschlagen. Vor der Aktivierung muss die Anwendung neu gestartet werden.',
    'application_unavailable' => 'Dieser Bereich ist nach einem Fehler bei der Registrierung der Laufzeit nicht verfügbar. Prüfen Sie das Anwendungsprotokoll, beheben Sie die Ursache und starten Sie dann die Anwendung neu oder laden Sie dauerhaft laufende Worker neu.',
    'cache_refresh_required' => 'Die Paketaktivierung ist unvollständig: Leeren Sie die Laravel-Caches für Routen, Konfiguration und Komponenten und laden Sie dann dauerhaft laufende Worker neu, bevor Sie die neuen Bereiche nutzen.',
    'routes_still_saved' => 'Die Erweiterung ist ausgeschaltet, aber ihre Webadressen antworten möglicherweise noch, weil diese gespeicherten Routen nicht gelöscht werden konnten: :paths. Löschen Sie die Dateien und prüfen Sie dann die Berechtigungen von bootstrap/cache.',
    'cache_removal_failed' => 'Der gespeicherte Cache [:path] konnte nicht entfernt werden. Prüfen Sie die Dateiberechtigungen und versuchen Sie es erneut.',
    'cache_key_removal_failed' => 'Der zwischengespeicherte Wert [:key] konnte nicht entfernt werden. Prüfen Sie das Cache-Backend und versuchen Sie es erneut.',
    'cache_namespace_rotation_failed' => 'Das Cache-Backend hat die Invalidierung des Namensraums nicht bestätigt. Die Reparatur ist unvollständig. Prüfen Sie das Cache-Backend und versuchen Sie es erneut.',
    'diagnostic_label' => 'Fehler der installierten Laufzeit',
    'diagnostic_ok' => 'Keine Fehler der installierten Laufzeit in dieser Anwendung.',
    'diagnostic_failed' => 'Registrierung der installierten Laufzeit fehlgeschlagen für: :packages.',
    'diagnostic_remediation' => 'Sehen Sie sich die ursprüngliche Ausnahme im Anwendungsprotokoll an, reparieren Sie das Paket und versuchen Sie es in einer neu gestarteten Anwendung erneut. Laden Sie Octane neu und starten Sie dauerhaft laufende Worker und Scheduler neu.',
    'retained_reload_required' => 'Die Installation ist vermerkt und die lokalen Caches sind geleert. Noch zu tun: Aktualisieren Sie den Cache auf allen anderen Knoten und laden Sie Octane und dauerhaft laufende Scheduler-Prozesse neu. Dass die neuen Bereiche dort erreichbar sind, ist noch nicht bestätigt.',
    'queue_workers' => 'Queue-Worker',
    'start' => 'Capell-Laufzeit wird aktualisiert',
    'passed' => 'bestanden',
    'failed' => 'fehlgeschlagen',
    'skipped' => 'übersprungen',
    'success' => 'Capell-Laufzeit erfolgreich aktualisiert.',
    'failure' => 'Die Aktualisierung der Capell-Laufzeit wurde mit Fehlern abgeschlossen. Prüfen Sie jeden oben fehlgeschlagenen Schritt.',
];
