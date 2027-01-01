<?php

declare(strict_types=1);

return [
    'checks' => [
        'cache_lock' => 'Cache-Sperre',
        'database_connectivity' => 'Verbindung zur Datenbank',
        'legacy_upgrade_command' => 'Älterer Aktualisierungsschritt',
        'migration_lock_path' => 'Sperrdatei für Migrationen',
        'queue_connection' => 'Warteschlange',
        'upgrade_operation_tables' => 'Tabellen für Upgrades',
    ],
    'lock' => [
        'nameless_server' => 'einem Server ohne Namen',
        'on_server' => 'auf :host',
        'process_on_server' => 'Prozess :process auf :host',
        'nameless' => 'Ein anderes Upgrade läuft, oder die Datenbank gibt keine Auskunft. Es wurde nichts geändert. Wurde ein Upgrade abgebrochen, führen Sie den Befehl in 25 Minuten noch einmal aus.',
        'running' => 'Ein anderes Upgrade läuft: :holder, seit :since. Es wurde nichts geändert. Führen Sie den Befehl noch einmal aus, wenn es beendet ist. Endet es nie, zeigt dieser Befehl, was noch arbeitet: lsof :file',
        'database_busy' => 'Das letzte Upgrade (:holder, seit :since) wurde abgebrochen, aber die Datenbank arbeitet noch an seiner letzten Änderung. Es wurde nichts geändert. Führen Sie den Befehl in einigen Minuten noch einmal aus.',
        'unknown' => 'Ein anderes Upgrade hält die Sperre: :holder, seit :since. Dieser Server kann nicht sehen, ob es noch läuft. Darum wurde nichts geändert. Wenn Sie wissen, dass es abgebrochen wurde, führen Sie aus: :command Wenn nicht, warten Sie: Die Sperre endet um :until.',
        'stopped' => 'Das letzte Upgrade (:holder, seit :since) wurde abgebrochen, bevor es fertig war. Dieses erledigt, was noch fehlt.',
        'freed' => 'Die Sperre des abgebrochenen Upgrades (:holder, seit :since) ist aufgehoben. Führen Sie jetzt aus: php artisan capell:upgrade --force',
        'free_nothing' => 'Kein Upgrade hält diese Sperre mehr. Führen Sie aus: php artisan capell:upgrade --force',
        'free_other' => 'Inzwischen hat ein anderes Upgrade die Sperre. Darum bleibt sie bestehen.',
        'run_stopped' => 'Das Upgrade wurde abgebrochen, bevor es fertig war. Das nächste erledigt, was noch fehlt.',
    ],
    'site' => [
        'still_closed' => 'Besucher sehen noch, dass die Website geschlossen ist. Bauen Sie zuerst die Styles und Skripte, falls noch nicht geschehen. Öffnen Sie die Website dann mit: php artisan up',
        'stays_closed' => 'Die Website bleibt für Besucher geschlossen, weil das Upgrade nicht fertig wurde. Wenn die Ursache behoben ist, führen Sie aus: php artisan capell:upgrade --force',
    ],
    'readiness' => [
        'tables_failed' => 'Die Tabellen für Upgrades ließen sich nicht prüfen: :error',
        'tables_missing' => 'Die Tabellen für Upgrades fehlen. Führen Sie den Upgrade-Befehl von Hand auf dem Server aus.',
        'tables_ready' => 'Die Tabellen für Upgrades sind vorhanden.',
        'queue_not_ready' => ':reason Oder führen Sie das Upgrade von Hand auf dem Server aus.',
        'queue_ready' => 'Die Warteschlange „:connection“ kann Upgrades im Hintergrund ausführen.',
        'coordination_held' => 'Die Sperre für Upgrades ist schon vergeben oder nicht verfügbar.',
        'coordination_failed' => 'Die Sperre im Cache ließ sich nicht prüfen: :error',
        'coordination_ready' => 'Die Sperre für Upgrades ist verfügbar.',
        'migration_unopened' => 'Die Sperrdatei für Migrationen lässt sich nicht öffnen.',
        'migration_failed' => 'In den Ordner der Sperrdatei für Migrationen kann nicht geschrieben werden: :error',
        'migration_ready' => 'In den Ordner der Sperrdatei für Migrationen kann geschrieben werden.',
        'database_failed' => 'Die Verbindung zur Datenbank ist fehlgeschlagen: :error',
        'database_ready' => 'Die Verbindung zur Datenbank steht.',
        'older_step' => 'Das Paket :package verwendet noch einen älteren Schritt für Aktualisierungen. Er läuft weiterhin, Sie müssen jetzt nichts tun.',
    ],
];
