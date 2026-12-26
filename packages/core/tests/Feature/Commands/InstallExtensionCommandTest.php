<?php

declare(strict_types=1);

use Capell\Core\Actions\Extensions\InstallAndSetUpExtensionAction;
use Capell\Core\Actions\UninstallPackageAction;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Enums\Health\HealthStatus;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Support\Extensions\ExtensionLifecycleRepository;
use Capell\Core\Support\Health\ExtensionSetupHealthCheck;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    CapellCore::clearPackages();
});

afterEach(function (): void {
    CapellCore::clearPackages();
});

it('installs one named extension and forwards declared params only', function (): void {
    $calls = [];

    Artisan::command('test:extension-install {--url=} {--limit=} {--ignored=}', function () use (&$calls): int {
        $calls[] = [
            'url' => $this->option('url'),
            'limit' => $this->option('limit'),
            'ignored' => $this->option('ignored'),
        ];

        return 0;
    });

    CapellCore::registerPackage('vendor/example-extension');
    CapellCore::getPackage('vendor/example-extension')->installCommand = 'test:extension-install';
    CapellCore::getPackage('vendor/example-extension')->installParams = ['url', 'limit'];

    artisanCommand('capell:extension-install', [
        'extension' => 'vendor/example-extension',
        '--url' => 'https://capell.test',
        '--param' => [
            'limit=10',
            'ignored=not-forwarded',
        ],
    ])->assertSuccessful();

    expect($calls)->toBe([
        [
            'url' => 'https://capell.test',
            'limit' => '10',
            'ignored' => null,
        ],
    ]);
});

it('expands named extension requirements before installing the selected extension', function (): void {
    $calls = [];

    Artisan::command('test:forms-core-install', function () use (&$calls): int {
        $calls[] = 'forms-core';

        return 0;
    });

    Artisan::command('test:form-builder-install', function () use (&$calls): int {
        $calls[] = 'form-builder';

        return 0;
    });

    CapellCore::registerPackage('vendor/forms-core');
    CapellCore::getPackage('vendor/forms-core')->installCommand = 'test:forms-core-install';

    CapellCore::registerPackage('vendor/form-builder');
    CapellCore::getPackage('vendor/form-builder')->installCommand = 'test:form-builder-install';
    CapellCore::getPackage('vendor/form-builder')->requirements = ['vendor/forms-core'];

    artisanCommand('capell:extension-install', [
        'extension' => 'vendor/form-builder',
    ])->assertSuccessful();

    expect($calls)->toBe(['forms-core', 'form-builder']);
});

it('refreshes cached filament menu components after installing an extension', function (): void {
    $cachedPanelPath = base_path('bootstrap/cache/filament/panels/admin.php');

    File::ensureDirectoryExists(dirname($cachedPanelPath));
    File::put($cachedPanelPath, '<?php return ["pages" => ["Vendor\\\\Example\\\\AdminPage"]];');

    CapellCore::registerPackage('vendor/example-extension');

    artisanCommand('capell:extension-install', [
        'extension' => 'vendor/example-extension',
    ])->assertSuccessful();

    expect(File::exists($cachedPanelPath))->toBeFalse();
});

it('installs all not already installed extensions only when all is requested', function (): void {
    $calls = [];

    Artisan::command('test:first-extension-install', function () use (&$calls): int {
        $calls[] = 'first';

        return 0;
    });

    Artisan::command('test:second-extension-install', function () use (&$calls): int {
        $calls[] = 'second';

        return 0;
    });

    Artisan::command('test:installed-extension-install', function () use (&$calls): int {
        $calls[] = 'installed';

        return 0;
    });

    CapellCore::registerPackage('vendor/first-extension');
    CapellCore::getPackage('vendor/first-extension')->installCommand = 'test:first-extension-install';

    CapellCore::registerPackage('vendor/second-extension');
    CapellCore::getPackage('vendor/second-extension')->installCommand = 'test:second-extension-install';
    CapellCore::getPackage('vendor/second-extension')->requirements = ['vendor/first-extension'];

    CapellCore::registerPackage('vendor/installed-extension');
    CapellCore::getPackage('vendor/installed-extension')->installCommand = 'test:installed-extension-install';
    CapellCore::forcePackageInstalled('vendor/installed-extension');

    artisanCommand('capell:extension-install', [
        '--all' => true,
    ])->assertSuccessful();

    expect($calls)->toBe(['first', 'second']);
});

it('rejects default non-interactive runs without an extension or all flag', function (): void {
    CapellCore::registerPackage('vendor/example-extension');

    $exitCode = Artisan::call('capell:extension-install', [
        '--no-interaction' => true,
    ]);

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain('Pass an extension package name or use --all.');
});

