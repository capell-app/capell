<?php

declare(strict_types=1);

use Capell\Core\Enums\PackageRole;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Testing\ExtensionTestHarness;
use Capell\Core\Tests\Support\NestedTestProcess;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Spatie\LaravelData\Data;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Process\Process;

if (! function_exists('makeExtensionWorkbenchDirectory')) {
    function makeExtensionWorkbenchDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/capell-make-extension-' . bin2hex(random_bytes(6));

        mkdir($directory, 0755, true);

        return $directory;
    }
}

beforeEach(function (): void {
    // The full profile builds on whichever package declares this role; the tests need one installed.
    registerRolePackage('vendor/widget-host', PackageRole::ScaffoldFullProfile);
});

it('builds the full profile on the package that declares the scaffold-full-profile role', function (): void {
    CapellCore::clearPackages();
    registerRolePackage('vendor/other-widget-host', PackageRole::ScaffoldFullProfile);
    $packagesDirectory = makeExtensionWorkbenchDirectory();

    artisanCommand('capell:make-extension', [
        'package' => 'vendor/role-example',
        '--profile' => 'full',
        '--name' => 'Role Example',
        '--path' => $packagesDirectory,
    ])->assertExitCode(Command::SUCCESS);

    $manifest = json_decode((string) file_get_contents($packagesDirectory . '/role-example/capell.json'), true, flags: JSON_THROW_ON_ERROR);
    $composer = json_decode((string) file_get_contents($packagesDirectory . '/role-example/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($manifest['dependencies']['requires'])->toBe(['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'vendor/other-widget-host'])
        ->and($composer['require'])->toHaveKey('vendor/other-widget-host')
        ->not->toHaveKey('capell-app/layout-builder');
});

it('refuses the full profile before writing anything when no package declares the role', function (): void {
    CapellCore::clearPackages();
    bindCachedCatalogue([]);
    $packagesDirectory = makeExtensionWorkbenchDirectory();

    artisanCommand('capell:make-extension', [
        'package' => 'vendor/no-host',
        '--profile' => 'full',
        '--path' => $packagesDirectory,
    ])
        ->expectsOutputToContain('scaffold-full-profile')
        ->assertExitCode(Command::FAILURE);

    expect($packagesDirectory . '/no-host')->not->toBeDirectory();
});

it('still scaffolds the minimal profile when no package declares the role', function (): void {
    CapellCore::clearPackages();
    bindCachedCatalogue([]);
    $packagesDirectory = makeExtensionWorkbenchDirectory();

    artisanCommand('capell:make-extension', [
        'package' => 'vendor/minimal-only',
        '--profile' => 'minimal',
        '--name' => 'Minimal Only',
        '--path' => $packagesDirectory,
    ])->assertExitCode(Command::SUCCESS);

    expect($packagesDirectory . '/minimal-only/capell.json')->toBeFile();
});

