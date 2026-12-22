<?php

declare(strict_types=1);

use Capell\Core\Actions\Extensions\AuditExtensionContractsAction;
use Capell\Core\Enums\PackageRole;
use Capell\Core\Enums\VendorAssetEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Core\Support\Packages\BundledFoundationCatalogue;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Core\Testing\ExtensionTestHarness;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Capell\Tests\Support\Fakes\FakeProcessFactory;
use Capell\Tests\Support\OwnedApplicationPaths;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Symfony\Component\Console\Command\Command;

beforeEach(function (): void {
    $this->workspace = new OwnedApplicationPaths(app());

    // A scaffolded theme builds on whichever package declares the default-theme role.
    registerRolePackage('vendor/starter-theme', PackageRole::DefaultTheme);
});

afterEach(function (): void {
    $this->workspace->restore();
});

it('creates a project-local theme package scaffold', function (): void {
    $packagesDirectory = sys_get_temp_dir() . '/capell-make-theme-' . bin2hex(random_bytes(6));
    mkdir($packagesDirectory, 0755, true);

    artisanCommand('capell:make-theme', [
        'theme' => 'equidynamics',
        '--scaffold-only' => true,
        '--package' => 'app/equidynamics-theme',
        '--name' => 'Ben\'s "Launch" Theme',
        '--path' => $packagesDirectory,
        '--local' => true,
    ])
        ->expectsOutputToContain('Created Capell theme: equidynamics')
        ->assertExitCode(Command::SUCCESS);

    $themeDirectory = $packagesDirectory . '/equidynamics-theme';
    $providerPath = $themeDirectory . '/src/EquidynamicsThemeServiceProvider.php';
    $footerViewPath = $themeDirectory . '/resources/views/components/footer/index.blade.php';
    $manifest = json_decode((string) file_get_contents($themeDirectory . '/capell.json'), true, flags: JSON_THROW_ON_ERROR);
    $composer = json_decode((string) file_get_contents($themeDirectory . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $lintOutput = [];
    $lintExitCode = 0;

    exec(sprintf('%s -l %s', escapeshellarg(PHP_BINARY), escapeshellarg($providerPath)), $lintOutput, $lintExitCode);

    expect($providerPath)->toBeFile()
        // The only view is one that replaces a view of the parent theme, at the same path.
        ->and(array_map(static fn (SplFileInfo $view): string => $view->getPathname(), File::allFiles($themeDirectory . '/resources/views')))
        ->toBe([$footerViewPath])
        ->and($themeDirectory . '/resources/css/theme.css')->toBeFile()
        ->and($themeDirectory . '/resources/dist/preview.svg')->toBeFile()
        ->and($themeDirectory . '/tests/Feature/ThemeContractTest.php')->toBeFile()
        ->and($themeDirectory . '/tests/Pest.php')->toBeFile()
        ->and($themeDirectory . '/tests/TestCase.php')->toBeFile()
        ->and($themeDirectory . '/phpunit.xml.dist')->toBeFile()
        ->and($lintExitCode)->toBe(0)
        ->and($manifest['kind'])->toBe('theme')
        ->and($manifest['themeKey'])->toBe('equidynamics')
        ->and($manifest['displayName'])->toBe('Ben\'s "Launch" Theme')
        ->and($manifest['extends'])->toBe('default')
        ->and($manifest['visibility'])->toBe('support')
        ->and($manifest['capabilities'])->toBe(['frontend-rendering', 'tailwind-assets'])
        ->and($manifest['providers']['runtime'])->toBe(['App\\EquidynamicsTheme\\EquidynamicsThemeServiceProvider'])
        ->and($composer['extra']['laravel']['providers'])->toBe(['App\\EquidynamicsTheme\\EquidynamicsThemeServiceProvider'])
        ->and($composer['require'])->toHaveKey('vendor/starter-theme')
        ->and($composer['require-dev'])->toHaveKeys(['orchestra/testbench', 'pestphp/pest', 'pestphp/pest-plugin-laravel'])
        ->and($composer['scripts']['test'])->toBe('pest');

    $footer = Blade::render((string) file_get_contents($footerViewPath), [
        'footerMenuItems' => [(object) ['label' => '<script>Menu label</script>', 'data' => ['url' => 'javascript:alert(1)']]],
    ]);
    expect($footer)->toContain('equidynamics-footer', '&lt;script&gt;Menu label&lt;/script&gt;')
        ->not->toContain('<script>')->not->toContain('javascript:')->not->toContain('data-capell-edit')->not->toContain('wire:')->not->toContain('signed');

    require $providerPath;
    $providerClass = $manifest['providers']['runtime'][0];
    throw_unless(is_string($providerClass) && is_subclass_of($providerClass, AbstractPackageServiceProvider::class), RuntimeException::class, 'Generated theme provider is not usable.');
    $provider = new $providerClass(app());
    CapellCore::registerPackage('app/equidynamics-theme', path: $themeDirectory);
    $provider->packageBooted();
    $definition = resolve(ThemeRegistry::class)->definition('equidynamics');
    expect($definition->name)->toBe('Ben\'s "Launch" Theme')
        ->and($definition->frontendBuildAssets()?->cssSource)->toBe('resources/css/theme.css')
        ->and($definition->frontendBuildAssets()?->condition)->toBe('theme-css:equidynamics');
    $imports = CapellCore::getVendorAssetsForType(VendorAssetEnum::TailwindImport);
    expect($imports->contains(fn ($asset): bool => $asset->packageName === 'app/equidynamics-theme' && $asset->condition === 'theme-css:equidynamics'))->toBeTrue();

    ExtensionTestHarness::forPath($themeDirectory)
        ->assertManifestValid()
        ->assertThemeManifest('equidynamics')
        ->assertThemeUsesSafeAssetUrls()
        ->assertPublicOutputRules();

    expect(AuditExtensionContractsAction::run($themeDirectory))->toBe([]);
});

it('gives a scaffolded theme a test that fails when its layout prints a page id', function (): void {
    $packagesDirectory = sys_get_temp_dir() . '/capell-make-theme-' . bin2hex(random_bytes(6));
    mkdir($packagesDirectory, 0755, true);

    artisanCommand('capell:make-theme', [
        'theme' => 'leaky',
        '--package' => 'app/leaky-theme',
        '--path' => $packagesDirectory,
        '--local' => true,
        '--scaffold-only' => true,
    ])->assertExitCode(Command::SUCCESS);

    $themeDirectory = $packagesDirectory . '/leaky-theme';
    $layout = $themeDirectory . '/resources/views/components/footer/index.blade.php';
    $original = (string) file_get_contents($layout);

    expect((string) file_get_contents($themeDirectory . '/tests/Feature/ThemeContractTest.php'))
        ->toContain('->assertPublicOutputRules();')
        ->toContain('https://docs.capell.app/core/frontend/public-output-rules/');

    file_put_contents($layout, $original . '<span>{{ $page->id }}</span>' . PHP_EOL);

    expect(fn (): ExtensionTestHarness => ExtensionTestHarness::forPath($themeDirectory)->assertPublicOutputRules())
        ->toThrow(AssertionError::class, 'record-details: resources/views/components/footer/index.blade.php prints a record key: {{ $page->id }}');

    file_put_contents($layout, $original);

    ExtensionTestHarness::forPath($themeDirectory)->assertPublicOutputRules();
    $this->addToAssertionCount(1);
});

it('supports the colon-namespaced theme generator alias', function (): void {
    $packagesDirectory = sys_get_temp_dir() . '/capell-make-theme-alias-' . bin2hex(random_bytes(6));
    mkdir($packagesDirectory, 0755, true);

    artisanCommand('capell:make:theme', [
        'theme' => 'alias-theme',
        '--scaffold-only' => true,
        '--path' => $packagesDirectory,
    ])->assertExitCode(Command::SUCCESS);

    expect($packagesDirectory . '/alias-theme-theme/capell.json')->toBeFile();
});

it('rejects unsafe parent theme keys', function (): void {
    $packagesDirectory = sys_get_temp_dir() . '/capell-make-theme-bad-extends-' . bin2hex(random_bytes(6));
    mkdir($packagesDirectory, 0755, true);

    artisanCommand('capell:make-theme', [
        'theme' => 'equidynamics',
        '--scaffold-only' => true,
        '--path' => $packagesDirectory,
        '--extends' => 'Default Theme',
    ])
        ->expectsOutputToContain('The parent theme key must use lowercase letters, numbers, and hyphens.')
        ->assertExitCode(Command::FAILURE);
});

it('rejects unsafe theme keys and target paths', function (array $arguments, string $message): void {
    artisanCommand('capell:make-theme', $arguments)
        ->expectsOutputToContain($message)
        ->assertExitCode(Command::FAILURE);
})->with([
    'bad theme key' => [[
        'theme' => 'EquiDynamics',
        '--scaffold-only' => true,
        '--path' => sys_get_temp_dir(),
    ], 'lowercase letters'],
    'bad path' => [[
        'theme' => 'equidynamics',
        '--scaffold-only' => true,
        '--path' => '../outside',
    ], 'Missing or unsafe path'],
]);

function themeScaffoldReadme(array $arguments, ?string $projectRoot = null): string
{
    $projectRoot ??= sys_get_temp_dir() . '/capell-make-theme-project-' . bin2hex(random_bytes(6));
    mkdir($projectRoot, 0755, true);
    $originalDirectory = getcwd();
    $originalBase = app()->basePath();
    throw_if($originalDirectory === false, RuntimeException::class, 'Unable to resolve the working directory.');
    chdir($projectRoot);
    app()->setBasePath($projectRoot);

    try {
        artisanCommand('capell:make-theme', [...$arguments, '--scaffold-only' => true])->assertExitCode(Command::SUCCESS);
    } finally {
        app()->setBasePath($originalBase);
        chdir($originalDirectory);
    }

    $path = ($arguments['--path'] ?? 'packages');
    $path = str_starts_with((string) $path, '/') ? (string) $path : realpath($projectRoot) . '/' . $path;

    $readmes = glob($path . '/*/README.md');
    throw_if($readmes === false || $readmes === [], RuntimeException::class, 'The scaffold README was not created.');

    return (string) file_get_contents($readmes[0]);
}

it('explains that a project-local scaffold registers without an install record', function (): void {
    $readme = themeScaffoldReadme(['theme' => 'equidynamics', '--local' => true]);

    expect(preg_replace('/\s+/', ' ', $readme))->toContain('registers its runtime unconditionally')
        ->not->toContain('registers only after');
});

it('explains that a package scaffold registers only once the package is installed', function (): void {
    $readme = themeScaffoldReadme(['theme' => 'equidynamics']);

    expect(preg_replace('/\s+/', ' ', $readme))->toContain('registers only after')
        ->not->toContain('registers its runtime unconditionally');
});

it('points the generated repository and doctor instructions at the created theme directory', function (string $path, string $expectedDirectory): void {
    $readme = themeScaffoldReadme(['theme' => 'equidynamics', '--path' => $path]);

    expect($readme)->toContain('"url": "' . $expectedDirectory . '"')
        ->toContain('capell:theme:doctor equidynamics --path=' . $expectedDirectory)
        ->not->toContain('packages/*');
})->with([
    'default parent' => ['packages', 'packages/equidynamics-theme'],
    'custom relative parent' => ['themes/client', 'themes/client/equidynamics-theme'],
]);

it('quotes shell-significant characters in a generated doctor path', function (): void {
    $readme = themeScaffoldReadme(['theme' => 'equidynamics', '--path' => 'client themes']);

    expect($readme)->toContain("--path='client themes/equidynamics-theme'")
        ->toContain('"url": "client themes/equidynamics-theme"');
});

it('uses the real directory when the package name differs from the theme key', function (): void {
    $readme = themeScaffoldReadme(['theme' => 'equidynamics', '--package' => 'acme/client_theme.v2']);

    expect($readme)->toContain('--path=packages/client_theme.v2');
});

it('warns when an absolute scaffold path lies outside the project', function (): void {
    $outside = sys_get_temp_dir() . '/capell-make-theme-outside-' . bin2hex(random_bytes(6));
    mkdir($outside, 0755, true);
    $readme = themeScaffoldReadme(['theme' => 'equidynamics', '--path' => $outside]);

    expect($readme)->toContain($outside . '/equidynamics-theme')
        ->toContain('outside this project');
});

it('builds a scaffolded theme on the package that declares the default-theme role', function (): void {
    $packagesDirectory = sys_get_temp_dir() . '/capell-make-theme-role-' . bin2hex(random_bytes(6));
    mkdir($packagesDirectory, 0755, true);

    artisanCommand('capell:make-theme', [
        'theme' => 'rolebased',
        '--scaffold-only' => true,
        '--package' => 'app/rolebased-theme',
        '--path' => $packagesDirectory,
        '--local' => true,
    ])->assertExitCode(Command::SUCCESS);

    $manifest = json_decode((string) file_get_contents($packagesDirectory . '/rolebased-theme/capell.json'), true, flags: JSON_THROW_ON_ERROR);
    $composer = json_decode((string) file_get_contents($packagesDirectory . '/rolebased-theme/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($manifest['dependencies']['requires'])->toContain('vendor/starter-theme')
        ->and($composer['require'])->toHaveKey('vendor/starter-theme')
        ->not->toHaveKey('capell-app/theme-foundation');
});

it('builds a scaffolded theme on the bundled foundation default theme when no catalogue is readable', function (): void {
    CapellCore::clearPackages();
    bindCachedCatalogue([]);
    $bundledDefault = BundledFoundationCatalogue::entries()
        ->first(fn (array $entry): bool => in_array(PackageRole::DefaultTheme->value, $entry['roles'] ?? [], true));
    assert(is_array($bundledDefault) && is_string($bundledDefault['name'] ?? null));
    $packagesDirectory = sys_get_temp_dir() . '/capell-make-theme-bundled-' . bin2hex(random_bytes(6));
    mkdir($packagesDirectory, 0755, true);

    artisanCommand('capell:make-theme', [
        'theme' => 'offline',
        '--scaffold-only' => true,
        '--package' => 'app/offline-theme',
        '--path' => $packagesDirectory,
        '--local' => true,
    ])->assertExitCode(Command::SUCCESS);

    $composer = json_decode((string) file_get_contents($packagesDirectory . '/offline-theme/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($composer['require'])->toHaveKey($bundledDefault['name']);
});

it('prints the commands that take a new theme from files to a usable theme', function (): void {
    $workbench = sys_get_temp_dir() . '/capell-make-theme-steps-' . bin2hex(random_bytes(6));
    mkdir($workbench, 0755, true);

    artisanCommand('capell:make:theme', [
        'theme' => 'equidynamics',
        '--scaffold-only' => true,
        '--path' => $workbench,
        '--local' => true,
    ])
        ->expectsOutputToContain('Next steps:')
        ->expectsOutputToContain('composer config repositories.equidynamics-theme path ' . $workbench . '/equidynamics-theme')
        ->expectsOutputToContain('composer require app/equidynamics-theme:@dev')
        ->expectsOutputToContain('php artisan capell:theme:doctor equidynamics --path=' . $workbench . '/equidynamics-theme')
        ->expectsOutputToContain('php artisan capell:extension-install app/equidynamics-theme')
        ->assertExitCode(Command::SUCCESS);
});

/**
 * Each step's position in the text, so the test can show they run in order.
 *
 * @param  list<string>  $steps
 * @return list<int|false>
 */
function themeStepPositions(string $text, array $steps): array
{
    return array_map(fn (string $step): int|false => strpos($text, $step), $steps);
}

it("lists a package theme's steps so it is installed before its stylesheet is generated and it is checked", function (): void {
    // Without --local the theme registers only once it is installed, so a stylesheet
    // generated or a doctor run before the install cannot see it.
    $workbench = sys_get_temp_dir() . '/capell-make-theme-order-' . bin2hex(random_bytes(6));
    mkdir($workbench, 0755, true);
    Artisan::call('capell:make:theme', ['theme' => 'equidynamics', '--path' => $workbench, '--scaffold-only' => true]);
    $printed = Artisan::output();
    $readme = (string) file_get_contents($workbench . '/equidynamics-theme/README.md');
    $order = ['capell:package-cache:clear', 'capell:extension-install app/equidynamics-theme', 'capell:frontend-tailwind-assets', 'capell:theme:doctor equidynamics'];

    foreach (['printed steps' => $printed, 'README' => $readme] as $source => $text) {
        $positions = themeStepPositions($text, $order);

        expect($positions)->not->toContain(false)
            ->and($positions)->toBe(collect($positions)->sort()->values()->all(), $source . ' runs the steps out of order')
            // A path repository outside a Git checkout has no 1.x branch for Composer to resolve.
            ->and($text)->not->toContain('1.x-dev');
    }

    expect($printed)->toContain('composer require app/equidynamics-theme:@dev')
        ->and($readme)->toContain('"app/equidynamics-theme": "@dev"');
});

it('sets the new theme up in one command: adds it, installs it, builds its styles and checks it', function (): void {
    $workbench = sys_get_temp_dir() . '/capell-make-theme-setup-' . bin2hex(random_bytes(6));
    mkdir($workbench, 0755, true);
    $directory = $workbench . '/launch-theme';
    $processes = FakeProcessFactory::bind();

    artisanCommand('capell:make:theme', ['theme' => 'launch', '--path' => $workbench])
        ->expectsOutputToContain('Launch is installed and is the live theme of the default site.')
        ->expectsOutputToContain('Edit the footer view and stylesheet in ' . $directory . '/resources')
        ->assertExitCode(Command::SUCCESS);

    $commands = array_map(
        static fn (array $argv): string => implode(' ', $argv[0] === 'composer' ? $argv : array_slice($argv, (int) array_search('artisan', $argv, true) + 1)),
        $processes->commands(),
    );

    expect($commands)->toBe([
        'composer config repositories.launch-theme path ' . $directory . ' --no-interaction',
        'composer require app/launch-theme:@dev --no-interaction',
        'capell:package-cache:clear --no-interaction',
        'capell:extension-install app/launch-theme --no-interaction',
        'capell:theme:activate launch --default-site --default --no-interaction',
        'capell:frontend-tailwind-assets --no-interaction',
        'capell:frontend-after-install --apply --no-interaction',
        'capell:theme:doctor launch --path=' . $directory . ' --no-interaction',
    ]);
});

it('stops at the first failed setup step and lists the steps still to run', function (): void {
    $workbench = sys_get_temp_dir() . '/capell-make-theme-setup-fail-' . bin2hex(random_bytes(6));
    mkdir($workbench, 0755, true);
    $processes = FakeProcessFactory::bind();
    $processes->push(exitCode: 0);
    $processes->push(exitCode: 1, output: 'Could not find package app/launch-theme.');

    artisanCommand('capell:make:theme', ['theme' => 'launch', '--path' => $workbench])
        ->expectsOutputToContain('this step failed: composer require app/launch-theme:@dev')
        ->expectsOutputToContain('php artisan capell:extension-install app/launch-theme')
        ->doesntExpectOutputToContain('is installed and is the live theme')
        ->assertExitCode(Command::FAILURE);

    expect($processes->commands())->toHaveCount(2);
});

it('writes one selectable json preset and runs no composer commands when only a name is given', function (): void {
    $key = 'studio-north-' . bin2hex(random_bytes(4));
    $path = resource_path('capell/presets/' . $key . '.json');
    app()->bind(ProcessFactoryInterface::class, static fn (): never => throw new LogicException('A preset needs no Composer step.'));

    try {
        artisanCommand('capell:make:theme', ['theme' => $key])->assertExitCode(Command::SUCCESS);

        expect($path)->toBeFile();

        $registry = new ThemeRegistry;
        $registry->register(new ThemeDefinitionData(
            key: 'default',
            name: 'Foundation',
            description: '',
            package: 'capell-app/theme-foundation',
            previewImage: '',
            tags: [],
            bestFit: [],
            presets: [],
        ));

        expect($registry->definition('default')->presetOrFail($key)->values)->toHaveKey('primaryColor');

        artisanCommand('capell:make:theme', ['theme' => $key])->assertExitCode(Command::FAILURE);
    } finally {
        @unlink($path);
    }
});
