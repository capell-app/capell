<?php

declare(strict_types=1);

return [
    'action' => 'Feldregeln',
    'heading' => 'Regeln für eine Eigenschaft festlegen',
    'description' => 'Regeln bestimmen, welche Werte Redakteure, Importe und verbundene Werkzeuge speichern können. Sie gelten für jeden Seitentyp, der diesen Eigenschaftensatz verwendet.',
    'submit' => 'Regeln speichern',
    'saved' => 'Regeln gespeichert. Neue und geänderte Werte müssen sie jetzt einhalten.',
    'property' => 'Eigenschaft',
    'property_help' => 'Nur Eigenschaften aus Sätzen, die Sie hier verwalten, werden aufgelistet. Von einem Paket installierte Sätze verwaltet dieses Paket.',
    'min_help' => 'Leer lassen für keine Untergrenze.',
    'max_help' => 'Leer lassen für keine Obergrenze.',
    'length_help' => 'Gezählt in Zeichen, einschließlich Leerzeichen.',
    'pattern_help' => 'Ein regulärer Ausdruck, dem der ganze Wert entsprechen muss. Zum Beispiel akzeptiert [A-Z]{3}-[0-9]{4} den Wert ABC-1234.',
    'unique_help' => 'Verhindert, dass zwei Seiten derselben Website denselben Wert verwenden.',
    'allowed_blueprints_help' => 'Redakteure können nur auf Seiten dieser Typen verlinken. Leer lassen, um jede Seite der Website zu erlauben.',
    'allowed_taxonomies_help' => 'Redakteure können nur Begriffe aus diesen Taxonomien wählen. Leer lassen, um jeden Begriff der Website zu erlauben.',
    'allowed_mime_types_help' => 'Zum Beispiel image/png oder image/* für beliebige Bilder. Leer lassen, um jeden Dateityp zu erlauben.',
    'dimensions_help' => 'In Pixeln. Solange eine Größenregel gilt, werden Bilder unbekannter Größe abgelehnt.',
    'untouched_breach_title' => 'Gespeichert, aber :field verletzt eine Feldregel',
    'untouched_breach_body' => ':reason Dieser Wert wurde gespeichert, bevor es die Regel gab, daher wurden Ihre Änderungen übernommen. Korrigieren Sie ihn, wenn Sie können; bei der nächsten Bearbeitung muss er die Regel einhalten.',
];
