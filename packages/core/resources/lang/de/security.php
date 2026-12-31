<?php

declare(strict_types=1);

return [
    'lockdown_page' => [
        'title' => 'Vorübergehend nicht erreichbar',
        'message' => 'Diese Website ist vorübergehend nicht erreichbar.',
    ],
    'registry' => [
        'owner_conflict' => 'Die Sicherheitsschwachstelle :id gehört zu :owner und kann nicht durch :replacement ersetzt werden.',
    ],
    'command' => [
        'scan_id' => 'Scan-ID: :id',
        'runs' => 'Angewendete Änderungen: :applied; fehlgeschlagen: :failed.',
        'retired' => 'Knoten :node wurde aus dem Sicherheitsverbund entfernt.',
        'registry_unknown' => 'Das Register der Sicherheitsknoten ist nicht verfügbar oder ungültig. Prüfen Sie den Verbund, bevor Sie fortfahren.',
        'refresh_single_node' => 'Diese Installation hat nur einen Knoten. Es gibt nichts zu aktualisieren.',
        'refresh_description' => 'Freigegebene Sicherheitsänderungen auf diesem Knoten anwenden und an den restlichen Verbund melden.',
        'refresh_no_acknowledgement' => 'Auf diesem Knoten wurden keine ausstehenden Änderungen bestätigt.',
        'refresh_node' => 'Knoten :node hat ausstehende Änderungen übernommen. Bestätigt: :acknowledged. Abgeschlossen: :completed.',
    ],
    'doctor' => [
        'label' => 'Sicherheitslage',
        'never_scanned' => 'Noch kein Sicherheitsscan wurde erfolgreich abgeschlossen. Führen Sie php artisan capell:security:scan aus.',
        'failed_scan' => 'Der Sicherheitsscan wurde um :time mit Fehlern beendet. Führen Sie den Scan erneut aus.',
        'message' => 'Offene Sicherheitsbefunde: :critical kritisch, :high hoch.',
        'action' => 'Führen Sie php artisan capell:security:scan aus und prüfen Sie die Befunde.',
        'node_collision' => 'Mehrere Hosts haben den Sicherheitsknoten :node registriert. Geben Sie jedem Host eine eindeutige Knoten-ID.',
        'unknown_fleet' => 'Die Knotenzugehörigkeit für den Behebungslauf :run ist unbekannt. Prüfen Sie dies, bevor Sie die Änderung abschließen.',
        'pending_nodes' => '{1} :count freigegebene Änderung wartet auf diese Knoten: :nodes. Prüfen Sie, ob der Scheduler auf jedem Knoten läuft.|[2,*] :count freigegebene Änderungen warten auf diese Knoten: :nodes. Prüfen Sie, ob der Scheduler auf jedem Knoten läuft.',
    ],
    'remediation' => [
        'no_fix' => 'Für die Sicherheitsschwachstelle :id ist keine automatische Behebung registriert.',
        'approval_requires_finding' => 'Führen Sie zuerst einen Scan aus und geben Sie einen offenen Befund mit dieser Schwachstellen-ID frei.',
        'approval_required' => 'Dieser Befund benötigt eine eigene Freigabe.',
        'evidence_changed' => 'Die Belege haben sich seit der Freigabe geändert. Prüfen und geben Sie den Befund erneut frei.',
        'approval_revoked' => 'Die Freigabe für diese Änderung wurde zurückgezogen oder passt nicht mehr zur Behebung.',
        'advice_only' => 'Befunde der Analyse sind nur Hinweise.',
        'not_confirmed' => 'Durch den letzten Scan nicht bestätigt.',
        'fix_changed' => 'Die Behebung wurde seit der Freigabe geändert. Geben Sie sie erneut frei.',
        'env_ambiguous' => 'Die Umgebungsdatei muss von Hand geprüft werden, bevor diese Einstellung geändert wird.',
        'env_locked' => 'Die Umgebungsdatei wird gerade geändert. Versuchen Sie es später erneut.',
        'started' => 'Die freigegebene Änderung wird gestartet.',
        'failed' => 'Die Änderung konnte nicht abgeschlossen werden. Prüfen Sie die Installationseinstellungen.',
        'already_set' => 'Die Einstellungen haben bereits die erforderlichen Werte.',
        'changed' => 'Die Einstellungen wurden aktualisiert.',
        'cache_refreshed' => 'Der Konfigurations-Cache wurde geleert.',
        'cache_refresh_required' => 'Die Einstellungen wurden aktualisiert. Leeren Sie den Konfigurations-Cache, damit sie wirksam werden.',
        'debug' => 'Debug-Modus ausschalten.',
        'cookie' => 'Sichere und nur per HTTP zugängliche Sitzungscookies verlangen.',
        'updates' => 'Capell erlauben, Sicherheitsveröffentlichungen für dieses Paket automatisch zu übernehmen.',
        'https_required' => 'Richten Sie HTTPS ein, bevor Sie die Cookie-Einstellungen ändern.',
        'pending_nodes' => '{1} Auf diesem Knoten angewendet. Die Anwendung auf :count weiterem Knoten steht noch aus.|[2,*] Auf diesem Knoten angewendet. Die Anwendung auf :count weiteren Knoten steht noch aus.',
        'pending_nodes_skip' => 'Eine Änderung zu diesem Befund wird noch auf anderen Knoten angewendet.',
        'nodes_not_refreshed' => 'Nicht auf jedem Knoten angewendet. Diese Knoten wurden nicht aktualisiert: :nodes.',
        'no_update_needed' => 'Das Paket fehlt, oder seine Aktualisierungsrichtlinie wurde bereits geändert.',
    ],
    'app' => [
        'debug_enabled' => [
            'title' => 'Debug-Modus ist aktiviert',
            'summary' => 'Fehlerseiten können Besuchern vertrauliche Informationen offenlegen.',
            'action' => 'Schalten Sie den Debug-Modus aus und aktualisieren Sie den Konfigurations-Cache.',
        ],
        'url_not_https' => [
            'title' => 'Die URL der Website verwendet kein HTTPS',
            'summary' => 'An die Website gesendete Informationen können unterwegs offengelegt werden.',
            'action' => 'Richten Sie HTTPS ein und ändern Sie die URL der Website.',
        ],
        'key_missing' => [
            'title' => 'Der Anwendungsschlüssel fehlt',
            'summary' => 'Die Website kann geschützte Informationen nicht sicher verschlüsseln.',
            'action' => 'Bitten Sie einen Administrator, den Anwendungsschlüssel zu konfigurieren.',
        ],
    ],
    'session' => [
        'insecure_cookie' => [
            'title' => 'Sitzungscookies sind nicht vollständig geschützt',
            'summary' => 'Eine Sitzung kann für Skripte oder eine unsichere Verbindung offenliegen.',
            'action' => 'Aktivieren Sie nach dem Einrichten von HTTPS sichere und nur per HTTP zugängliche Cookies.',
        ],
    ],
    'extension' => [
        'security_advisory' => [
            'title' => 'Für ein Paket gibt es einen Sicherheitshinweis',
            'summary' => 'Für ein installiertes Paket wurde eine Sicherheitsschwachstelle gemeldet.',
            'action' => 'Prüfen Sie den Sicherheitshinweis und installieren Sie eine korrigierte Version.',
        ],
        'auto_updates_off_for_advisory' => [
            'title' => 'Sicherheitsaktualisierungen sind nicht automatisch',
            'summary' => 'Ein Paket mit Sicherheitshinweis kann angreifbar bleiben, bis es aktualisiert wird.',
            'action' => 'Prüfen Sie den Sicherheitshinweis und wählen Sie eine passende Aktualisierungsrichtlinie.',
        ],
    ],
];
