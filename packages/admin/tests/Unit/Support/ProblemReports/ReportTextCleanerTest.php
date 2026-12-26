<?php

declare(strict_types=1);

use Capell\Admin\Support\ProblemReports\ReportTextCleaner;

it('takes private details out of what a person typed and keeps their sentence', function (string $typed, string $expected): void {
    expect(new ReportTextCleaner()->clean($typed, ['Bäckerei Huber', 'Unsere Speisekarte', 'Summer Menu', 'Petra', 'Müller', 'Jane Baker']))->toBe($expected);
})->with([
    'English, a web address' => ['I opened https://www.example-bakery.co.uk/admin/pages/12?token=abc and pressed Save.', 'I opened […] and pressed Save.'],
    'English, an address without https' => ['On example-bakery.co.uk/about the picture is gone', 'On […] the picture is gone'],
    'English, mail and phone' => ['Mail me at jane@example.com or call +44 20 7946 0958', 'Mail me at […] or call […]'],
    'English, password and key' => ['My password is hunter2 and the API key: abc-123', 'My password is […] and the API key: […]'],
    'English, a page and a person' => ['Jane Baker saved the page "Summer Menu" twice', '[…] saved the page "[…]" twice'],
    'English, a street and postcode' => ['Our shop at 12 Baker Street, NW1 6XE is not shown', 'Our shop at […], […] is not shown'],
    'English, a path with a space in it' => ['The log is in /Users/Jane Baker/Sites/shop/storage/logs', 'The log is in […] […]'],
    'a Windows path' => ['It says C:\\Users\\Jane Baker\\Sites\\shop', 'It says […]'],
    'a server address' => ['The server 192.168.10.4 and 2001:db8::ff00:42:8329 answer', 'The server […] and […] answer'],
    'German, a web address' => ['Auf www.bäckerei-huber.de/speisekarte fehlt das Bild', 'Auf […] fehlt das Bild'],
    'German, mail and phone' => ['Schreiben Sie an info@bäckerei-huber.de oder 0821 / 45 67 89', 'Schreiben Sie an […] oder […]'],
    'German, password and key' => ['Das Passwort lautet Sommer2026! und der Lizenzschlüssel: AB12-CD34', 'Das Passwort lautet […] und der Lizenzschlüssel: […]'],
    'German, the site, a page and a person' => ['Petra Müller hat bei Bäckerei Huber die Seite „Unsere Speisekarte“ gespeichert', '[…] […] hat bei […] die Seite „[…]“ gespeichert'],
    'German, a street and town' => ['Die Karte zeigt Maximilianstraße 14, 86150 Augsburg nicht', 'Die Karte zeigt […], […] nicht'],
    'a path of the server' => ['Fehler in /var/www/huber/app/Seite.php beim Speichern', 'Fehler in […] beim Speichern'],
    'English, a password after a colon' => ['My password is: hunter2 and it fails', 'My password is: […] and it fails'],
    'English, a password straight after the word' => ['The password hunter2 does not work', 'The password […] does not work'],
    'English, a password in curly quotes' => ['The password “hunter 2” fails', 'The password […] fails'],
    'English, a licence key of letters' => ['The licence key ABCD-EFGH-IJKL-MNOP is refused', 'The licence key […] is refused'],
    'German, a password after a colon' => ['Das Passwort lautet: Sommer2026! und geht nicht', 'Das Passwort lautet: […] und geht nicht'],
    'German, a password in quotes' => ['Das Passwort „Sommer 2026“ geht nicht', 'Das Passwort […] geht nicht'],
    'a pasted database error' => [
        "I saw SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'Meier GmbH' for key 'customers.name' (Connection: mysql, Database: huber_live, SQL: insert into `customers` (`name`, `note`)\nvalues (Meier GmbH, owes money))\nThen I pressed Save again.",
        "I saw SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry […]\nThen I pressed Save again.",
    ],
    'English, a password after another word' => ['My password is now Rosebud and I cannot sign in', 'My password is […] and I cannot sign in'],
    'English, a password of several words' => ['The password is correct horse battery. The page stays white.', 'The password is […]. The page stays white.'],
    'English, whose password it is' => ['The password for the admin account: Rosebud', 'The password for the admin account: […]'],
    'English, a password on the next line' => ["Password:\nRosebud", "Password:\n[…]"],
    'English, a password after a dash' => ['Password - Rosebud', 'Password - […]'],
    'English, a password in brackets' => ['I typed the password (Rosebud9) twice', 'I typed the password ([…]) twice'],
    'English, a sign-in' => ['Login: jbaker / Rosebud', 'Login: […]'],
    'English, a PIN' => ['PIN 4821 does not work', 'PIN […] does not work'],
    'German, a password after another word' => ['Mein Passwort ist jetzt Sommer und nichts geht', 'Mein Passwort ist […] und nichts geht'],
    'German, whose password it is' => ['Das Kennwort für den Shop lautet Sommer', 'Das Kennwort für den Shop lautet […]'],
    'German, what the password is called' => ['Das Passwort heißt Sommer', 'Das Passwort heißt […]'],
    'German, a password in other quotes' => ['Mein Passwort »Sommer 2026« geht nicht', 'Mein Passwort […] geht nicht'],
    'German, two passwords' => ['Passwörter: Sommer, Winter', 'Passwörter: […]'],
    'German, a sign-in' => ['Benutzername: pmueller, Kennwort: Sommer', 'Benutzername: […]'],
    'a setting of the server' => ['DB_USERNAME=huber_live', 'DB_USERNAME=[…]'],
    'a pasted statement' => ['SQL: insert into customers (name) values (Meier GmbH)', '[…] into […] values […]'],
    'a pasted statement of its own' => ["I saw select * from `customers` where `name` = Meier\nand nothing else", "I saw […] from […]\nand nothing else"],
    'a pasted error of PostgreSQL' => ["duplicate key value violates unique constraint \"customers_name\"\nDETAIL: Key (name)=(Meier GmbH) already exists.", 'duplicate key value […] unique constraint […]'],
    'a line of a stack trace' => ["#1 /var/www/Login.php(12): attempt('Meier', 'Rosebud')", '[…]'],
    'English, a password for a mail address' => ['The password for jane@example.com is Rosebud', 'The password for […] is […]'],
    'English, a password for a web address' => ['Password for www.example.com: Rosebud', 'Password for […]: […]'],
    'English, a new password' => ['I changed my password to Rosebud9! and cannot sign in', 'I changed my password to […] and cannot sign in'],
    'English, a new password in quotes' => ['I set the password to "Rosebud" and it fails', 'I set the password to […] and it fails'],
    'English, an old and a new password' => ['I changed the password from Rosebud1 to Rosebud2 today', 'I changed the password from […] to […] today'],
    'English, two passwords in a sentence' => ['The passwords Rosebud1 and Rosebud2 both fail', 'The passwords […] and […] both fail'],
    'English, a password after a note' => ['Password (new): Rosebud', 'Password (new): […]'],
    'German, a password for a mail address' => ['Kennwort für info@bäckerei-huber.de: Sommer', 'Kennwort für […]: […]'],
    'German, a new password' => ['Ich habe mein Passwort auf Sommer2026! geändert', 'Ich habe mein Passwort auf […] geändert'],
    'German, a password with a sign in it' => ['Das Kennwort Sommer#x geht nicht', 'Das Kennwort […] geht nicht'],
    'a pasted statement with double quotes' => ['The line from "customers" where "name" = Meier', 'The line from […]'],
    'a pasted line of settings' => ["define('DB_PASSWORD', 'Rosebud');", "define('DB_PASSWORD', […]);"],
    'a GitHub handle' => ['Ask @janebaker about it', 'Ask […] about it'],
]);

it('leaves an ordinary report as it was typed', function (string $typed): void {
    expect(new ReportTextCleaner()->clean($typed))->toBe($typed);
})->with([
    'I forgot my password and pressed Reset password twice.',
    'I changed my password 3 times and the password field stayed empty.',
    'The password is not accepted. Das Passwort ist falsch, sagt die Seite.',
    'My password is correct but the page stays white.',
    'I moved the page from "Home" to "About" and it vanished. The menu still shows it (twice).',
    'I select a page from the list where it says Draft, then update it.',
    'Ich habe das Passwort vergessen und auf Zurücksetzen geklickt. Das Passwortfeld bleibt leer.',
    'I changed the picture on a page and pressed Save and/or Publish. The page stayed empty, 3 times out of 4.',
    'Ich habe um 14:30 Uhr das Bild einer Seite geändert, z. B. auf dem Handy. Danach blieb die Veröffentlichungsübersicht leer.',
]);
