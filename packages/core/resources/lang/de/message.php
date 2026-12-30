<?php

declare(strict_types=1);

return [
    'formatted_heading_too_long' => 'Die formatierte Überschrift ist mit ihren Tags länger als :max Zeichen. Kürzen Sie sie.',
    'captions_too_large' => 'Diese Untertiteldatei ist größer als 1 MB. Untertitel sind reiner Text. Prüfen Sie, ob Sie die richtige Datei gewählt haben.',
    'captions_unreadable' => 'In dieser Datei wurden keine Untertitel gefunden. Wählen Sie eine .vtt- oder .srt-Datei mit Zeiten und Text.',
    'captions_unsafe' => 'Zeile :line dieser Datei enthält Code, deshalb wurde sie nicht gespeichert. Entfernen Sie den Code oder exportieren Sie die Untertitel noch einmal.',
    'video_picture_refused' => 'Dieses Bild können wir nicht verwenden. Wählen Sie ein JPG, PNG oder WebP mit höchstens 5 MB.',
    'media_change_needs_review' => 'Diese Datei ist auf einer Seite oder an einer anderen Stelle der Website, die Besucher sehen. Deshalb muss die Änderung geprüft werden. Fragen Sie jemanden, der dort veröffentlichen darf.',
    'stored_people_label' => 'Gespeichertes zu Personen unter dem Namen finden, den Ihre Anwendung verwendet',
    'stored_people_renamed' => 'Capell hat Personen in einigen eigenen Tabellen als „User“ gespeichert, während ein früheres Release installiert war. Sie sind jetzt als „:name“ gespeichert: :columns.',
    'stored_people_would_rename' => 'Capell hat Personen in einigen eigenen Tabellen als „User“ gespeichert, während ein früheres Release installiert war. Das Upgrade speichert sie als „:name“: :columns.',
    'stored_people_merged' => 'Einige davon gab es doppelt, unter beiden Namen: :columns. Die ältere Zeile blieb mit ihrem Inhalt erhalten, alles, was zur neueren gehörte, gehört jetzt zu ihr, und die neuere Zeile wurde entfernt. Eine Sperre oder Abmeldung in einer der beiden Zeilen gilt weiter.',
    'stored_people_would_merge' => 'Einige davon gibt es doppelt, unter beiden Namen: :columns. Die ältere Zeile bleibt mit ihrem Inhalt erhalten, alles, was zur neueren gehört, geht auf sie über, und die neuere Zeile wird entfernt. Eine Sperre oder Abmeldung in einer der beiden Zeilen gilt weiter.',
    'stored_people_none' => 'Capell findet alles, was es zu Personen gespeichert hat.',
    'site_has_retained_records' => 'Diese Website kann nicht endgültig gelöscht werden, weil sie Einträge enthält, die aufbewahrt werden müssen: :records. Gib sie frei oder verschiebe sie zuerst auf eine andere Website.',
    'page_tree_busy' => 'Jemand anderes fügt gerade etwas hinzu, verschiebt oder löscht etwas. Deshalb wurde dies nicht gespeichert. Warten Sie einige Sekunden und versuchen Sie es dann noch einmal.',
    'restore_cancelled' => 'Etwas, das dazugehört, lässt sich nicht mehr wiederherstellen oder wurde inzwischen geändert. Laden Sie die Liste neu und versuchen Sie es noch einmal. Bleibt es dabei, fragen Sie einen Administrator.',
    'restore_address_taken' => 'Eine andere Seite verwendet diese Adresse jetzt: :addresses. Ändern Sie die Adresse dieser Seite und stellen Sie dann die gelöschte wieder her.',
    'page_address_taken' => 'Eine andere Seite derselben Website und Sprache verwendet die Adresse :address. Ändern Sie eine der beiden Adressen und versuchen Sie es dann noch einmal.',
];
