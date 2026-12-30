<?php

declare(strict_types=1);

return [
    'action' => [
        'label' => 'Person einladen',
        'heading' => 'Jemanden in die Verwaltung einladen',
        'description' => 'Wir senden der Person per E-Mail einen Link, über den sie ihr eigenes Passwort wählt. Sie müssen nie eines festlegen oder weitergeben.',
        'submit' => 'Einladung senden',
        'sent_title' => 'Einladung gesendet',
        'sent_body' => 'Wir haben :email einen Link zum Festlegen des Passworts gesendet. Der Link funktioniert einmal und läuft in :days Tagen ab.',
    ],
    'resend' => [
        'label' => 'Einladung erneut senden',
        'heading' => 'Einladung erneut senden',
        'description' => 'Wir senden :email einen neuen Einladungslink. Der frühere Link funktioniert dann nicht mehr.',
        'submit' => 'Link senden',
        'sent_title' => 'Link gesendet',
    ],
    'form' => [
        'name' => 'Name',
        'email' => 'E-Mail-Adresse',
        'email_help' => 'Dorthin geht die Einladung, und damit meldet sich die Person an.',
        'preset' => 'Was diese Person tun darf',
        'see_what_they_can_do' => 'Ansehen, was die Person tun darf',
        'sites' => 'Websites, an denen die Person arbeiten darf',
        'sites_help' => 'Leer lassen für alle Websites, die Sie jetzt haben. Später angelegte Websites sind nicht enthalten.',
        'sites_placeholder' => 'Alle aktuellen Websites',
        'own_sites_help' => 'Sie können die Websites wählen, die Sie betreuen.',
        'own_sites_placeholder' => 'Websites wählen',
    ],
    'validation' => [
        'email_taken' => 'Diese E-Mail-Adresse wird bereits verwendet. Wurde die Einladung noch nicht angenommen, nutzen Sie „Einladung erneut senden“ in der Zeile der Person. Kann sie keine Website mehr öffnen, nutzen Sie dort „Zugriff auf Websites geben“.',
        'email_unavailable' => 'Sie können diese Adresse nicht einladen. Bitten Sie jemanden, der alle Websites betreut, diese Person hinzuzufügen.',
    ],
    'mail' => [
        'subject' => 'Sie wurden eingeladen, :site zu bearbeiten',
        'greeting' => 'Hallo,',
        'intro' => ':inviter hat Sie eingeladen, :site mit zu betreuen. Ihre Rolle ist :role.',
        'intro_without_role' => ':inviter hat Ihnen einen Link gesendet, über den Sie Ihr Passwort für :site wählen.',
        'action' => 'Passwort wählen',
        'expiry' => 'Dieser Link funktioniert einmal und läuft in :days Tagen ab. Ist er abgelaufen, bitten Sie die Person, die Sie eingeladen hat, um einen neuen.',
        'ignore' => 'Wenn Sie diese E-Mail nicht erwartet haben, können Sie sie ignorieren.',
    ],
    'accept' => [
        'title' => 'Einladung annehmen',
        'heading' => 'Passwort wählen',
        'subheading' => 'Sie melden sich als :email an.',
        'password' => 'Passwort',
        'password_help' => 'Wählen Sie ein Passwort, das Sie auf keiner anderen Website verwenden.',
        'password_confirmation' => 'Passwort wiederholen',
        'submit' => 'Passwort speichern und anmelden',
        'invalid_heading' => 'Dieser Einladungslink funktioniert nicht mehr',
        'invalid_title' => 'Dieser Einladungslink konnte nicht verwendet werden',
        'invalid_body' => 'Vielleicht wurde er bereits verwendet oder ist älter als :days Tage. Bitten Sie die Person, die Sie eingeladen hat, um eine neue Einladung.',
        'expired_heading' => 'Diese Einladung ist abgelaufen',
        'expired_body' => 'Eine Einladung gilt :days Tage. Bitten Sie die in der Einladungs-E-Mail genannte Person, Ihnen eine neue zu senden.',
        'saved_no_access_title' => 'Ihr Passwort ist gespeichert',
        'saved_no_access_body' => 'Ihr Konto kann die Verwaltung noch nicht öffnen. Bitten Sie die Person, die Sie eingeladen hat, Ihre Rechte zu prüfen.',
        'throttled' => 'Zu viele Versuche. Versuchen Sie es in :seconds Sekunden erneut.',
    ],
];