it('can dry run selected installed extensions when explicitly included', function (): void {
    CapellCore::registerPackage('vendor/installed-extension');
    CapellCore::getPackage('vendor/installed-extension')->installParams = ['flag'];
    CapellCore::forcePackageInstalled('vendor/installed-extension');

    artisanCommand('capell:extension-install', [
        'extension' => 'vendor/installed-extension',
        '--include-installed' => true,
        '--dry-run' => true,
        '--param' => ['flag'],
    ])
        ->expectsOutput('Would install vendor/installed-extension with {"--flag":true}')
        ->assertSuccessful();
});

it('does not re-run installed requirements when reinstalling a selected installed extension', function (): void {
    $calls = [];

    Artisan::command('test:installed-core-install', function () use (&$calls): int {
        $calls[] = 'installed-core';

        return 0;
    });

    Artisan::command('test:installed-extension-install', function () use (&$calls): int {
        $calls[] = 'installed-extension';

        return 0;
    });

    CapellCore::registerPackage('vendor/installed-core');
    CapellCore::getPackage('vendor/installed-core')->installCommand = 'test:installed-core-install';
    CapellCore::forcePackageInstalled('vendor/installed-core');

    CapellCore::registerPackage('vendor/installed-extension');
    CapellCore::getPackage('vendor/installed-extension')->installCommand = 'test:installed-extension-install';
    CapellCore::getPackage('vendor/installed-extension')->requirements = ['vendor/installed-core'];
    CapellCore::forcePackageInstalled('vendor/installed-extension');

    artisanCommand('capell:extension-install', [
        'extension' => 'vendor/installed-extension',
        '--include-installed' => true,
    ])->assertSuccessful();

    expect($calls)->toBe(['installed-extension']);
});

it('lists the install command and declared parameters in the dry run without running them', function (): void {
    $ran = false;

    Artisan::command('test:dry-run-install {--url=}', function () use (&$ran): int {
        $ran = true;

        return 0;
    });

    CapellCore::registerPackage('vendor/dry-run-extension');
    CapellCore::getPackage('vendor/dry-run-extension')->installCommand = 'test:dry-run-install';
    CapellCore::getPackage('vendor/dry-run-extension')->installParams = ['url'];
    CapellCore::getPackage('vendor/dry-run-extension')->setupCommand = 'test:dry-run-setup';

    artisanCommand('capell:extension-install', [
        'extension' => 'vendor/dry-run-extension',
        '--url' => 'https://capell.test',
        '--dry-run' => true,
    ])
        ->expectsOutput('Would install vendor/dry-run-extension with {"--url":"https:\/\/capell.test"}')
        ->expectsOutputToContain('Runs the install command test:dry-run-install.')
        ->expectsOutputToContain('Runs the setup test:dry-run-setup when the extension is new to this site.')
        ->assertSuccessful();

    expect($ran)->toBeFalse();
});

it('says plainly when a dry run extension declares nothing to run', function (): void {
    CapellCore::registerPackage('vendor/empty-extension');

    artisanCommand('capell:extension-install', [
        'extension' => 'vendor/empty-extension',
        '--dry-run' => true,
    ])
        ->expectsOutputToContain('Declares no migrations and no install command or Action.')
        ->assertSuccessful();
});

/** @param  Closure(): int  $setup */
function registerExtensionWithSetup(Closure $setup, ?string $path = null): void
{
    Artisan::command('test:articles-install', fn (): int => 0);
    Artisan::command('test:articles-setup {--sites=}', $setup);

    CapellCore::registerPackage('vendor/articles', path: $path);
    $package = CapellCore::getPackage('vendor/articles');
    $package->installCommand = 'test:articles-install';
    $package->setupCommand = 'test:articles-setup';
    $package->setupParams = ['sites'];
}

it('runs the setup an extension declares after installing it, once', function (): void {
    /** @var ArrayObject<int, array{mixed, bool}> $calls */
    $calls = new ArrayObject;
    registerExtensionWithSetup(function () use ($calls): int {
        /** @var ClosureCommand $this */
        $calls->append([$this->option('sites'), CapellCore::isPackageInstalled('vendor/articles')]);

        return 0;
    });

    artisanCommand('capell:extension-install', ['extension' => 'vendor/articles', '--param' => ['sites=Main']])->assertSuccessful();
    artisanCommand('capell:extension-install', ['extension' => 'vendor/articles', '--include-installed' => true])->assertSuccessful();

    expect($calls->getArrayCopy())->toBe([['Main', true]])
        ->and(resolve(ExtensionSetupHealthCheck::class)->run()->status)->toBe(HealthStatus::Healthy);
});

