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
    'a GitHub handle' => ['Ask @janebaker about it', 'Ask […] about it'],
]);

it('leaves an ordinary report as it was typed', function (string $typed): void {
    expect(new ReportTextCleaner()->clean($typed))->toBe($typed);
})->with([
    'I changed the picture on a page and pressed Save and/or Publish. The page stayed empty, 3 times out of 4.',
    'Ich habe um 14:30 Uhr das Bild einer Seite geändert, z. B. auf dem Handy. Danach blieb die Veröffentlichungsübersicht leer.',
]);
