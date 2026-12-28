<?php

declare(strict_types=1);

return [
    'static_page_response_failed' => ':url: HTTP :status erhalten; erwartet wurde eine erfolgreiche HTML-Antwort.',
    'static_page_url_unmatched' => ':url: Zu dieser Adresse gibt es keine veröffentlichte Seite, die exportiert werden kann.',
    'static_generation_incomplete' => "Der statische Export ist fehlgeschlagen. Es wurde kein neues Manifest veröffentlicht. Beheben Sie diese Seiten und versuchen Sie es noch einmal:\n:failures",
    'static_artifact_write_failed' => 'Die statische Datei [:path] konnte nicht veröffentlicht werden. Prüfen Sie die Rechte des Ordners und den freien Speicherplatz und versuchen Sie es dann noch einmal.',
    'static_livewire_version_changed' => 'Erzeugen Sie die statischen Exporte für diese Livewire-Version neu: Führen Sie im aktuellen Release php artisan capell:generate-html ohne Website- oder URL-Filter aus und ersetzen Sie dann jeden anderswo gehosteten Export, bevor Sie veröffentlichen.',
    'frontend_migration_publish_failed' => 'Die Migrationen des Frontends konnten nicht veröffentlicht werden.',
    'frontend_schema_migrations_failed' => 'Die Schema-Migrationen des Frontends sind fehlgeschlagen.',
    'frontend_settings_migrations_failed' => 'Die Einstellungs-Migrationen des Frontends sind fehlgeschlagen.',
    'of' => '– insgesamt',
    'pagination_info' => 'Ergebnisse :from bis :to von :total',
    'past_last_page' => 'Diese Liste hat keine Seite :page, bitte beginnen Sie wieder auf :link.',
    'first_page_link' => 'der ersten Seite',
    'result_found' => 'Ergebnis',
    'results_found' => 'Ergebnisse',
    'result_range' => ':from bis :to',
    'showing' => 'Angezeigt:',
    'consent_frame_waiting' => 'Dieser eingebettete Inhalt lädt, sobald Sie die nötigen Cookies erlauben.',
    'consent_frame_manage' => 'Cookies auswählen',
    'livewire_stale_snapshot_reload' => "Diese Seite konnte nicht aktualisiert werden, vielleicht weil sie veraltet ist.\nMöchten Sie sie neu laden?",
];
