<?php

declare(strict_types=1);

use Capell\Core\Support\Install\InstallHelp;
use Capell\Core\Support\Install\InstallPlan;

/** What GitHub would put in the form for a person who opens the link. */
function installHelpFormFields(InstallHelp $help): array
{
    parse_str((string) parse_url($help->url(), PHP_URL_QUERY), $fields);

    return $fields;
}

it('puts nothing private in the text or the link', function (string $error, array $private, array $useful): void {
    $help = InstallHelp::for(InstallPlan::STEP_RUN_MIGRATIONS_PRE, $error);
    $fields = installHelpFormFields($help);

    // What stands on the screen is what the form is filled in with.
    expect($fields['report'])->toBe($help->report)
        ->and($fields['title'])->toBe($help->title);

    foreach ($private as $value) {
        expect(mb_strtolower($help->report . $help->title . urldecode((string) parse_url($help->url(), PHP_URL_QUERY))))->not->toContain(mb_strtolower((string) $value));
    }

    foreach ($useful as $value) {
        expect($help->report)->toContain($value);
    }
})->with([
    'a path, a password and a database address' => [
        'Could not connect with password: Winter-2026! to mysql://huber:Winter-2026!@db.huber-bakery.de:3306/huber_live, see /home/petra/huber/.env',
        ['Winter-2026', 'huber', 'petra', '/home', '3306', 'mysql://'],
        ['Could not connect'],
    ],
    'a refused database sign-in, as PDO says it' => [
        "SQLSTATE[HY000] [1045] Access denied for user 'huber_live'@'10.0.4.7' (using password: YES) (Connection: mysql, Host: db.huber.internal, Port: 3306, Database: huber_live, SQL: select * from `sites` where `name` = Petra)",
        ['huber', '10.0.4.7', 'petra', '3306', 'internal'],
        ['SQLSTATE[HY000] [1045] Access denied'],
    ],
    'a database host that does not answer' => [
        'SQLSTATE[HY000] [2002] php_network_getaddresses: getaddrinfo for db.huber.internal failed: nodename nor servname provided, or not known',
        ['huber', 'internal'],
        ['[2002]', 'getaddrinfo', 'not known'],
    ],
    'a row with a line break in a value' => [
        "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'petra@huber.de' for key 'users.email' (Connection: mysql, SQL: insert into `users` (`name`, `bio`) values (Petra Huber, Baker\nin Ulm since 1998))",
        ['petra', 'huber', 'baker', 'ulm', '1998'],
        ['SQLSTATE[23000]', '1062 Duplicate entry'],
    ],
    'Composer with a token in the address' => [
        "Failed to require extra packages [capell-app/blog]: Composer could not access the package repository.\n\nComposer output:\n  The \"https://petra:ghp_A1b2C3d4E5f6G7h8I9j0@repo.huber.de/packages.json\" file could not be downloaded (HTTP 401)\n  https://oauth2:glpat-Zz9Yy8Xx7Ww6@gitlab.huber.de/api/v4/packages.json could not be downloaded\n  Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.e30.abc",
        ['ghp_', 'glpat', 'petra', 'huber', 'oauth2', 'eyJ', 'https://'],
        ['capell-app/blog', 'could not be downloaded', 'HTTP 401'],
    ],
    'Composer with a package of the customer' => [
        "Your requirements could not be resolved to an installable set of packages.\n  Problem 1\n    - Root composer.json requires huber/shop-theme ^2.0 -> satisfiable by huber/shop-theme[2.0.1].\n    - capell-app/capell 1.0.100 requires php ^8.4 -> your php version (8.3.1) does not satisfy that requirement.\n    - capell-app/core 1.0.100 requires ext-intl * -> it is missing from your system.",
        ['huber', 'shop-theme', '2.0.1'],
        ['Your requirements could not be resolved', 'capell-app/capell 1.0.100 requires php ^8.4', 'ext-intl'],
    ],
    'a Windows path' => [
        'file_put_contents(C:\Users\Petra Huber\Sites\bakery\storage\framework\views\9f.php): Failed to open stream: Permission denied',
        ['petra', 'huber', 'bakery', 'C:', 'Users'],
        ['Failed to open stream: Permission denied'],
    ],
    'settings and keys' => [
        "DB_PASSWORD=hunter2\nAPP_KEY=base64:q83vEjRWeJASNFZ4kBI0VniQEjRWeJASNFZ4kBI0Vng=\ntoken: open sesame\nuser = root\nsk_live_51HxAbCdEfGhIjKl",
        ['hunter2', 'q83v', 'sesame', 'open', 'root', 'sk_live'],
        [],
    ],
]);

