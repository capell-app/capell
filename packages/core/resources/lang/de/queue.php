<?php

declare(strict_types=1);

return [
    'connection_missing' => 'Die Warteschlangenverbindung „:connection“ ist nicht konfiguriert.',
    'sync_not_supported' => 'Die Warteschlangenverbindung „:connection“ verwendet den sync-Treiber. Richten Sie eine asynchrone Warteschlange ein und starten Sie einen Worker, bevor Sie fortfahren.',
    'database_table_missing' => 'Die Warteschlangenverbindung „:connection“ verwendet den Datenbanktreiber, aber ihre Tabelle „:table“ fehlt. Führen Sie die Migration für die Warteschlangentabelle aus, bevor Sie fortfahren.',
    'database_storage_unavailable' => 'Die Warteschlangenverbindung „:connection“ verwendet den Datenbanktreiber, aber ihre Tabelle „:table“ konnte nicht geprüft werden. Prüfen Sie die Datenbankverbindung und führen Sie die Migration für die Warteschlangentabelle aus, bevor Sie fortfahren.',
];
