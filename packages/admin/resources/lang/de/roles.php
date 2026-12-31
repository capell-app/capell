<?php

declare(strict_types=1);

return [
    'super_admin' => [
        'label' => 'Super-Admin',
        'description' => 'Vollzugriff auf alle Websites, Einstellungen und Benutzer sowie auf Abrechnung und Lizenz.',
    ],
    'panel_user' => [
        'label' => 'Anmeldung zur Verwaltung',
        'description' => 'Die Person kann sich in der Verwaltung anmelden. Allein gibt dies keinen Zugriff auf Inhalte.',
    ],
    'workspace_editor' => [
        'label' => 'Redakteur im Arbeitsbereich',
        'description' => 'Reicht Arbeitsbereiche zur Prüfung ein. Vergeben Sie auch die Rolle Redakteur, damit die Person Seiten bearbeiten kann.',
    ],
    'workspace_reviewer' => [
        'label' => 'Prüfer im Arbeitsbereich',
        'description' => 'Gibt Arbeitsbereiche, die auf Prüfung warten, frei oder lehnt sie ab.',
    ],
    'workspace_release_manager' => [
        'label' => 'Veröffentlichungsmanager für Arbeitsbereiche',
        'description' => 'Gibt Arbeitsbereiche frei und veröffentlicht sie auf der Website.',
    ],
    'page_contributor' => [
        'label' => 'Seitenmitarbeiter',
        'description' => 'Bearbeitet Seiten und reicht sie zur Prüfung ein. Kann nicht veröffentlichen.',
    ],
    'page_reviewer' => [
        'label' => 'Seitenprüfer',
        'description' => 'Bearbeitet Seiten, veröffentlicht sie und gibt Seitenprüfungen frei.',
    ],
];
