<?php

declare(strict_types=1);

return [
    'heading' => 'Langsame Seiten',
    'description' => 'Langsamer als :visitor s für Besucher oder :admin s in der Verwaltung, in den letzten 7 Tagen. Kopien, die Cloudflare oder gespeicherte Dateien ausliefern, werden nicht gezählt.',
    'found' => ':count Seite war in den letzten 7 Tagen langsam. Die langsamste: :page, :seconds s.|:count Seiten waren in den letzten 7 Tagen langsam. Die langsamste: :page, :seconds s.',
    'found_remediation' => 'Die Liste unten sagt, was jede Seite wahrscheinlich langsam macht und was zu tun ist.',
    'show' => 'Langsame Seiten ansehen',
    'more' => 'Angezeigt werden die :shown langsamsten von :count.',
    'mark_fixed' => 'Als behoben markieren',
    'mark_fixed_label' => 'Als behoben markieren: :page ausblenden, bis die Seite wieder langsam ist',
    'marked_fixed' => ':page ist ausgeblendet, bis die Seite wieder langsam ist.',
    'for_developers' => 'Details für Entwickler',
    'summary' => ':usual s, einmal|Meist :usual s, höchstens :worst s, :count-mal',
    'list_of' => 'Die Liste: :many',
    'create_of' => 'Hinzufügen: :one',
    'edit_of' => 'Bearbeiten: :one',
    'update_of' => 'Speichern oder eine andere Aktion auf „:page“',
    'component' => 'Ein Teil einer Seite, der sich selbst aktualisiert (:name)',
    'not_found' => 'Adressen, die es nicht gibt',
    'without_page' => 'Antworten ohne Seite, zum Beispiel Weiterleitungen an eine andere Adresse',
    // Warum die Seite langsam ist und was zu tun ist, in einer Zeile.
    'reasons' => [
        'repeated_query' => 'Dieselbe Datenbankabfrage läuft :repeats-mal. Bitten Sie Ihren Entwickler, sie nur einmal auszuführen.',
        'database' => 'Die meiste Zeit braucht die Datenbank. Bitten Sie Ihren Entwickler, nach einem fehlenden Index zu suchen.',
        'many_queries' => 'Die Seite braucht :queries Datenbankabfragen. Bitten Sie Ihren Entwickler, sie mit weniger Abfragen zu laden.',
        'building' => 'Das Zusammenstellen der Seite braucht die Zeit. Fragen Sie Ihren Entwickler, ob sie auf einen anderen Dienst wartet.',
        'sets_cookie' => 'Die Seite setzt ein Cookie, deshalb kann keine Kopie gespeichert werden. Fragen Sie Ihren Entwickler, ob sie das Cookie braucht.',
        'marked_private' => 'Die Seite ist als privat gekennzeichnet, deshalb kann keine Kopie gespeichert werden. Fragen Sie Ihren Entwickler, ob das sein muss.',
    ],
    'not_stored' => [
        'sets_cookie' => 'Die Antwort setzt ein Cookie, deshalb wird die Seite bei jedem Besuch neu erstellt.',
        'marked_private' => 'Die Seite ist als privat gekennzeichnet, deshalb wird sie bei jedem Besuch neu erstellt.',
        'signed_in' => 'Beim letzten langsamen Besuch war jemand angemeldet.',
        'question' => 'Beim letzten langsamen Besuch enthielt die Adresse eine Suche, einen Filter oder eine Seitenzahl.',
    ],
    'details' => [
        'route' => 'Name',
        'address' => 'Adresse',
        'database' => 'Datenbank',
        'database_share' => ':database s von :usual s, :queries Datenbankabfragen',
        'repeated' => 'Häufigste Abfrage',
        'memory' => 'Speicher, höchstens',
        'not_stored' => 'Warum keine gespeicherte Kopie geantwortet hat',
    ],
    'mail' => [
        'subject' => ':count langsame Seite auf :site|:count langsame Seiten auf :site',
        'intro' => 'Diese Seite ist in den letzten 7 Tagen langsam geworden oder langsamer als zuvor:|Diese Seiten sind in den letzten 7 Tagen langsam geworden oder langsamer als zuvor:',
        'more' => ':count weitere finden Sie im Website-Zustand.|:count weitere finden Sie im Website-Zustand.',
        'button' => 'Website-Zustand öffnen',
        'footer' => 'Sie erhalten diese Nachricht höchstens einmal pro Woche. Sie können sie im Menü unter Ihrem Namen bei „Benachrichtigungen“ ausschalten.',
    ],
];