it('says when the setup did not finish, shows it in Site Health and finishes it with the same command', function (): void {
    /** @var ArrayObject<int, int> $exits */
    $exits = new ArrayObject([1, 0]);
    $installs = 0;
    registerExtensionWithSetup(function () use ($exits): int {
        $exit = $exits[0] ?? 0;
        $exits->exchangeArray([0]);

        return $exit;
    });
    Artisan::command('test:articles-install', function () use (&$installs): int {
        $installs++;

        return 0;
    });

    artisanCommand('capell:extension-install', ['extension' => 'vendor/articles'])
        ->expectsOutputToContain('Installed, but not ready to use yet: the setup of vendor/articles did not finish')
        ->assertFailed();

    $health = resolve(ExtensionSetupHealthCheck::class)->run();

    expect($health->status)->toBe(HealthStatus::Warning)
        ->and($health->summary)->toContain('vendor/articles')
        ->and($health->remediation)->toContain('php artisan capell:extension-install vendor/articles');

    artisanCommand('capell:extension-install', ['extension' => 'vendor/articles'])->assertSuccessful();

    expect($installs)->toBe(1)
        ->and(resolve(ExtensionSetupHealthCheck::class)->run()->status)->toBe(HealthStatus::Healthy);
});

it('leaves the content of an extension that was on the site before as it is', function (string $folder): void {
    $path = sys_get_temp_dir() . '/capell-articles-' . bin2hex(random_bytes(8));
    File::ensureDirectoryExists($path . '/database/' . $folder);
    File::put($path . '/database/' . $folder . '/2026_01_01_000001_create_test_articles_table.php', '<?php return new class extends Illuminate\Database\Migrations\Migration {};');
    $calls = 0;
    registerExtensionWithSetup(function () use (&$calls): int {
        $calls++;

        return 0;
    }, $path);
    resolve('migrator')->getRepository()->log('2026_01_01_000001_create_test_articles_table', 1);

    try {
        artisanCommand('capell:extension-install', ['extension' => 'vendor/articles'])->assertSuccessful();
    } finally {
        File::deleteDirectory($path);
    }

    expect($calls)->toBe(0)->and(CapellCore::isPackageInstalled('vendor/articles'))->toBeTrue();
})->with(['with tables' => ['migrations'], 'with settings only' => ['settings']]);

it('does not set up an extension without tables again after a removal, unless it is asked to', function (): void {
    $calls = 0;
    registerExtensionWithSetup(function () use (&$calls): int {
        $calls++;

        return 0;
    });
    CapellExtension::query()->updateOrCreate(['composer_name' => 'capell-app/core'], ['name' => 'Core', 'status' => ExtensionStatusEnum::Enabled]);

    artisanCommand('capell:extension-install', ['extension' => 'vendor/articles'])->assertSuccessful();
    UninstallPackageAction::run(CapellCore::getPackage('vendor/articles'));
    // Core's record is written again by each upgrade, and must keep what it knows.
    resolve(ExtensionLifecycleRepository::class)->recordInstalled('capell-app/core', null);
    artisanCommand('capell:extension-install', ['extension' => 'vendor/articles'])
        ->expectsOutputToContain('vendor/articles was on this site before, so its setup was not run')
        ->assertSuccessful();

    expect($calls)->toBe(1);

    artisanCommand('capell:extension-install', ['extension' => 'vendor/articles', '--include-installed' => true, '--setup' => true])->assertSuccessful();

    expect($calls)->toBe(2);
});

it('sets up the members of a bundle in the order it names them, and the bundle last', function (): void {
    /** @var ArrayObject<int, string> $order */
    $order = new ArrayObject;
    foreach (['first', 'second', 'bundle'] as $name) {
        Artisan::command('test:' . $name . '-setup', function () use ($order, $name): int {
            $order->append($name);

            return 0;
        });
        CapellCore::registerPackage('vendor/' . $name);
        CapellCore::getPackage('vendor/' . $name)->setupCommand = 'test:' . $name . '-setup';
    }

    $bundle = CapellCore::getPackage('vendor/bundle');
    $bundle->kind = 'bundle';
    $bundle->requirements = ['vendor/first', 'vendor/second'];

    InstallAndSetUpExtensionAction::run($bundle);

    expect($order->getArrayCopy())->toBe(['first', 'second', 'bundle']);
});

it('accepts an extension that is already installed, and says how to get the files of one that is gone', function (): void {
    $installs = 0;
    Artisan::command('test:tags-install', function () use (&$installs): int {
        $installs++;

        return 0;
    });
    CapellCore::registerPackage('vendor/tags');
    CapellCore::getPackage('vendor/tags')->installCommand = 'test:tags-install';
    CapellCore::forcePackageInstalled('vendor/tags');

    artisanCommand('capell:extension-install', ['extension' => 'vendor/tags'])
        ->expectsOutputToContain('vendor/tags is already installed and on, with its data.')
        ->assertSuccessful();
    artisanCommand('capell:extension-install', ['extension' => 'vendor/gone'])
        ->expectsOutputToContain('composer require vendor/gone')
        ->assertFailed();

    expect($installs)->toBe(0);
});

it('says what to run for a part of Capell itself, instead of calling it unknown', function (): void {
    expect(fn (): int => Artisan::call('capell:extension-install', ['extension' => 'capell-app/marketplace', '--no-interaction' => true]))
        ->not->toThrow(Throwable::class)
        ->and(Artisan::output())->toContain('part of Capell itself')->toContain('php artisan capell:upgrade')->not->toContain('unknown');
});
