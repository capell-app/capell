<?php

declare(strict_types=1);

return [
    'error_pages' => [
        'description' => 'Prüfen, warum eine statische Fehlerseite ausgeliefert wird oder nicht, und woher ihr Text kommt.',

        'field' => 'Feld',
        'value' => 'Wert',

        'request_url' => 'Angefragte URL',
        'scheme' => 'Schema',
        'host' => 'Host',
        'path' => 'Pfad',
        'status' => 'Status',
        'store_bound' => 'StaticErrorPageStore gebunden',
        'manifest_path' => 'Pfad des Manifests',
        'manifest_exists' => 'Manifest vorhanden',
        'entries_considered' => 'Geprüfte Einträge des Manifests',
        'resolved' => 'Statische Seite gefunden',
        'reason' => 'Grund',
        'resolved_file' => 'Gefundene Datei',
        'resolved_file_exists' => 'Gefundene Datei vorhanden',

        'candidates_heading' => 'Einträge des Manifests',
        'candidate_index' => '#',
        'candidate_entry' => 'Eintrag (Schema/Domain/Status/Pfad)',
        'candidate_outcome' => 'Ergebnis',
        'candidate_expected' => 'Erwartet',
        'candidate_actual' => 'Tatsächlich',
        'candidate_selected' => 'gewählt',
        'candidate_matched' => 'passt',
        'no_candidates' => 'Das Manifest enthält keine Einträge.',

        'copy_heading' => 'Reihenfolge der Texte (:status auf :host)',
        'copy_order' => '#',
        'copy_source' => 'Quelle',
        'copy_present' => 'Vorhanden',
        'copy_value' => 'Wert',
        'copy_outcome' => 'Ergebnis',
        'copy_won' => 'GILT',
        'copy_field_heading' => 'Textfeld: :field',
        'copy_winner' => 'Gültig für :field',
        'copy_not_consulted' => 'wird bei der Ausgabe nicht gelesen',

        'fallback_manifest_path' => 'Pfad des Ersatz-Manifests',
        'fallback_manifest_exists' => 'Ersatz-Manifest vorhanden',
        'fallback_manifest_written_at' => 'Ersatz-Manifest zuletzt geschrieben',
        'view_path' => 'Ansicht der Fehlerseite',

        'regeneration_warning' => 'Eine öffentliche 404-Seite erzeugt die Fehlerseiten neu, bevor sie erscheint. Die Ersatzwerte oben können sich deshalb ändern, während Sie sie lesen.',

        'yes' => 'ja',
        'no' => 'nein',
        'none' => 'keine',
        'never' => 'nie',
        'unknown' => 'unbekannt',
    ],
];
