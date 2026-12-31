<?php

declare(strict_types=1);

return [
    'alignment' => [
        'bottom' => 'Unten (volle Breite)',
        'left' => 'Links (ein Drittel)',
        'right' => 'Rechts (ein Drittel)',
        'top' => 'Oben (volle Breite)',
    ],
    'image_source' => [
        'curator_media' => 'Curator-Medien',
        'media' => 'Medienbibliothek',
        'spatie_media' => 'Filament-Medien',
        'upload' => 'Hochladen',
        'url' => 'URL',
    ],
    'image_source_preset' => [
        'all' => 'URL, Upload oder Medienbibliothek',
        'media_only' => 'Nur Medienbibliothek',
        'upload_media' => 'Upload oder Medienbibliothek',
        'upload_only' => 'Nur Upload',
        'url_media' => 'URL oder Medienbibliothek',
        'url_only' => 'Nur URL',
    ],
    'upload_refused' => [
        'active_svg' => '„:file“ wurde nicht gespeichert: Die Datei enthält ein Skript, eingebettetes HTML, Bearbeitungsdaten oder einen anderen aktiven Teil, oder eine Schrift oder ein Bild, das nicht in der Datei liegt, oder sie ist größer als 5 MB. Exportieren Sie sie als einfaches SVG ohne Bearbeitungsdaten und laden Sie dieses hoch.',
        'not_a_photo' => '„:file“ wurde nicht hochgeladen: Die Datei ist beschädigt oder kein Foto. Öffnen Sie sie auf Ihrem Computer, speichern Sie sie erneut als JPG oder PNG und laden Sie diese Datei hoch.',
        'type' => '„:file“ wurde nicht gespeichert, weil dieser Dateityp nicht hochgeladen werden kann. Laden Sie einen dieser Typen hoch: :types.',
    ],
];
