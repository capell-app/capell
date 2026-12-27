<?php

declare(strict_types=1);

return [
    'group' => 'Fragen',
    'small_words' => 'wie was wo wann warum wieso kann können könnte soll muss ich wir man mein meine meinen meiner unser unsere ein eine einen einer eines der die das den dem des dies diese dieser ist sind sich zu zum zur in im an am auf von vom für mit und oder etwas jemand jemanden jemandem',
    'pages' => [
        'add_page' => [
            'question' => 'Wie füge ich eine Seite hinzu?',
            'answer' => 'Wählen Sie bei den Seiten „:new_page“, geben Sie ihr einen Titel und legen Sie den Seitentyp fest. Sie bleibt ein Entwurf, bis Sie sie veröffentlichen.',
            'words' => 'hinzufügen anlegen erstellen neu neue machen schreiben seiten',
        ],
        'find_page' => [
            'question' => 'Wie finde ich eine Seite?',
            'answer' => 'Geben Sie einen Teil des Titels in dieses Suchfeld ein. In der Seitenliste können Sie außerdem filtern, zum Beispiel nach Entwürfen.',
            'words' => 'finden suchen suche filtern liste weg verschwunden seiten',
        ],
        'move_page' => [
            'question' => 'Wie verschiebe ich eine Seite unter eine andere Seite?',
            'answer' => 'Öffnen Sie die Seite, ändern Sie „:parent_page“ und speichern Sie. Die Adresse passt sich an, und die alte Adresse leitet zur neuen weiter, sofern automatische Weiterleitungen nicht ausgeschaltet sind.',
            'words' => 'verschieben übergeordnete unterseite unterordnen ordnen sortieren reihenfolge seiten',
        ],
        'remove_page' => [
            'question' => 'Wie entferne ich eine Seite?',
            'answer' => 'Öffnen Sie die Seite, dann „:more“ und „:delete“. Besucher können sie nicht mehr öffnen. Zum Zurückholen filtern Sie die Seitenliste nach gelöschten Einträgen.',
            'words' => 'entfernen löschen lösche papierkorb weg ausblenden seiten',
        ],
        'change_content' => [
            'question' => 'Wie ändere ich, was Besucher sehen?',
            'answer' => 'Öffnen Sie die Seite, ändern Sie Texte oder Bilder und wählen Sie „:publish“. Erst danach sehen Besucher Ihre Änderungen.',
            'words' => 'ändern bearbeiten bearbeite aktualisieren text texte inhalt inhalte bild bilder seite website startseite kunden',
        ],
        'publish' => [
            'question' => 'Wie veröffentliche ich meine Änderungen?',
            'answer' => 'Öffnen Sie die Seite und wählen Sie „:publish“. Soll ein Entwurf erst später online gehen, öffnen Sie den Pfeil neben „:publish“, wählen Sie „:schedule“ und legen Sie Datum und Uhrzeit fest.',
            'words' => 'veröffentlichen online live freigeben speichern planen später datum uhrzeit entwurf seite sichtbar',
        ],
        'change_address' => [
            'question' => 'Wie ändere ich die Webadresse einer Seite?',
            'answer' => 'Öffnen Sie die Seite und wählen Sie „:edit“ neben der Adresse unter dem Titel. Die alte Adresse leitet dann zur neuen weiter, sofern automatische Weiterleitungen nicht ausgeschaltet sind.',
            'words' => 'ändern url link slug umbenennen bearbeiten weiterleitung',
        ],
        'restore_version' => [
            'question' => 'Wie hole ich eine frühere Version einer Seite zurück?',
            'answer' => 'Öffnen Sie die Seite, wählen Sie im Bereich „:publish_panel“ den Eintrag „:history“ und dann „:restore“ neben der gewünschten Version. Der jetzige Stand bleibt ebenfalls in der Liste.',
            'words' => 'zurückholen rückgängig alte ältere vorherige revision revisionen verlauf wiederherstellen fehler änderungen',
        ],
    ],
    'media' => [
        'upload' => [
            'question' => 'Wie füge ich ein Bild oder eine Datei hinzu?',
            'answer' => 'Wählen Sie bei den Medien „:upload_files“ und dann Ihre Dateien, oder ziehen Sie sie einfach auf diesen Bildschirm.',
            'words' => 'hinzufügen hochladen neu neues foto fotos bilder dateien video pdf dokument logo',
        ],
        'describe_image' => [
            'question' => 'Wie beschreibe ich ein Bild für Menschen, die es nicht sehen können?',
            'answer' => 'Öffnen Sie das Bild bei den Medien und schreiben Sie unter „:alt_text“, was es zeigt. Trägt es nichts zur Seite bei, öffnen Sie „:more“ und schalten Sie „:decorative“ ein.',
            'words' => 'beschreiben alt text alternativtext beschreibung barrierefrei barrierefreiheit blind screenreader foto',
        ],
        'find_usage' => [
            'question' => 'Wie sehe ich, wo eine Datei verwendet wird?',
            'answer' => 'Öffnen Sie die Datei bei den Medien. „:used_on“ zeigt die Seiten und anderen Stellen, die sie verwenden.',
            'words' => 'sehen verwendung benutzt genutzt bild foto welche seite seiten finden unbenutzt',
        ],
        'delete_used_file' => [
            'question' => 'Kann ich eine Datei löschen, die Seiten verwenden?',
            'answer' => 'Nein, eine verwendete Datei bleibt erhalten. Nehmen Sie sie zuerst von diesen Seiten, wählen Sie sie dann bei den Medien aus und klicken Sie auf „:delete_unused“.',
            'words' => 'lösche entfernen entferne papierkorb bild bilder foto fotos dateien verwendete unbenutzte medien',
        ],
    ],
    'users' => [
        'invite' => [
            'question' => 'Wie gebe ich jemandem Zugriff?',
            'answer' => 'Wählen Sie bei den Benutzern „:invite“, geben Sie Name und E-Mail-Adresse ein und legen Sie fest, was die Person tun darf. Sie erhält per E-Mail einen Link, um ihr Passwort selbst zu wählen.',
            'words' => 'geben einladen lade hinzufügen neu neuen benutzer nutzer person team mitarbeiter kollegen konto zugang anmelden',
        ],
        'invitation_missing' => [
            'question' => 'Die Einladung ist nicht angekommen. Was nun?',
            'answer' => 'Bitten Sie die Person, im Spam-Ordner nachzusehen. Ist sie dort nicht, öffnen Sie bei den Benutzern das Menü neben dem Namen und wählen Sie „:resend“. Der frühere Link funktioniert dann nicht mehr.',
            'words' => 'einladen eingeladen e-mail email mail erneut nochmal senden schicken abgelaufen link erhalten bekommen fehlt',
        ],
        'change_role' => [
            'question' => 'Wie ändere ich, was jemand tun darf?',
            'answer' => 'Wählen Sie bei den Benutzern neben der Person „:edit_user“ und ändern Sie ihre Rolle.',
            'words' => 'ändern rolle rollen recht rechte berechtigung berechtigungen zugriff erlauben benutzer nutzer person',
        ],
        'remove_access' => [
            'question' => 'Wie verhindere ich, dass sich jemand anmeldet?',
            'answer' => 'Markieren Sie die Person in der Benutzerliste und wählen Sie „:delete_selected“. Sie kann sich nicht mehr anmelden, und die von ihr geänderten Seiten bleiben, wie sie sind.',
            'words' => 'verhindern entfernen entziehen löschen lösche sperren sperre benutzer nutzer person konto zugriff zugang anmelden anmeldung mitarbeiter',
        ],
    ],
    'settings' => [
        'what_changes' => [
            'question' => 'Was kann ich in den Einstellungen ändern?',
            'answer' => 'Wie der Admin-Bereich arbeitet, welche Bilder Seiten verwenden dürfen und was Dashboard und Berichte zeigen. Name, Adresse und Sprachen einer Website finden Sie bei den Websites.',
            'words' => 'einstellung optionen konfigurieren einrichten name e-mail sprache',
        ],
        'visitor_impact' => [
            'question' => 'Wirkt sich eine geänderte Einstellung auf Besucher aus?',
            'answer' => 'Einige Einstellungen ändern sofort, was Besucher sehen. Lesen Sie den Hinweis unter einer Einstellung, bevor Sie speichern.',
            'words' => 'einstellungen ändern änderung auswirkung live website sicher sehen kunden optionen',
        ],
        'undo_change' => [
            'question' => 'Wie mache ich eine geänderte Einstellung rückgängig?',
            'answer' => 'Tragen Sie den alten Wert wieder ein und speichern Sie. Notieren Sie sich einen Wert, bevor Sie etwas Wichtiges ändern.',
            'words' => 'einstellungen machen änderung zurücksetzen wiederherstellen zurück fehler alte vorherige optionen',
        ],
        'hidden_settings' => [
            'question' => 'Warum sehe ich manche Einstellungen nicht?',
            'answer' => 'Ihre Rolle bestimmt, welche Einstellungen Sie ändern können. Fragen Sie die Person, die Ihre Website betreut, wenn Ihnen eine fehlt.',
            'words' => 'einstellung einige sehen fehlt fehlen versteckt ausgeblendet finden berechtigung zugriff weg optionen',
        ],
    ],
];
