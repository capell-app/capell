<?php

declare(strict_types=1);

return [
    'section' => 'Empfohlene Einstellungen',
    'healthy' => 'Keine Änderungen empfohlen. Die gemessenen Einstellungen für PHP, OPcache, Warteschlange und Speicher passen zu diesem Server.',
    'healthy_label' => 'Servereinstellungen',
    'not_measured' => 'Nicht gemessen: :setting ließ sich von hier aus nicht lesen, daher gibt Capell dafür keine Empfehlung.',
    'measured_detail' => 'Gemessen: :measured.',
    'change_opcache_off' => 'Wenn OPcache aus ist, setzen Sie opcache.enable=1 in der php.ini und laden Sie PHP-FPM neu. Ohne OPcache übersetzt PHP bei jeder Anfrage jede Datei neu.',
    'change_validate_timestamps' => 'Setzen Sie opcache.validate_timestamps=:recommended in der php.ini und laden Sie PHP-FPM nach jedem Release neu, damit die Worker den neuen Code übernehmen. Das Prüfen der Dateidaten bei jeder Anfrage bremst den Produktivbetrieb.',
    'change_opcache_memory' => 'Erhöhen Sie opcache.memory_consumption in der php.ini auf :recommended (MB) und laden Sie PHP-FPM neu. Ein voller Cache verdrängt Skripte und übersetzt sie neu.',
    'change_opcache_interned_strings' => 'Erhöhen Sie opcache.interned_strings_buffer in der php.ini auf :recommended (MB) und laden Sie PHP-FPM neu.',
    'change_opcache_max_files' => 'Erhöhen Sie opcache.max_accelerated_files in der php.ini auf :recommended und laden Sie PHP-FPM neu. Skripte über der Grenze werden nicht zwischengespeichert.',
    'change_fpm_max_children' => 'Senken Sie pm.max_children in der PHP-FPM-Pooldatei von :measured auf :recommended und laden Sie PHP-FPM neu. Mehr Worker, als Speicher und Kerne tragen, treiben den Server ins Swapping.',
    'change_swap_pressure' => 'Ergänzen Sie Arbeitsspeicher oder senken Sie pm.max_children in der PHP-FPM-Pooldatei. Der Server hat diese Woche :measured seines Swaps belegt, was jede Anfrage bremst.',
    'change_idle_queue_workers' => 'Anzahl der Queue-Worker: empfohlen :recommended statt :measured. In den letzten 7 Tagen hat kein Job in der Warteschlange gewartet. Senken Sie numprocs in der Supervisor- oder systemd-Unit, die queue:work startet.',
    'uploads_label' => 'Größe beim Hochladen',
    'uploads_room' => 'Dateien bis :limit lassen sich hochladen. Das reicht für die meisten Filme.',
    'uploads_small' => 'Dateien bis :limit lassen sich hochladen. Die meisten Filme brauchen 50 MB oder mehr.',
    'uploads_change' => 'Um Filme anzunehmen, erhöhen Sie diese Werte auf 50 MB oder mehr: :settings. Laden Sie danach PHP neu.',
    'uploads_setting' => ':setting (jetzt :limit)',
    'deferrable_label' => 'Aufschiebbare geplante Aufgaben',
    'deferrable_off' => 'Aus. Alle geplanten Aufgaben laufen planmäßig, unabhängig von der Serverlast. Tragen Sie Aufgabennamen in capell.health.host.deferrable_tasks ein, damit sie warten, solange der Server stark ausgelastet ist.',
    'deferrable_listed' => 'Dürfen warten, solange der Server stark ausgelastet ist: :tasks.',
    'deferrable_none_deferred' => 'Derzeit wartet keine.',
    'deferrable_deferred' => 'Warten auf einen Nachholdurchlauf, sobald der Server nicht mehr ausgelastet ist, oder zur täglichen Nachholzeit: :tasks.',
];
