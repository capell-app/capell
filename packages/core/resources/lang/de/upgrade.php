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
