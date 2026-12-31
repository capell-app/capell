<?php

declare(strict_types=1);

return [
    'login_page' => [
        'link' => 'Lieber einen Anmeldelink per E-Mail senden',
        'local_hint' => 'Passwort für diese lokale Website vergessen? Geben Sie einen neuen Anmeldelink aus:',
    ],
    'request' => [
        'title' => 'Anmeldelink anfordern',
        'heading' => 'Mit einem Link anmelden',
        'subheading' => 'Geben Sie die E-Mail-Adresse ein, die Sie für die Verwaltung nutzen. Wir senden Ihnen einen Link, mit dem Sie sich ohne Passwort anmelden.',
        'email' => 'E-Mail-Adresse',
        'submit' => 'Link per E-Mail senden',
        'back_to_login' => 'Stattdessen mit Passwort anmelden',
        'sent_title' => 'Prüfen Sie Ihre E-Mails',
        'sent_body' => 'Gehört diese Adresse zu jemandem, der die Verwaltung nutzen darf, haben wir einen Anmeldelink dorthin gesendet. Er funktioniert einmal und läuft in :minutes Minuten ab. Mit Zwei-Faktor-Authentifizierung melden Sie sich stattdessen mit Passwort und Code an.',
        'throttled' => 'Zu viele Anfragen über diese Verbindung. Warten Sie :seconds Sekunden und versuchen Sie es dann erneut.',
    ],
    'sign_in' => [
        'title' => 'Mit einem Link anmelden',
        'submit' => 'Anmelden',
        'back_to_login' => 'Zur Anmeldeseite',
        'throttled' => 'Zu viele Versuche. Warten Sie :seconds Sekunden und versuchen Sie es dann erneut.',
        'ready' => [
            'heading' => 'An der Verwaltung anmelden',
            'body' => 'Wählen Sie „Anmelden“, um fortzufahren. Danach funktioniert der Link nicht mehr, sodass niemand sonst ihn nutzen kann.',
        ],
        'invalid' => [
            'heading' => 'Dieser Anmeldelink funktioniert nicht mehr',
            'body' => 'Vielleicht wurde er bereits verwendet, durch einen neueren ersetzt, ist älter als :minutes Minuten, oder das Passwort wurde inzwischen geändert. Fordern Sie einen neuen Link an oder melden Sie sich mit Ihrem Passwort an.',
        ],
        'no_panel_access' => [
            'heading' => 'Dieses Konto kann die Verwaltung nicht nutzen',
            'body' => 'An Ihrem Konto hat sich nichts geändert. Bitten Sie einen Administrator, Ihnen Zugriff zu geben, und fordern Sie dann einen neuen Link an.',
        ],
        'two_factor_enabled' => [
            'heading' => 'Mit Passwort und Code anmelden',
            'body' => 'Ihr Konto nutzt die Zwei-Faktor-Authentifizierung, deshalb reicht ein Link zur Anmeldung nicht aus. Melden Sie sich mit Ihrem Passwort und dem Code aus Ihrer Authenticator-App an.',
        ],
    ],
    'refusals' => [
        'no_panel_access' => 'Dieses Konto kann die Verwaltung nicht nutzen, deshalb wurde kein Anmeldelink erstellt. Geben Sie zuerst Zugriff auf die Verwaltung.',
        'two_factor_enabled' => 'Dieses Konto nutzt die Zwei-Faktor-Authentifizierung, die ein Anmeldelink umgehen würde. Die Person muss sich mit Passwort und Code anmelden.',
    ],
    'mail' => [
        'subject' => 'Ihr Anmeldelink für :site',
        'intro' => 'Jemand möchte sich mit dieser E-Mail-Adresse an der Verwaltung von :site anmelden. Über die Schaltfläche unten melden Sie sich ohne Passwort an.',
        'sent_by' => ':name hat Ihnen einen Link gesendet, mit dem Sie sich ohne Passwort an der Verwaltung von :site anmelden.',
        'action' => 'Anmelden',
        'expiry' => 'Dieser Link funktioniert einmal und läuft in :minutes Minuten ab. Wenn Sie einen weiteren Link anfordern, wird dieser ungültig.',
        'ignore' => 'Wenn Sie ihn nicht angefordert haben, können Sie diese E-Mail ignorieren: Ohne den Link kann sich niemand anmelden.',
    ],
    'command' => [
        'disabled' => 'Anmeldelinks für die Verwaltung sind ausgeschaltet. Setzen Sie CAPELL_ADMIN_LOGIN_LINKS_ENABLED=true, um diesen Befehl zu verwenden.',
        'own_sign_in' => 'Dieses Panel verwendet die eigene Anmeldung Ihrer Anwendung, daher gibt es keinen Anmeldelink. Fügen Sie Personen in Ihrer Anwendung hinzu oder setzen Sie dort ein Passwort zurück.',
        'invalid_email' => ':email ist keine E-Mail-Adresse.',
        'not_found' => 'Niemand verwendet :email. Prüfen Sie die Adresse oder ergänzen Sie --create, um sie als Administrator mit vollem Zugriff hinzuzufügen.',
        'confirm_create' => 'Niemand verwendet :email. Als Administrator mit vollem Zugriff anlegen?',
        'not_created' => 'Es wurde nichts angelegt.',
        'create_failed' => ':email konnte keinen Zugriff auf die Verwaltung erhalten, deshalb wurde das Konto nicht behalten.',
        'user_created' => ':email wurde als Administrator angelegt.',
        'cannot_create' => 'Noch niemand verwendet :email, und dieser Anmeldeanbieter kann keine Personen hinzufügen. Fügen Sie die Person zuerst hinzu und führen Sie den Befehl dann erneut aus.',
        'created' => 'Anmeldelink für :email. Er funktioniert einmal und läuft in :minutes Minuten ab. Behandeln Sie ihn wie ein Passwort.',
    ],
];