it('keeps values out that are made of technical words, wherever the line breaks or the sign stands', function (string $error, array $private, array $useful): void {
    $report = InstallHelp::for(InstallPlan::STEP_RUN_MIGRATIONS_PRE, $error)->report;

    foreach ($private as $value) {
        expect($report)->not->toContain($value);
    }

    foreach ($useful as $value) {
        expect($report)->toContain($value);
    }
})->with([
    'a port after a code in brackets' => ['SQLSTATE[08006] [7] connection to server at "10.0.4.7" (10.0.4.7), port 6543 failed: Connection refused', ['6543'], ['SQLSTATE[08006] [7] connection to server', 'Connection refused']],
    'a port without a code' => ['SQLSTATE[08006]: connection to server on port 6543 failed', ['6543'], ['connection to server']],
    'a space before the equals sign' => ['could not connect with password = open table server', ['open table'], ['could not connect']],
    'a space before the colon' => ['could not connect with password : open table server', ['open table'], ['could not connect']],
    'a passphrase' => ['could not connect with passphrase: open table server', ['open table'], ['could not connect']],
    'an arrow' => ['could not connect with password => open table server', ['open table'], ['could not connect']],
    'a label in brackets' => ['could not connect with [password] => open table server', ['open table'], ['could not connect']],
    'an arrow without a space' => ['could not connect with password=> open table server', ['open table'], ['could not connect']],
    'a value in brackets' => ['Failed to parse file. Encountered unexpected value at [open table server].', ['open table'], ['Failed to parse file']],
    'a value in brackets over two lines' => ["Failed to parse file at [open\ntable server].", ['table server'], ['Failed to parse file']],
    'a letter that holds the byte of a line break' => ['could not connect with password: Å open table server could not connect', ['open table'], ['could not connect']],
    'a Russian letter that holds it too' => ['could not connect with password: х open table server could not connect', ['open table'], ['could not connect']],
    'a value on the line after its label' => ["could not connect with password:\nopen table server", ['open table'], ['could not connect']],
    'a quoted value over two lines' => ["could not open file 'Summer\nopen table server' in directory\ncould not find driver", ['open table'], ['could not open file']],
    'a quoted value that never ends' => ["could not open file 'Summer\nopen table server\ndatabase connection", ['open table', 'database connection'], ['could not open file']],
]);

it('still helps when the address of the database cannot be read', function (): void {
    $used = config('database.default');
    config(['database.default' => 'shop', 'database.connections.shop' => ['driver' => 'mysql', 'url' => 'mysql://petra:winter#/?2026@db.huber.de:x/huber']]);

    try {
        $report = InstallHelp::for(InstallHelp::BEFORE_FIRST_STEP, 'Connection refused')->report;
    } finally {
        config(['database.default' => $used]);
    }

    expect($report)->toContain('Database: ' . __('capell-core::install_help.unknown'))->toContain('Connection refused')
        ->not->toContain('petra')->not->toContain('winter')->not->toContain('huber');
});

it('keeps a long trace out and the link short enough to open', function (): void {
    $trace = implode("\n", array_map(
        static fn (int $frame): string => sprintf('#%d /srv/www/huber/app/Shop.php(%d): Huber\Shop->open(\'Petra\', \'could not open file\')', $frame, $frame),
        range(0, 400),
    ));
    $help = InstallHelp::for(InstallPlan::STEP_RUN_MIGRATIONS_PRE, 'Class "Capell\Core\Models\Site" not found' . "\nStack trace:\n" . $trace . "\n" . str_repeat('could not open file ', 2000));

    expect($help->report)->toContain('Class Capell\Core\Models\Site not found')
        ->not->toContain('huber')->not->toContain('Huber')->not->toContain('Petra')->not->toContain('#1')
        // Browsers and GitHub open an address of this length.
        ->and(strlen($help->url()))->toBeLessThan(4000);
});

it('names what a helper asks first', function (): void {
    $used = config('database.default');
    config(['database.default' => 'shop', 'database.connections.shop' => ['driver' => 'sqlite', 'url' => 'mysql://petra:hunter2@db.huber.de/huber']]);

    try {
        $help = InstallHelp::for(InstallPlan::STEP_RUN_MIGRATIONS_PRE, 'Out of memory');
    } finally {
        config(['database.default' => $used]);
    }

    expect($help->report)->toContain('Capell: ')
        ->toContain('PHP: ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION)
        ->toContain('Laravel: ' . app()->version())
        ->toContain('Filament: ')
        // The kind of database that is used, and nothing of its address.
        ->toContain('MySQL')
        ->toContain(InstallPlan::STEP_RUN_MIGRATIONS_PRE)
        ->not->toContain('petra')->not->toContain('huber')->not->toContain('shop');
});

it('names the package of a step only when everybody can know it', function (): void {
    expect(InstallHelp::for(InstallPlan::packageInstallStepKey('capell-app/blog'), '')->report)->toContain('install-package:capell-app/blog')
        ->and(InstallHelp::for(InstallPlan::packageInstallStepKey('huber/shop'), '')->report)->toContain('install-package')->not->toContain('huber')
        ->and(InstallHelp::for('/home/petra/huber', '')->report)->not->toContain('petra');
});

it('says so when nothing of the error may be shown, in the language of the person', function (string $locale): void {
    app()->setLocale($locale);

    $help = InstallHelp::for(InstallPlan::STEP_RUN_MIGRATIONS_PRE, 'Bäckerei Huber, Marktplatz 3');

    expect($help->report)->toContain((string) __('capell-core::install_help.error_left_out'))
        ->not->toContain('capell-core::')->not->toContain('Huber')->not->toContain('Marktplatz');
})->with(['en', 'de']);

it('does not claim that something was left out when there was no error text', function (): void {
    expect(InstallHelp::for(InstallHelp::BEFORE_FIRST_STEP, " \n")->report)->not->toContain((string) __('capell-core::install_help.error_left_out'));
});

it('leads to a form that takes the text and asks for nothing private', function (): void {
    $fields = installHelpFormFields(InstallHelp::for(InstallPlan::STEP_RUN_MIGRATIONS_PRE, ''));
    $form = (string) file_get_contents(dirname(__DIR__, 6) . '/.github/ISSUE_TEMPLATE/' . $fields['template']);

    expect(InstallHelp::formUrl())->toStartWith('https://github.com/capell-app/capell/issues/new?')
        ->and($form)->toContain('id: report')->toContain('public');
});
