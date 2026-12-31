<?php

declare(strict_types=1);

use Capell\Core\Models\Translation;
use Capell\Core\Support\ProblemReports\ErrorMessageCleaner;

it('keeps the technical part of a real error message and nothing the site was working on', function (string $message, string $expected): void {
    expect(new ErrorMessageCleaner()->clean($message))->toBe($expected);
})->with([
    'a row that exists already, with a mail address' => [
        "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'petra.mueller@baeckerei-huber.de' for key 'users.users_email_unique' (Connection: mysql, Host: 10.0.4.7, Port: 3306, Database: huber_live, SQL: insert into `users` (`name`, `email`) values (Petra Müller, petra.mueller@baeckerei-huber.de))",
        'SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry […]',
    ],
    'a title with quotes of its own' => [
        "SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column 'title' at row 1 (Connection: mysql, SQL: update `translations` set `title` = Huber's 'Sommerkarte' 2026 where `id` = 12)",
        'SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column […] at row […]',
    ],
    'a refused database password' => [
        "SQLSTATE[HY000] [1045] Access denied for user 'huber_live'@'10.0.4.7' (using password: YES) (Connection: mysql, SQL: select * from `sites`)",
        'SQLSTATE[HY000] [1045] Access denied for […] (using […]',
    ],
    'a page that is not there, by its address' => [
        'No query results for model [Capell\Core\Models\Page] unsere-speisekarte',
        'No query results for model [Capell\Core\Models\Page] […]',
    ],
    'a class of Capell in quotes stays readable' => [
        'Class "Capell\Blog\Models\Article" not found',
        'Class Capell\Blog\Models\Article not found',
    ],
    'a class named after the customer' => [
        'Call to undefined method HuberBakery\Models\Bread::price()',
        'Call to undefined method […]',
    ],
    'a wrong type' => [
        Translation::class . '::title(): Argument #1 ($title) must be of type string, null given, called in /srv/www/huber/app/Bread.php on line 14',
        Translation::class . '::title(): Argument […] must be of type string, null given, called in […] on line […]',
    ],
    'a file on the server' => [
        'file_put_contents(/home/petra/huber.de/storage/framework/views/9f.php): Failed to open stream: Permission denied',
        '[…] Failed to open stream: Permission denied',
    ],
    'German words without any quotes' => [
        'Die Seite Unsere Öffnungszeiten von Petra Müller konnte nicht veröffentlicht werden',
        '[…]',
    ],
    'English words without any quotes' => [
        'Page Summer Menu by Jane Baker could not be published',
        '[…] by […] could not be […]',
    ],
    'a value that is cut off before its closing quote' => [
        'Undefined array key "Sommerfest am 12. Juli mit Petra',
        'Undefined array key […]',
    ],
    'German quotes' => [
        'Invalid value „Bäckerei Huber“ for attribute',
        'Invalid value […] for attribute',
    ],
    'a key in the open' => [
        'Invalid token EXAMPLEKEY51HxAbCdEfGhIjKl for host payments.example.com',
        'Invalid token […] for host […]',
    ],
    'a whole row that a database repeats' => [
        'SQLSTATE[23502]: Not null violation: 7 null value in column "title" violates not-null constraint DETAIL: Failing row contains (12, open, table, null)',
        'SQLSTATE[23502]: Not null violation: 7 null value in column […] constraint […] row contains […]',
    ],
    'a whole row on its own' => [
        'Failing row contains (12, open, table, null)',
        '[…] row contains […]',
    ],
    'a label in German' => [
        'Kennwort: open table',
        '[…]',
    ],
    'a label with the wide colon' => [
        'password：open table',
        '[…]',
    ],
]);