it('creates a minimal package scaffold without modifying root composer dependencies', function (): void {
    $packagesDirectory = makeExtensionWorkbenchDirectory();
    $rootComposer = file_get_contents(base_path('composer.json'));

    artisanCommand('capell:make-extension', [
        'package' => 'vendor/example',
        '--name' => 'Example',
        '--profile' => 'minimal',
        '--premium' => true,
        '--path' => $packagesDirectory,
    ])
        ->expectsOutputToContain('Created Capell package: vendor/example')
        ->assertExitCode(Command::SUCCESS);

    $extensionDirectory = $packagesDirectory . '/example';

    expect($extensionDirectory)->toBeDirectory()
        ->and($extensionDirectory . '/capell.json')->toBeFile()
        ->and($extensionDirectory . '/src/Providers/PackageServiceProvider.php')->toBeFile()
        ->and($extensionDirectory . '/resources/lang/en/package.php')->toBeFile()
        ->and($extensionDirectory . '/README.md')->toBeFile()
        ->and($extensionDirectory . '/composer.json')->toBeFile()
        ->and($extensionDirectory . '/phpunit.xml.dist')->toBeFile()
        ->and($extensionDirectory . '/tests/Pest.php')->toBeFile()
        ->and($extensionDirectory . '/tests/TestCase.php')->toBeFile()
        ->and($extensionDirectory . '/src/Providers/AdminServiceProvider.php')->not->toBeFile()
        ->and(file_get_contents(base_path('composer.json')))->toBe($rootComposer);

    $manifest = json_decode((string) file_get_contents($extensionDirectory . '/capell.json'), true, flags: JSON_THROW_ON_ERROR);
    $composer = json_decode((string) file_get_contents($extensionDirectory . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($manifest['manifest-version'])->toBe(3)
        ->and($manifest['name'])->toBe('vendor/example')
        ->and($manifest['displayName'])->toBe('Example')
        ->and($manifest['$schema'])->toBe('https://capell.app/schema/capell-manifest-v3.schema.json')
        ->and($manifest['product']['tier'])->toBe('premium')
        ->and($manifest['commercial']['proposedLicense'])->toBe('paid')
        ->and($manifest['surfaces'])->toBe(['shared'])
        ->and($manifest['providers']['runtime'])->toBe([])
        ->and($manifest['performance']['cacheSafety']['cacheable'])->toBeFalse()
        ->and($composer['require'])->toHaveKeys(['capell-app/core', 'spatie/laravel-package-tools'])
        ->and($composer['require-dev'])->toHaveKeys(['orchestra/testbench', 'pestphp/pest', 'pestphp/pest-plugin-laravel'])
        ->and($composer['scripts']['test'])->toBe('pest')
        ->and($composer['config']['allow-plugins'])->toBe(['pestphp/pest-plugin' => true])
        ->and($composer['extra']['laravel']['providers'])->toBe(['Vendor\\Example\\Providers\\PackageServiceProvider']);

    ExtensionTestHarness::forPath($extensionDirectory)
        ->assertManifestValid()
        ->assertNoUnsafePublicCache();
});

it('supports the colon-namespaced extension generator alias', function (): void {
    $packagesDirectory = makeExtensionWorkbenchDirectory();

    artisanCommand('capell:make:extension', [
        'package' => 'vendor/alias-example',
        '--profile' => 'minimal',
        '--path' => $packagesDirectory,
        '--no-interaction' => true,
    ])->assertExitCode(Command::SUCCESS);

    expect($packagesDirectory . '/alias-example/capell.json')->toBeFile();
});

it('creates a full package scaffold with live safe examples', function (): void {
    $packagesDirectory = makeExtensionWorkbenchDirectory();

    artisanCommand('capell:make-extension', [
        'package' => 'vendor/example-tools',
        '--name' => 'Example Tools',
        '--profile' => 'full',
        '--path' => $packagesDirectory,
    ])
        ->expectsOutputToContain('Created Capell package: vendor/example-tools')
        ->assertExitCode(Command::SUCCESS);

    $extensionDirectory = $packagesDirectory . '/example-tools';
    $manifest = json_decode((string) file_get_contents($extensionDirectory . '/capell.json'), true, flags: JSON_THROW_ON_ERROR);
    $composer = json_decode((string) file_get_contents($extensionDirectory . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($extensionDirectory . '/src/Providers/MetadataServiceProvider.php')->toBeFile()
        ->and($extensionDirectory . '/src/Providers/InstallServiceProvider.php')->toBeFile()
        ->and($extensionDirectory . '/src/Providers/PackageServiceProvider.php')->toBeFile()
        ->and($extensionDirectory . '/src/Providers/AdminServiceProvider.php')->toBeFile()
        ->and($extensionDirectory . '/src/Console/Commands/ExamplePackageCommand.php')->toBeFile()
        ->and($extensionDirectory . '/src/ExampleWidgetContribution.php')->toBeFile()
        ->and($extensionDirectory . '/src/PackageSettingsContribution.php')->toBeFile()
        ->and($extensionDirectory . '/src/SettingsManagementContribution.php')->toBeFile()
        ->and($extensionDirectory . '/src/Filament/ExampleWidget.php')->toBeFile()
        ->and($extensionDirectory . '/src/Data/ExampleWidgetInputData.php')->toBeFile()
        ->and($extensionDirectory . '/src/Data/ExampleWidgetRenderData.php')->toBeFile()
        ->and($extensionDirectory . '/src/Settings/PackageSettings.php')->toBeFile()
        ->and($extensionDirectory . '/resources/views/widget.blade.php')->toBeFile()
        ->and($extensionDirectory . '/resources/dist/widget.css')->toBeFile()
        ->and($extensionDirectory . '/resources/dist/widget.js')->toBeFile()
        ->and($extensionDirectory . '/tests/Feature/WidgetLifecycleTest.php')->toBeFile()
        ->and($extensionDirectory . '/tests/Feature/SettingsTest.php')->toBeFile()
        ->and($extensionDirectory . '/tests/Pest.php')->toBeFile()
        ->and($extensionDirectory . '/tests/TestCase.php')->toBeFile()
        ->and($manifest['manifest-version'])->toBe(3)
        ->and($manifest['surfaces'])->toBe(['admin', 'frontend', 'console', 'shared'])
        ->and($manifest['providers'])->toHaveKeys(['metadata', 'install', 'runtime', 'admin', 'frontend'])
        ->and($manifest['providers']['metadata'])->toBe(['Vendor\\ExampleTools\\Providers\\MetadataServiceProvider'])
        ->and($manifest['providers']['install'])->toBe(['Vendor\\ExampleTools\\Providers\\InstallServiceProvider'])
        ->and($manifest['providers']['runtime'])->toBe([])
        ->and($manifest['providers']['admin'])->toBe(['Vendor\\ExampleTools\\Providers\\AdminServiceProvider'])
        ->and($manifest['providers']['frontend'])->toBe([])
        ->and($manifest['dependencies']['requires'])->toBe(['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'vendor/widget-host'])
        ->and($manifest['contributes'])->toBe([
            [
                'type' => 'content-widget',
                'key' => 'vendor.example-tools',
                'class' => 'Vendor\\ExampleTools\\ExampleWidgetContribution',
            ],
            [
                'type' => 'setting',
                'class' => 'Vendor\\ExampleTools\\PackageSettingsContribution',
                'settingsClass' => 'Vendor\\ExampleTools\\Settings\\PackageSettings',
                'settingsGroup' => 'example_tools',
                'keys' => ['settings-class:example_tools', 'settings-metadata:example_tools'],
            ],
            [
                'type' => 'admin-page',
                'class' => 'Vendor\\ExampleTools\\SettingsManagementContribution',
                'keys' => ['extension-management-surface:vendor/example-tools:settings:example_tools'],
            ],
        ])
        ->and($manifest['performance']['cacheSafety']['cacheable'])->toBeFalse()
        ->and($manifest['performance']['cacheSafety']['invalidationSources'])->toBe([['settings' => 'Vendor\\ExampleTools\\Settings\\PackageSettings']])
        ->and($composer['require'])->toHaveKeys(['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'vendor/widget-host', 'spatie/laravel-data', 'spatie/laravel-package-tools'])
        ->and($composer['extra']['laravel']['providers'])->toBe(['Vendor\\ExampleTools\\Providers\\PackageServiceProvider'])
        ->and($composer['scripts'])->toBe([
            'post-autoload-dump' => ['@php vendor/bin/testbench package:discover --ansi'],
            'test' => 'pest',
        ]);

});

it('escapes display names for every generated file format', function (string $profile): void {
    $packagesDirectory = makeExtensionWorkbenchDirectory();
    $displayName = 'Ben\'s "Quoted" Package';

    artisanCommand('capell:make-extension', [
        'package' => 'vendor/escaped-' . $profile,
        '--name' => $displayName,
        '--profile' => $profile,
        '--path' => $packagesDirectory,
    ])->assertExitCode(Command::SUCCESS);

    $extensionDirectory = $packagesDirectory . '/escaped-' . $profile;
    $manifest = json_decode(
        (string) file_get_contents($extensionDirectory . '/capell.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
    $translations = require $extensionDirectory . '/resources/lang/en/package.php';

    expect($manifest['displayName'])->toBe($displayName)
        ->and($manifest['description'])->toBe($displayName . ' for Capell.')
        ->and($manifest['product']['group'])->toBe($displayName)
        ->and($translations['name'])->toBe($displayName);

    foreach (File::allFiles($extensionDirectory) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $lint = new Process([PHP_BINARY, '-l', $file->getPathname()]);
        $lint->run();

        expect($lint->isSuccessful())
            ->toBeTrue($file->getPathname() . ': ' . $lint->getErrorOutput());
    }
})->with(['minimal', 'full']);

it('prompts for missing interactive values', function (): void {
    $packagesDirectory = makeExtensionWorkbenchDirectory();

    artisanCommand('capell:make-extension')
        ->expectsQuestion('Composer package name, for example vendor/example', 'vendor/prompted')
        ->expectsChoice('Scaffold profile', 'minimal', ['minimal', 'full'])
        ->expectsQuestion('Target directory', $packagesDirectory)
        ->expectsQuestion('Display name', 'Prompted')
        ->assertExitCode(Command::SUCCESS);

    expect($packagesDirectory . '/prompted/capell.json')->toBeFile();
});

it('requires profile and path in non-interactive mode', function (array $arguments, string $message): void {
    artisanCommand('capell:make-extension', $arguments)
        ->expectsOutputToContain($message)
        ->assertExitCode(Command::FAILURE);
})->with([
    'missing profile' => [[
        'package' => 'vendor/example',
        '--path' => '/tmp/capell-example',
        '--no-interaction' => true,
    ], 'Missing required profile'],
    'missing path' => [[
        'package' => 'vendor/example',
        '--profile' => 'minimal',
        '--no-interaction' => true,
    ], 'Missing or unsafe path'],
    'invalid profile' => [[
        'package' => 'vendor/example',
        '--profile' => 'expanded',
        '--path' => '/tmp/capell-example',
        '--no-interaction' => true,
    ], 'Invalid profile'],
]);

it('rejects invalid package names and unsafe targets', function (string $packageName, string $message): void {
    artisanCommand('capell:make-extension', [
        'package' => $packageName,
        '--profile' => 'minimal',
        '--path' => makeExtensionWorkbenchDirectory(),
    ])
        ->expectsOutputToContain($message)
        ->assertExitCode(Command::FAILURE);
})->with([
    'path traversal' => ['vendor/../bad', 'valid Composer package name'],
    'reserved platform namespace' => ['capell-app/core', 'reserved for Capell platform packages'],
    'invalid composer name' => ['Vendor/Example', 'valid Composer package name'],
]);

it('rejects unsafe path options', function (): void {
    artisanCommand('capell:make-extension', [
        'package' => 'vendor/example',
        '--profile' => 'minimal',
        '--path' => '../outside',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Missing or unsafe path')
        ->assertExitCode(Command::FAILURE);
});

it('rejects existing file target paths cleanly', function (): void {
    $packagesDirectory = makeExtensionWorkbenchDirectory();
    $targetPath = $packagesDirectory . '/example';

    file_put_contents($targetPath, 'not a directory');

    artisanCommand('capell:make-extension', [
        'package' => 'vendor/example',
        '--profile' => 'minimal',
        '--path' => $packagesDirectory,
    ])
        ->expectsOutputToContain('already exists and is not a directory')
        ->assertExitCode(Command::FAILURE);
});

it('rejects existing non-empty target directories', function (): void {
    $packagesDirectory = makeExtensionWorkbenchDirectory();
    $targetDirectory = $packagesDirectory . '/example';

    File::ensureDirectoryExists($targetDirectory);
    file_put_contents($targetDirectory . '/README.md', 'already here');

    artisanCommand('capell:make-extension', [
        'package' => 'vendor/example',
        '--profile' => 'minimal',
        '--path' => $packagesDirectory,
    ])
        ->expectsOutputToContain('already exists and is not empty')
        ->assertExitCode(Command::FAILURE);
});

it('renders escaped public content from the full scaffold render data', function (): void {
    $packagesDirectory = makeExtensionWorkbenchDirectory();

    artisanCommand('capell:make-extension', [
        'package' => 'vendor/safety-demo',
        '--profile' => 'full',
        '--path' => $packagesDirectory,
        '--no-interaction' => true,
    ])->assertExitCode(Command::SUCCESS);

    $extensionDirectory = $packagesDirectory . '/safety-demo';
    require $extensionDirectory . '/src/Data/ExampleWidgetRenderData.php';
    $renderDataClass = 'Vendor\\SafetyDemo\\Data\\ExampleWidgetRenderData';
    throw_unless(is_subclass_of($renderDataClass, Data::class), RuntimeException::class, 'Generated widget data must be usable.');
    $widget = $renderDataClass::from([
        'heading' => 'Public heading <script>alert(1)</script>',
        'body' => 'Public body <img src=x onerror=alert(1)>',
    ]);
    $html = Blade::render((string) file_get_contents($extensionDirectory . '/resources/views/widget.blade.php'), ['widget' => $widget]);

    expect($html)->toContain('Public heading', 'Public body', '&lt;script&gt;', '&lt;img')
        ->not->toContain('<script>')->not->toContain('<img')->not->toContain('data-model-id')->not->toContain('data-field-path')->not->toContain('data-capell-edit')->not->toContain('wire:')->not->toContain('signed-editor');
    // New packages must ship a guard against publishing unsafe cached output.
    expect((string) file_get_contents($extensionDirectory . '/tests/Feature/ManifestTest.php'))
        ->toContain('assertNoUnsafePublicCache');
    // Manifest validity is covered by "creates a minimal package scaffold without modifying root composer dependencies".
});

if (! function_exists('makeStandaloneExtensionConsumer')) {
    function makeStandaloneExtensionConsumer(): string
    {
        $packagesDirectory = makeExtensionWorkbenchDirectory();
        artisanCommand('capell:make-extension', [
            'package' => 'vendor/standalone-example', '--profile' => 'minimal', '--path' => $packagesDirectory, '--no-interaction' => true,
        ])->assertExitCode(Command::SUCCESS);
        $directory = $packagesDirectory . '/standalone-example';
        // Reuse installed dependencies offline; this does not claim Composer resolution proof.
        File::ensureDirectoryExists($directory . '/vendor/pestphp/pest/bin');
        File::copy(dirname(__DIR__, 5) . '/vendor/pestphp/pest/bin/pest', $directory . '/vendor/pestphp/pest/bin/pest');
        File::put($directory . '/vendor/autoload.php', '<?php $loader = require ' . var_export(dirname(__DIR__, 5) . '/vendor/autoload.php', true) . '; $loader->addPsr4("Vendor\\\\StandaloneExample\\\\", ' . var_export($directory . '/src/', true) . '); $loader->addPsr4("Vendor\\\\StandaloneExample\\\\Tests\\\\", ' . var_export($directory . '/tests/', true) . '); return $loader;');

        return $directory;
    }
}

if (! function_exists('runStandaloneExtensionSuite')) {
    function runStandaloneExtensionSuite(string $directory): Process
    {
        // A risky test performs no assertion, so it must fail the generated suite.
        $process = NestedTestProcess::make([PHP_BINARY, 'vendor/pestphp/pest/bin/pest', '--configuration=phpunit.xml.dist', '--fail-on-risky'], $directory);
        $process->run();

        return $process;
    }
}

it('runs the generated minimal suite in an independent Testbench consumer', function (): void {
    $process = runStandaloneExtensionSuite(makeStandaloneExtensionConsumer());

    expect($process->getExitCode())->toBe(0, $process->getOutput() . $process->getErrorOutput());
});

it('fails the generated suite when the package breaks the companion package contract', function (): void {
    $directory = makeStandaloneExtensionConsumer();
    // A public view that carries an editor marker passes the manifest test, so only the generated contract test catches it.
    File::ensureDirectoryExists($directory . '/resources/views');
    File::put($directory . '/resources/views/card.blade.php', '<div data-capell-authoring="title">{{ $title }}</div>');

    $process = runStandaloneExtensionSuite($directory);

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getOutput() . $process->getErrorOutput())->toContain('[public-output.views]');
});

it('prints the commands that take a new package from files to an installed extension', function (): void {
    $packagesDirectory = makeExtensionWorkbenchDirectory();

    artisanCommand('capell:make:extension', [
        'package' => 'vendor/next-steps',
        '--profile' => 'minimal',
        '--path' => $packagesDirectory,
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Next steps:')
        ->expectsOutputToContain('composer config repositories.next-steps path ' . $packagesDirectory . '/next-steps')
        ->expectsOutputToContain('composer require vendor/next-steps:@dev')
        ->expectsOutputToContain('php artisan capell:extension-install vendor/next-steps')
        ->assertExitCode(Command::SUCCESS);
});

it('says where the example block appears, and that the visual editor does not list it', function (string $profile, bool $says): void {
    $packagesDirectory = makeExtensionWorkbenchDirectory();

    $command = artisanCommand('capell:make:extension', [
        'package' => 'vendor/find-the-block',
        '--profile' => $profile,
        '--path' => $packagesDirectory,
        '--no-interaction' => true,
    ]);

    foreach (['Add content block', 'Add a widget'] as $button) {
        $says ? $command->expectsOutputToContain($button) : $command->doesntExpectOutputToContain($button);
    }

    $command->assertExitCode(Command::SUCCESS)->run();

    if ($says) {
        expect((string) file_get_contents($packagesDirectory . '/find-the-block/README.md'))->toContain('Add content block', 'Add a widget');
    }
})->with(['full' => ['full', true], 'minimal' => ['minimal', false]]);
