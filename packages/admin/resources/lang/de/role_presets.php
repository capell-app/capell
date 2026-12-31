<?php

declare(strict_types=1);

return [
    'page_title' => 'Was jede Rolle darf',
    'page_intro' => 'Jede Website hat diese drei Rollen, jede enthält alles aus der vorherigen. Eine Rolle geben Sie auf der Benutzerseite der Person. Für alles andere erstellen Sie eine eigene Rolle.',
    'one_site' => 'Wird jeweils für eine Website vergeben.',
    'author' => [
        'label' => 'Autor',
        'people' => 'Autoren',
        'description' => 'Schreibt und bearbeitet Seiten und fügt Bilder und Dateien hinzu. Online stellt sie jemand anderes.',
        'can' => [
            'write' => 'Seiten schreiben, bearbeiten und in der Vorschau ansehen',
            'addresses' => 'Seitenadressen ändern',
            'media' => 'Bilder und Dateien hinzufügen und bearbeiten',
        ],
        'cannot' => [
            'publish' => 'Seiten veröffentlichen oder gelöschte zurückholen',
            'site' => 'Menüs, Weiterleitungen oder Website-Einstellungen ändern',
        ],
    ],
    'editor' => [
        'label' => 'Redakteur',
        'people' => 'Redakteure',
        'description' => 'Alles, was ein Autor tut, und stellt Seiten online.',
        'can' => [
            'author' => 'Alles, was ein Autor darf',
            'publish' => 'Seiten veröffentlichen und auf eine frühere Fassung zurücksetzen',
            'restore' => 'Gelöschte Seiten zurückholen',
        ],
        'cannot' => [
            'delete' => 'Seiten endgültig löschen',
            'site' => 'Menüs, Weiterleitungen oder Website-Einstellungen ändern',
        ],
    ],
    'administrator' => [
        'label' => 'Administrator',
        'people' => 'Administratoren',
        'description' => 'Alles, was ein Redakteur tut, und verwaltet die Website und die Personen darauf.',
        'can' => [
            'editor' => 'Alles, was ein Redakteur darf',
            'delete' => 'Seiten, Bilder und Dateien löschen',
            'site' => 'Menüs, Weiterleitungen und Einstellungen der Website ändern',
            'people' => 'Personen zur Website hinzufügen und ihnen eine Rolle geben',
            'restrictions' => 'Festlegen, wer geschützte Seiten sehen darf',
            'figures' => 'Sitemap und Zahlen der Website ansehen',
        ],
        'cannot' => [
            'other_sites' => 'Auf einer anderen Website etwas ändern',
            'shared' => 'Blueprints, Layouts, Themes oder Erweiterungen ändern',
        ],
    ],
    'can_heading' => 'Das geht',
    'cannot_heading' => 'Das geht nicht',
    'custom_hint' => 'Jede Website hat diese Rolle, und was sie darf, steht fest. Für andere Berechtigungen erstellen Sie eine eigene Rolle.',
    'action' => [
        'label' => 'Rolle vergeben',
        'heading' => ':name eine Rolle geben',
        'description' => 'Wählen Sie eine Rolle und die Website, für die sie gilt. Vorhandene Rollen bleiben der Person erhalten.',
        'role' => 'Rolle',
        'site' => 'Website',
        'see_all' => 'Was jede Rolle darf',
        'given' => 'Rolle vergeben',
        'refused' => 'Die Rolle wurde nicht vergeben',
    ],
];
