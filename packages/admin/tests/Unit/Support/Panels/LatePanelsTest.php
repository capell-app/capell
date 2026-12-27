<?php

declare(strict_types=1);

use Capell\Core\Support\Manifest\ManifestLoader;
use Capell\Core\Support\Manifest\ManifestValidator;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Process\Process;

/** What a light command of Capell alone may use at most. It made the panels every time at 91 MB. */
const LIGHT_COMMAND_MEGABYTES = 85;

/** A site on disk whose commands run as an application's do, each in a process of its own. */
function latePanelsSite(): string
{
    $root = dirname(__DIR__, 6);
    $site = sys_get_temp_dir() . '/capell-late-panels-' . bin2hex(random_bytes(8));
    $files = new Filesystem;
    foreach (['bootstrap/cache', 'config', 'database', 'routes', 'app', 'lang', 'public', 'resources/views', 'storage/framework/cache/data', 'storage/framework/views', 'storage/logs'] as $folder) {
        $files->ensureDirectoryExists($site . '/' . $folder);
    }

    $manifests = [];
    $loader = new ManifestLoader(new ManifestValidator);
    /** @var array{packages: list<array{name: string, extra?: array{laravel?: array{providers?: list<class-string>}}}>, dev-package-names: list<string>} $installed */
    $installed = json_decode($files->get($root . '/vendor/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR);
    $providers = [];
    foreach ($installed['packages'] as $package) {
        if (! in_array($package['name'], $installed['dev-package-names'], true)) {
            array_push($providers, ...$package['extra']['laravel']['providers'] ?? []);
        }
    }

    foreach (['core', 'admin', 'frontend', 'marketplace'] as $name) {
        $manifest = $loader->load($root . '/packages/' . $name . '/capell.json');
        $manifests[$manifest->name] = $manifest->toArray();
        /** @var array{extra?: array{laravel?: array{providers?: list<class-string>}}} $composer */
        $composer = json_decode($files->get($root . '/packages/' . $name . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        array_push($providers, ...$composer['extra']['laravel']['providers'] ?? []);
    }

    $files->link($root . '/vendor', $site . '/vendor');
    $files->put($site . '/composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'app/']]], JSON_THROW_ON_ERROR));
    $files->put($site . '/site.json', json_encode(['providers' => array_values(array_unique($providers)), 'packages' => array_keys($manifests)], JSON_THROW_ON_ERROR));
    $files->put($site . '/bootstrap/cache/capell-package-manifests.php', '<?php return ' . var_export($manifests, true) . ';');
    $files->put($site . '/bootstrap/app.php', '<?php return (require ' . var_export(dirname(__DIR__, 3) . '/Fixtures/LatePanels/application.php', true) . ')(dirname(__DIR__));');
    $files->put($site . '/artisan', <<<'PHP'
        <?php
        ini_set('memory_limit', '-1');
        require __DIR__ . '/vendor/autoload.php';
        $status = (require __DIR__ . '/bootstrap/app.php')->handleCommand(new Symfony\Component\Console\Input\ArgvInput);
        $status === 0 || throw new RuntimeException('The command ended with ' . $status . '.');
        PHP);
    // Octane's own start: bin/bootstrap.php says this is no command, then the application starts as for a request.
    $files->put($site . '/octane', <<<'PHP'
        <?php
        ini_set('memory_limit', '-1');
        $_ENV['APP_RUNNING_IN_CONSOLE'] = false;
        require __DIR__ . '/vendor/autoload.php';
        $app = require __DIR__ . '/bootstrap/app.php';
        $app->instance('request', Illuminate\Http\Request::create('https://site.example.test/'));
        $app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();
        echo json_encode([
            'waiting' => $app->make(Capell\Admin\Support\Panels\LatePanels::class)->isWaiting(),
            'panels' => array_keys($app->make(Filament\PanelRegistry::class)->panels),
        ], JSON_THROW_ON_ERROR);
        PHP);
    $files->put($site . '/routes/web.php', '<?php ' . Route::class . "::view('/', 'home')->name('home'); " . Route::class . "::view('/{any}', 'any')->where('any', '.*')->name('any');");
    $files->put($site . '/database/database.sqlite', '');

    return $site;
}

/**
 * @param  list<string>  $command
 * @param  array<string, string>  $environment
 */
function latePanelsCommand(string $site, array $command, array $environment = [], string $script = 'artisan'): string
{
    // Hang ceiling only: a command takes a second or two.
    $process = new Process([PHP_BINARY, $site . '/' . $script, ...$command], $site, [
        'APP_ENV' => 'local',
        'APP_KEY' => 'base64:' . base64_encode(str_repeat('a', 32)),
        'APP_URL' => 'https://site.example.test',
        'CACHE_STORE' => 'array',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => $site . '/database/database.sqlite',
        'LOG_CHANNEL' => 'single',
        'MAIL_MAILER' => 'log',
        'QUEUE_CONNECTION' => 'database',
        ...$environment,
    ], timeout: 300);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput());

    return $process->getOutput();
}

/** The route cache without the parts that are random in every run. */
function latePanelsRouteCache(string $site): string
{
    $cache = (string) file_get_contents($site . '/bootstrap/cache/routes-v7.php');

    return (string) preg_replace(['/generated::\w+/', '/s:4:"self";(?:s:32:"[0-9a-f]{32}"|i:\d+)/'], ['generated', 'self'], $cache);
}

beforeEach(function (): void {
    $this->site = latePanelsSite();
});

afterEach(function (): void {
    new Filesystem()->deleteDirectory($this->site);
});

// Bug caught: every command made the whole admin panel, so a site with many packages could start none.
it('leaves the panels out of a command that does not ask for them', function (): void {
    $light = json_decode(latePanelsCommand($this->site, ['site:light']), true, flags: JSON_THROW_ON_ERROR);

    expect($light['waiting'])->toBeTrue()
        ->and($light['megabytes'])->toBeLessThan(LIGHT_COMMAND_MEGABYTES);
});

it('makes them at the start when the application asks for that', function (): void {
    $light = json_decode(latePanelsCommand($this->site, ['site:light'], ['CAPELL_ADMIN_PANEL_IN_EVERY_COMMAND' => 'true']), true, flags: JSON_THROW_ON_ERROR);

    expect($light['waiting'])->toBeFalse();
});

// Bug caught: Octane runs under the command line, so its workers would have made the panels inside a visitor's request.
it('makes them at the start of an Octane worker', function (): void {
    $worker = json_decode(latePanelsCommand($this->site, [], script: 'octane'), true, flags: JSON_THROW_ON_ERROR);

    expect($worker)->toBe(['waiting' => false, 'panels' => ['admin', 'staff']]);
});

it('mails the right address of an admin page, also beside a panel of the application', function (bool $cached): void {
    if ($cached) {
        latePanelsCommand($this->site, ['route:cache']);
    }

    $sent = json_decode(latePanelsCommand($this->site, ['site:mail']), true, flags: JSON_THROW_ON_ERROR);

    expect($sent['mail'])->toContain('Read it: https://site.example.test/admin/pages/7/edit')
        ->and($sent['staff'])->toBe('https://staff.example.test/staff')
        ->and($sent['staffHelp'])->toBe('https://staff.example.test/staff/help')
        ->and($sent['default'])->toBe('admin')
        ->and($sent['locale'])->toBe('nl');
})->with(['routes read from files' => [false], 'cached routes' => [true]]);

it('gives every job of a queue worker the same panel, whichever job asks first', function (): void {
    latePanelsCommand($this->site, ['site:queue']);
    latePanelsCommand($this->site, ['queue:work', '--stop-when-empty']);

    $jobs = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($this->site . '/storage/jobs.log', FILE_IGNORE_NEW_LINES) ?: []);

    expect($jobs)->toBe([
        ['waited' => true, 'address' => null],
        ['waited' => true, 'address' => 'https://site.example.test/admin/pages'],
        ['waited' => false, 'address' => 'https://site.example.test/admin/pages'],
    ]);
});

// Bug caught: one failure while the panels were made failed every later job of that worker that links to the admin.
it('lets a queue worker stop after a job in which the panels could not be made', function (): void {
    latePanelsCommand($this->site, ['site:queue']);
    file_put_contents($this->site . '/storage/staff-panel-broken', '');
    latePanelsCommand($this->site, ['queue:work', '--stop-when-empty']);

    $attempts = new PDO('sqlite:' . $this->site . '/database/database.sqlite')
        ->query('select attempts from jobs order by attempts');

    // The first job asks for no panel and is done, the second failed once, and the third still waits for a new worker.
    expect(array_map(intval(...), $attempts instanceof PDOStatement ? $attempts->fetchAll(PDO::FETCH_COLUMN) : []))->toBe([0, 1]);
});

// Bug caught: route:cache starts a second application, whose routes were cached without those of any panel.
it('lists and caches the same routes in the same order as when the panels are made at the start', function (bool $own): void {
    // An installation writes a panel into the application; without one, Capell's own provider makes it.
    if ($own) {
        file_put_contents($this->site . '/own-panel', '');
    }

    $asBefore = ['CAPELL_ADMIN_PANEL_IN_EVERY_COMMAND' => 'true'];
    $list = latePanelsCommand($this->site, ['route:list', '--json']);

    expect($list)->toBe(latePanelsCommand($this->site, ['route:list', '--json'], $asBefore))
        ->and($list)->toContain('filament.admin.resources.pages.index')
        ->and($list)->toContain('filament.staff.help');

    latePanelsCommand($this->site, ['route:cache']);
    $cache = latePanelsRouteCache($this->site);
    latePanelsCommand($this->site, ['route:cache'], $asBefore);

    expect($cache)->toBe(latePanelsRouteCache($this->site))
        ->and($cache)->toContain('filament.staff.help');
})->with(['the panel of Capell' => [false], 'a panel of the application' => [true]]);
