<?php

declare(strict_types=1);

return [
    'send' => [
        'label' => 'Bestätigungslink senden',
        'heading' => 'Einen Bestätigungslink senden?',
        'description' => 'Wir senden an :email einen Link, der diese Adresse bestätigt. Er funktioniert einmal und läuft nach :minutes Minuten ab. Frühere Links funktionieren dann nicht mehr.',
        'submit' => 'Link senden',
        'sent' => 'Bestätigungslink gesendet',
        'failed' => 'Die E-Mail konnte nicht gesendet werden. Prüfen Sie die E-Mail-Einstellungen und versuchen Sie es noch einmal.',
        'wait' => '{1} Zu viele Bestätigungslinks in kurzer Zeit. Versuchen Sie es in :count Minute noch einmal.|[2,*] Zu viele Bestätigungslinks in kurzer Zeit. Versuchen Sie es in :count Minuten noch einmal.',
        'logged' => 'Bestätigungslink gesendet',
    ],
    'mail' => [
        'subject' => 'Bestätigen Sie Ihre E-Mail-Adresse für :site',
        'intro' => 'Diese Adresse wurde für ein Konto bei :site angegeben. Bestätigen Sie mit der Schaltfläche unten, dass sie Ihnen gehört.',
        'action' => 'Diese Adresse bestätigen',
        'expiry' => 'Dieser Link funktioniert einmal und läuft nach :minutes Minuten ab. Wenn Sie einen neuen Link anfordern, funktioniert dieser nicht mehr.',
        'ignore' => 'Wenn Sie dort kein Konto haben, können Sie diese E-Mail ignorieren.',
    ],
    'page' => [
        'title' => 'E-Mail-Adresse bestätigen',
        'submit' => 'Diese Adresse bestätigen',
        'back' => 'Zum Adminbereich',
        'ready' => [
            'heading' => 'E-Mail-Adresse bestätigen',
            'body' => 'Bestätigen Sie mit der Schaltfläche, dass diese Adresse Ihnen gehört. Sie werden dadurch nicht angemeldet.',
        ],
        'done' => [
            'heading' => 'Ihre E-Mail-Adresse ist bestätigt',
            'body' => 'Hier ist nichts weiter zu tun.',
        ],
        'invalid' => [
            'heading' => 'Dieser Bestätigungslink funktioniert nicht mehr',
            'body' => 'Vielleicht wurde er schon benutzt, durch einen neueren ersetzt oder ist älter als :minutes Minuten, oder die Adresse wurde inzwischen geändert. Fordern Sie auf der Seite „Benutzer“ einen neuen Link an.',
        ],
    ],
];
