<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\FilamentShieldServiceProvider;
use Capell\Core\Actions\AfterInstallPackageAction;
use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Data\PackageData;
use Capell\Core\Data\Rendering\Assets\FrontendResourceContributionData;
use Capell\Core\Data\Rendering\Assets\FrontendResourceData;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Install\InstallPlan;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Support\Install\InstallStepExecutor;
use Capell\Core\Support\Install\NullProgressReporter;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Frontend\Actions\IntegrateViteInputsAction;
use Capell\Frontend\Actions\PrepareFrontendInstallationAction;
use Capell\Frontend\Actions\PrepareFrontendPackageAction;
use Capell\Frontend\Actions\ResolveFrontendResourcePlanAction;
use Capell\Frontend\Contracts\FrontendOutputCacheInvalidator;
use Capell\Frontend\Contracts\StaticErrorPageStore;
use Capell\Frontend\Data\Assets\FrontendPackageDependencyData;
use Capell\Frontend\Data\Assets\ResolvedFrontendResourceData;
use Capell\Frontend\Data\Assets\ViteResourceSourceData;
use Capell\Frontend\Enums\FrontendPackageDependencyType;
use Capell\Frontend\Exceptions\FrontendResourcePlanException;
use Capell\Frontend\Support\Assets\FrontendPackageDependencyRegistry;
use Capell\Frontend\Support\Assets\FrontendViteInputRegistry;
use Capell\Frontend\Support\Error\ErrorPageFallbackManifestStore;
use Capell\Frontend\Support\Error\ErrorPageManifestStore;
use Capell\Frontend\Tests\Support\RecordingStaticErrorPageStore;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\ScriptFixture;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process as NativeProcess;

beforeEach(function (): void {
    $this->packageJsonPath = base_path('package.json');
    $this->originalPackageJson = File::exists($this->packageJsonPath) ? File::get($this->packageJsonPath) : null;
    File::put($this->packageJsonPath, json_encode(['private' => true, 'scripts' => ['build' => 'vite build']], JSON_THROW_ON_ERROR));
    $this->viteConfigPath = base_path('vite.config.js');
    $this->originalViteConfig = File::exists($this->viteConfigPath) ? File::get($this->viteConfigPath) : null;
    $this->generatedAsset = base_path('resources/css/capell-test/frontend.css');
    $this->generatedManifest = base_path('bootstrap/cache/capell-vite-inputs.json');
    File::delete($this->generatedManifest);
    app()->instance(FrontendPackageDependencyRegistry::class, new FrontendPackageDependencyRegistry);
    app()->instance(FrontendViteInputRegistry::class, new FrontendViteInputRegistry);
    bindFrontendPlanGenerator($this->generatedAsset);
});

afterEach(function (): void {
    if ($this->originalPackageJson === null) {
        File::delete($this->packageJsonPath);
    } else {
        File::put($this->packageJsonPath, $this->originalPackageJson);
    }

    if ($this->originalViteConfig === null) {
        File::delete($this->viteConfigPath);
    } else {
        File::put($this->viteConfigPath, $this->originalViteConfig);
    }

    File::deleteDirectory(dirname($this->generatedAsset));
    File::delete($this->generatedManifest);
});

it('prints a deterministic report and makes no changes non-interactively without apply', function (): void {
    File::put($this->viteConfigPath, viteConfigWithCapellInputs());
    Process::fake();

    $exit = Artisan::call('capell:frontend-after-install', ['--no-interaction' => true]);
    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and($output)->toContain('Frontend installation plan:')
        ->and($output)->toContain('- Package manager: npm')
        ->and($output)->toContain('- Generated Vite inputs: resources/css/capell/frontend.css')
        ->and($output)->toContain('- Build command: npm run build')
        ->and($output)->toContain('Report only')
        ->and(File::exists($this->generatedAsset))->toBeFalse()
        ->and(File::exists($this->generatedManifest))->toBeFalse();
    Process::assertNothingRan();
});

it('prints usable Vite remediation and refuses apply when integration is missing', function (): void {
    File::put($this->viteConfigPath, "export default { input: ['resources/js/app.js'] }");
    Process::fake();

    $before = File::get($this->viteConfigPath);
    $exit = Artisan::call('capell:frontend-after-install', [
        '--no-interaction' => true,
        '--apply' => true,
    ]);
    $output = Artisan::output();

    expect($exit)->toBe(1)
        ->and(File::get($this->viteConfigPath))->toBe($before);
    $lines = array_values(array_filter(explode("\n", $output), static fn (string $line): bool => str_starts_with(trim($line), 'import ') || str_starts_with(trim($line), 'input:')));
    expect($lines)->toHaveCount(2);
    $fixture = new ScriptFixture;
    try {
        $fixture->write('vendor/capell-app/frontend/resources/js/capell-vite-inputs.js', File::get(__DIR__ . '/../../../resources/js/capell-vite-inputs.js'));
        $fixture->write('package.json', '{"type":"module"}');
        $fixture->write('bootstrap/cache/capell-vite-inputs.json', '{"inputs":["resources/js/gallery.js"]}');
        $fixture->write('remediation.mjs', $lines[0] . "\nconsole.log(JSON.stringify({" . $lines[1] . '}));');
        $process = new NativeProcess(['node', 'remediation.mjs'], $fixture->root);
        $process->mustRun();
        expect(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe(['input' => ['resources/js/gallery.js']]);
    } finally {
        $fixture->close();
    }

    Process::assertNothingRan();
});

it('applies separate dependency commands generates the input manifest and builds when explicitly requested', function (): void {
    File::put($this->viteConfigPath, viteConfigWithCapellInputs());
    $registry = resolve(FrontendPackageDependencyRegistry::class);
    $registry->register(new FrontendPackageDependencyData('swiper', '^12.0.0', FrontendPackageDependencyType::Runtime, 'capell-app/gallery'));
    $registry->register(new FrontendPackageDependencyData('vite-plugin-example', '^2.0.0', FrontendPackageDependencyType::Development, 'capell-app/gallery'));

    resolve(FrontendViteInputRegistry::class)->register('vendor/capell-app/gallery/resources/js/gallery.js', 'capell-app/gallery');
    Process::fake(fn () => Process::result(output: 'process output'));

    $exit = Artisan::call('capell:frontend-after-install', [
        '--no-interaction' => true,
        '--apply' => true,
    ]);

    expect($exit)->toBe(0)
        ->and(File::exists($this->generatedAsset))->toBeTrue()
        ->and(json_decode(File::get($this->generatedManifest), true, flags: JSON_THROW_ON_ERROR))->toBe([
            'inputs' => [
                'resources/css/capell-test/frontend.css',
                'vendor/capell-app/gallery/resources/js/gallery.js',
            ],
        ]);
    // A minute is what a process gets unasked, and too short for these.
    Process::assertRan(fn ($process): bool => $process->command === ['npm', 'install', 'swiper@^12.0.0']
        && $process->timeout > 60
        && $process->path === base_path());
    Process::assertRan(fn ($process): bool => $process->command === ['npm', 'install', '--save-dev', 'vite-plugin-example@^2.0.0']
        && $process->timeout > 60
        && $process->path === base_path());
    Process::assertRan(fn ($process): bool => $process->command === ['npm', 'run', 'build']
        && $process->timeout > 60
        && $process->path === base_path());
});

it('installs declared dependencies before building when the plan has nothing to add and node_modules is missing', function (): void {
    File::put($this->viteConfigPath, viteConfigWithCapellInputs());
    $modules = base_path('node_modules');
    $parked = $modules . '.parked-by-test';
    $hadModules = file_exists($modules) || is_link($modules);
    if ($hadModules) {
        rename($modules, $parked);
    }

    Process::fake(fn () => Process::result(output: 'process output'));

    try {
        $exit = Artisan::call('capell:frontend-after-install', [
            '--no-interaction' => true,
            '--apply' => true,
        ]);
    } finally {
        if ($hadModules) {
            rename($parked, $modules);
        }
    }

    expect($exit)->toBe(0);
    Process::assertRan(fn ($process): bool => $process->command === ['npm', 'install'] && $process->path === base_path());
    Process::assertRan(fn ($process): bool => $process->command === ['npm', 'run', 'build']);
});

it('requires interactive confirmation before applying the printed plan', function (): void {
    File::put($this->viteConfigPath, viteConfigWithCapellInputs());
    Process::fake();

    artisanCommand('capell:frontend-after-install')
        ->expectsConfirmation('Apply this frontend installation plan?', 'no')
        ->expectsOutputToContain('Frontend installation plan was not applied.')
        ->assertExitCode(0);

    expect(File::exists($this->generatedAsset))->toBeFalse();
    Process::assertNothingRan();
});

it('applies the plan without asking for confirmation when apply is given in an interactive terminal', function (): void {
    File::put($this->viteConfigPath, viteConfigWithCapellInputs());
    Process::fake(fn () => Process::result(output: 'process output'));

    artisanCommand('capell:frontend-after-install', ['--apply' => true])
        ->expectsOutputToContain('Capell frontend installation plan applied successfully.')
        ->assertExitCode(0);

    expect(File::exists($this->generatedAsset))->toBeTrue();
    Process::assertRan(fn ($process): bool => $process->command === ['npm', 'run', 'build']);
});

it('uses the finished styles when the package manager is not installed, and says so', function (bool $ownBuild, ?string $viteInput, int $exitCode, string $message): void {
    File::put($this->viteConfigPath, viteConfigWithCapellInputs());

    if ($viteInput !== null) {
        resolve(FrontendViteInputRegistry::class)->register($viteInput, 'vendor/stand-in');
    }

    $manifest = public_path('build/manifest.json');
    $kept = File::exists(public_path('build')) ? public_path('build') . '-kept-by-test' : null;
    $kept === null || File::moveDirectory(public_path('build'), $kept);

    if ($ownBuild) {
        File::ensureDirectoryExists(dirname($manifest));
        File::put($manifest, '{"own":{"file":"own.css"}}');
    }

    Process::fake(['*' => Process::result(errorOutput: 'npm: not found', exitCode: 127)]);
    $path = getenv('PATH');
    putenv('PATH=' . storage_path('framework'));

    try {
        $exit = Artisan::call('capell:frontend-after-install', ['--no-interaction' => true, '--apply' => true]);
        $output = Artisan::output();
        $written = File::exists($manifest) ? File::get($manifest) : '';
    } finally {
        putenv('PATH=' . $path);
        File::deleteDirectory(public_path('build'));
        $kept === null || File::moveDirectory($kept, public_path('build'));
    }

    expect($exit)->toBe($exitCode)
        ->and($output)->toContain($message)->not->toContain('run npm install')
        ->and(str_contains($written, '"own"'))->toBe($ownBuild)
        ->and(str_contains($written, 'resources/css/capell/frontend.css'))->toBe($exitCode === 0);
})->with([
    'a site without a build' => [false, null, 0, 'npm is not installed, so this site uses the finished styles'],
    'a site with its own build' => [true, null, 1, 'this site builds its own styles, so nothing was replaced'],
    'an extension that needs a build' => [false, 'resources/js/stand-in.js', 1, 'an extension brings files that need a build: resources/js/stand-in.js'],
]);

it('gives a new site its error pages once its styles are there, with nothing alarming in the log before', function (string $environment, bool $hasAnotherBuild, bool $inPieces): void {
    File::put($this->viteConfigPath, viteConfigWithCapellInputs());
    $store = new RecordingStaticErrorPageStore;
    app()->instance(StaticErrorPageStore::class, $store);
    // The theme of a new site links the site's own stylesheet, which only a build makes.
    app()->instance(ThemePreviewRendererInterface::class, new class implements ThemePreviewRendererInterface
    {
        public function render(Theme $theme, Site $site, Page $page, ?Language $language = null, ?SiteDomain $siteDomain = null): Response
        {
            $plan = ResolveFrontendResourcePlanAction::run([new FrontendResourceContributionData(FrontendResourceData::style(
                'capell-app/theme:site',
                'capell-app/theme',
                new ViteResourceSourceData('resources/css/capell/frontend.css'),
            ))]);
            $links = array_map(static fn (ResolvedFrontendResourceData $style): string => '<link rel="stylesheet" href="' . $style->url . '">', $plan->headResources);

            return new Response(implode('', $links) . '<h1>' . $page->translation?->title . '</h1>');
        }
    });
    File::delete([resolve(ErrorPageManifestStore::class)->path(), resolve(ErrorPageFallbackManifestStore::class)->path()]);

    $kept = File::exists(public_path('build')) ? public_path('build') . '-kept-by-test' : null;
    $kept === null || File::moveDirectory(public_path('build'), $kept);

    if ($hasAnotherBuild) {
        File::ensureDirectoryExists(public_path('build'));
        File::put(public_path('build/manifest.json'), '{"resources/css/app.css": {"file": "assets/app.css"}}');
    }

    // A site with a build of its own builds again; one without npm takes the finished styles.
    Process::fake(function (PendingProcess $process) use ($hasAnotherBuild): FakeProcessResult {
        if (! $hasAnotherBuild) {
            return Process::result(errorOutput: 'npm: not found', exitCode: 127);
        }

        if ($process->command === ['npm', 'run', 'build']) {
            File::put(public_path('build/manifest.json'), '{"resources/css/capell/frontend.css": {"file": "assets/frontend.css"}}');
        }

        return Process::result();
    });
    $path = getenv('PATH');
    $hasAnotherBuild || putenv('PATH=' . storage_path('framework'));
    $previousEnvironment = app()->environment();
    app()->detectEnvironment(static fn (): string => $environment);

    $alarms = [];
    Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$alarms): void {
        if (! in_array($entry->level, ['debug', 'info'], true)) {
            $alarms[] = $entry->message;
        }
    });

    try {
        $language = Language::factory()->english()->create();
        SiteDomain::factory()->state(['scheme' => 'https', 'domain' => 'example.test', 'path' => null, 'language_id' => $language->id])->create();
        $storedBeforeTheStyles = $store->files;

        $exit = Artisan::call('capell:frontend-after-install', ['--no-interaction' => true, '--apply' => true, '--without-error-pages' => $inPieces]);
        if ($inPieces) {
            // The installer has each piece done by a process of its own.
            $storedBeforeTheStyles = $store->files;
            Artisan::call('capell:generate-error-pages', ['--records-only' => true]);
            Artisan::call('capell:generate-error-pages', ['--after-build' => true]);
        }
    } finally {
        app()->detectEnvironment(static fn (): string => $previousEnvironment);
        putenv('PATH=' . $path);
        File::deleteDirectory(public_path('build'));
        $kept === null || File::moveDirectory($kept, public_path('build'));
        File::delete([resolve(ErrorPageManifestStore::class)->path(), resolve(ErrorPageFallbackManifestStore::class)->path()]);
    }

    expect($exit)->toBe(0)
        ->and($alarms)->toBe([])
        ->and($storedBeforeTheStyles)->toBe([]);

    foreach (['404', '500', '503'] as $status) {
        $page = collect($store->files)->first(static fn (string $html, string $file): bool => str_ends_with($file, '/' . $status . '/index.html'));

        expect($page)->toBeString()->toContain('rel="stylesheet"');
    }
})->with(['local', 'production'])->with(['no build yet' => false, 'a build from before Capell' => true])->with(['in one go' => false, 'in pieces' => true]);

it('returns package-manager failure output unchanged and adds separate remediation', function (): void {
    File::put($this->viteConfigPath, viteConfigWithCapellInputs());
    resolve(FrontendPackageDependencyRegistry::class)->register(new FrontendPackageDependencyData('swiper', '^12.0.0', FrontendPackageDependencyType::Runtime, 'capell-app/gallery'));
    Process::fake(fn () => Process::result(output: "native stdout\n", errorOutput: "native stderr\n", exitCode: 1));

    $exit = Artisan::call('capell:frontend-after-install', [
        '--no-interaction' => true,
        '--apply' => true,
    ]);
    $output = Artisan::output();

    expect($exit)->toBe(1)
        ->and($output)->toContain("native stdout\n")
        ->and($output)->toContain("native stderr\n")
        ->and($output)->toContain('Capell remediation:');
});

function bindFrontendPlanGenerator(string $assetPath): void
{
    app()->bind('capell.tailwind.generator', fn (): object => new readonly class($assetPath)
    {
        public function __construct(private string $assetPath) {}

        public function generate(?string $overridePath = null): array
        {
            $path = $overridePath ?? $this->assetPath;
            File::ensureDirectoryExists(dirname($path));
            File::put($path, '/* generated */');

            return [$path];
        }
    });
}

function viteConfigWithCapellInputs(): string
{
    return <<<'JS'
import { capellViteInputs } from './vendor/capell-app/frontend/resources/js/capell-vite-inputs.js'

export default { input: [...capellViteInputs(), 'resources/js/app.js'] }
JS;
}

it('executes the manifest frontend hook from the install plan without starting Node', function (): void {
    app()->register(FilamentShieldServiceProvider::class);
    File::put($this->viteConfigPath, viteConfigWithCapellInputs());
    resolve(FrontendPackageDependencyRegistry::class)->register(new FrontendPackageDependencyData('swiper', '^12.0.0', FrontendPackageDependencyType::Runtime, 'capell-app/gallery'));
    resolve(FrontendViteInputRegistry::class)->register('vendor/capell-app/gallery/resources/js/gallery.js', 'capell-app/gallery');
    Process::fake();
    $package = new PackageData(
        name: 'capell-app/frontend',
        type: PackageTypeEnum::Package,
        installed: false,
        manifest: CapellManifestData::fromArray(json_decode(File::get(__DIR__ . '/../../../capell.json'), true, flags: JSON_THROW_ON_ERROR)),
    );
    CapellCore::partialMock()->shouldReceive('getPackages')->andReturn(collect([$package->name => $package]));
    CapellCore::shouldReceive('hasPackage')->with($package->name)->andReturn(true);
    CapellCore::shouldReceive('getPackage')->with($package->name)->andReturn($package);
    $input = new InstallInputData(siteUrl: 'https://example.test', packages: [$package->name], languages: ['en'], demoContent: false, cachesToClear: [], generateSitemap: false, generateStaticSite: false, rebuildResources: false);
    expect($package->getAfterInstallAction())->toBe(PrepareFrontendPackageAction::class);
    $key = InstallPlan::packageAfterInstallStepKey($package->name);
    expect(array_column(InstallPlan::build($input), 'key'))->toContain($key)->not->toContain(InstallPlan::STEP_REBUILD_RESOURCES);
    $state = new InstallRunState($input, new NullProgressReporter);
    $state->setResolvedUser(User::factory()->create());

    resolve(InstallStepExecutor::class)->execute($key, $state);
    AfterInstallPackageAction::run($package, allowLegacyCommand: false);
    expect(json_decode(File::get($this->packageJsonPath), true, flags: JSON_THROW_ON_ERROR)['dependencies'])->toBe(['swiper' => '^12.0.0'])
        ->and(File::exists($this->generatedAsset))->toBeTrue()
        ->and(json_decode(File::get($this->generatedManifest), true, flags: JSON_THROW_ON_ERROR)['inputs'])->toContain('vendor/capell-app/gallery/resources/js/gallery.js');
    Process::assertNothingRan();
});

it('prepares registered requirements idempotently while preserving application dependencies', function (): void {
    File::put($this->viteConfigPath, viteConfigWithCapellInputs());
    File::put($this->packageJsonPath, json_encode(['private' => true, 'devDependencies' => ['swiper' => '^12.1.0'], 'scripts' => ['build' => 'vite build']], JSON_THROW_ON_ERROR));
    resolve(FrontendPackageDependencyRegistry::class)->register(new FrontendPackageDependencyData('swiper', '^12.0.0', FrontendPackageDependencyType::Runtime, 'capell-app/gallery'));
    resolve(FrontendPackageDependencyRegistry::class)->register(new FrontendPackageDependencyData('vite-plugin-example', '^2.0.0', FrontendPackageDependencyType::Development, 'capell-app/gallery'));
    Process::fake();
    PrepareFrontendInstallationAction::run();
    $first = File::get($this->packageJsonPath);
    PrepareFrontendInstallationAction::run();
    expect(File::get($this->packageJsonPath))->toBe($first)
        ->and(json_decode($first, true, flags: JSON_THROW_ON_ERROR))->toBe(['private' => true, 'devDependencies' => ['swiper' => '^12.1.0', 'vite-plugin-example' => '^2.0.0'], 'scripts' => ['build' => 'vite build']]);
    Process::assertNothingRan();
});

it('propagates preparation failures through the typed browser lifecycle without Node or file changes', function (): void {
    File::put($this->viteConfigPath, 'export default {}');
    $before = File::get($this->packageJsonPath);
    Process::fake();
    $package = new PackageData(name: 'capell-app/frontend', type: PackageTypeEnum::Package, afterInstallAction: PrepareFrontendPackageAction::class);
    expect(fn () => AfterInstallPackageAction::run($package, allowLegacyCommand: false))->toThrow(FrontendResourcePlanException::class, 'Vite inputs are not integrated');
    expect(File::get($this->packageJsonPath))->toBe($before)->and(File::exists($this->generatedManifest))->toBeFalse();
    Process::assertNothingRan();
});

it('propagates an explicit production build failure and supports explicit development mode', function (): void {
    File::put($this->viteConfigPath, viteConfigWithCapellInputs());
    Process::fake(['*' => Process::result(errorOutput: 'vite compilation failed', exitCode: 1)]);
    expect(Artisan::call('capell:frontend-after-install', ['--no-interaction' => true, '--apply' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('vite compilation failed')->toContain('Capell remediation:');
    Process::fake();
    expect(Artisan::call('capell:frontend-after-install', ['--no-interaction' => true, '--apply' => true, '--dev' => true]))->toBe(0);
    Process::assertRan(fn ($process): bool => $process->command === ['npm', 'run', 'dev']);
});

it('preserves application JSON objects while preparing declared dependencies', function (): void {
    File::put($this->viteConfigPath, viteConfigWithCapellInputs());
    File::put($this->packageJsonPath, '{"private":true,"custom":{},"devDependencies":{}}');
    resolve(FrontendPackageDependencyRegistry::class)->register(new FrontendPackageDependencyData('swiper', '^12.0.0', FrontendPackageDependencyType::Runtime, 'capell-app/gallery'));
    PrepareFrontendInstallationAction::run();
    $package = json_decode(File::get($this->packageJsonPath), flags: JSON_THROW_ON_ERROR);
    expect($package->custom)->toBeInstanceOf(stdClass::class)->and($package->devDependencies)->toBeInstanceOf(stdClass::class);
});

it('propagates a failed host dependency manifest write before generating assets', function (): void {
    File::put($this->viteConfigPath, viteConfigWithCapellInputs());
    $files = Mockery::mock(Filesystem::class)->makePartial();
    $files->shouldReceive('put')->with($this->packageJsonPath, Mockery::type('string'))->once()->andReturn(false);
    $action = new PrepareFrontendInstallationAction($files);
    expect(function () use ($action): void {
        try {
            runBoundAction(PrepareFrontendInstallationAction::class, $action);
        } finally {
            expect(File::exists($this->generatedAsset))->toBeFalse();
        }
    })->toThrow(FrontendResourcePlanException::class, 'Unable to write');
});

it('prepares supported typed and ESM Vite configurations through the same discovery as integration', function (string $filename): void {
    File::delete($this->viteConfigPath);
    $path = base_path($filename);
    $before = File::exists($path) ? File::get($path) : null;
    File::put($path, viteConfigWithCapellInputs());
    Process::fake();
    try {
        expect(IntegrateViteInputsAction::run())->toBe($path);
        PrepareFrontendInstallationAction::run();
        expect(File::exists($this->generatedManifest))->toBeTrue();
        expect(Artisan::call('capell:frontend-after-install', ['--no-interaction' => true]))->toBe(0)
            ->and(Artisan::output())->toContain('Vite input integration: present');
        Process::assertNothingRan();
    } finally {
        if ($before === null) {
            File::delete($path);
        } else {
            File::put($path, $before);
        }
    }
})->with(['vite.config.ts', 'vite.config.mjs']);

it('propagates a real generated input write error through the Laravel exception gate', function (): void {
    File::put($this->viteConfigPath, viteConfigWithCapellInputs());
    File::ensureDirectoryExists($this->generatedManifest);
    Process::fake();
    try {
        expect(function (): void {
            PrepareFrontendInstallationAction::run();
        })->toThrow(ErrorException::class);
        Process::assertNothingRan();
    } finally {
        File::deleteDirectory($this->generatedManifest);
    }
});

it('prepares dependency groups for the declared manager without creating an npm lockfile', function (string $manager): void {
    File::put($this->viteConfigPath, viteConfigWithCapellInputs());
    File::put($this->packageJsonPath, json_encode(['packageManager' => $manager . '@1.0.0'], JSON_THROW_ON_ERROR));
    $npmLock = base_path('package-lock.json');
    $npmBefore = File::exists($npmLock) ? File::get($npmLock) : null;
    resolve(FrontendPackageDependencyRegistry::class)->register(new FrontendPackageDependencyData('swiper', '^12.0.0', FrontendPackageDependencyType::Runtime, 'capell-app/gallery'));
    resolve(FrontendPackageDependencyRegistry::class)->register(new FrontendPackageDependencyData('vite-plugin-example', '^2.0.0', FrontendPackageDependencyType::Development, 'capell-app/gallery'));
    Process::fake();
    PrepareFrontendInstallationAction::run();
    expect(json_decode(File::get($this->packageJsonPath), true, flags: JSON_THROW_ON_ERROR))->toBe(['packageManager' => $manager . '@1.0.0', 'dependencies' => ['swiper' => '^12.0.0'], 'devDependencies' => ['vite-plugin-example' => '^2.0.0']])
        ->and(File::exists($npmLock) ? File::get($npmLock) : null)->toBe($npmBefore);
    Process::assertNothingRan();
})->with(['pnpm', 'yarn', 'bun']);

it('installs a version the application pins exactly without loosening it', function (): void {
    File::put($this->viteConfigPath, viteConfigWithCapellInputs());
    File::put($this->packageJsonPath, json_encode(['devDependencies' => ['vite' => '8.3.5'], 'overrides' => ['vite' => '8.3.5']], JSON_THROW_ON_ERROR));
    resolve(FrontendPackageDependencyRegistry::class)->register(new FrontendPackageDependencyData('vite', '^8.0.0', FrontendPackageDependencyType::Development, 'capell-app/frontend'));
    resolve(FrontendPackageDependencyRegistry::class)->register(new FrontendPackageDependencyData('vite-plugin-example', '^2.0.0', FrontendPackageDependencyType::Development, 'capell-app/gallery'));
    Process::fake();

    expect(Artisan::call('capell:frontend-after-install', ['--no-interaction' => true, '--apply' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('- Exact versions: npm install --save-dev --save-exact vite@8.3.5');

    Process::assertRan(fn ($process): bool => $process->command === ['npm', 'install', '--save-dev', 'vite-plugin-example@^2.0.0']);
    Process::assertRan(fn ($process): bool => $process->command === ['npm', 'install', '--save-dev', '--save-exact', 'vite@8.3.5']);
});

describe('pages stored before a build', function (): void {
    beforeEach(function (): void {
        File::put($this->viteConfigPath, viteConfigWithCapellInputs());
        $this->originalPublicPath = public_path();
        $this->publicFiles = new ScriptFixture;
        app()->usePublicPath($this->publicFiles->root);
        $this->publicFiles->write('build/manifest.json', json_encode([
            'resources/css/app.css' => ['file' => 'assets/app-old.css', 'assets' => ['assets/font-old.woff2']],
            'resources/js/app.js' => ['file' => 'assets/app-old.js', 'css' => ['assets/chunk-old.css']],
        ], JSON_THROW_ON_ERROR));
        foreach (['app-old.css', 'font-old.woff2', 'app-old.js', 'chunk-old.css', 'app-older.css'] as $file) {
            $this->publicFiles->write('build/assets/' . $file, $file);
        }

        $this->invalidator = new class implements FrontendOutputCacheInvalidator
        {
            public int $calls = 0;

            #[Override]
            public function invalidateAll(): void
            {
                $this->calls++;
            }
        };
        app()->instance(FrontendOutputCacheInvalidator::class, $this->invalidator);
        // What Vite does: empty the build directory, then write the new files. Only the build can fail here.
        $this->build = function (int $exitCode): void {
            Process::fake(function ($process) use ($exitCode) {
                if ($process->command !== ['npm', 'run', 'build']) {
                    return Process::result();
                }

                File::deleteDirectory(public_path('build'));

                if ($exitCode === 0) {
                    $this->publicFiles->write('build/manifest.json', json_encode(['resources/css/app.css' => ['file' => 'assets/app-new.css']], JSON_THROW_ON_ERROR));
                    $this->publicFiles->write('build/assets/app-new.css', 'app-new.css');
                }

                return Process::result(exitCode: $exitCode);
            });
        };
    });

    afterEach(function (): void {
        app()->usePublicPath($this->originalPublicPath);
        $this->publicFiles->close();
    });

    it('refreshes them and keeps the files they still name', function (): void {
        ($this->build)(0);

        expect(Artisan::call('capell:frontend-after-install', ['--no-interaction' => true, '--apply' => true]))->toBe(0)
            ->and($this->invalidator->calls)->toBe(1)
            ->and(Cache::has('illuminate:queue:restart'))->toBeTrue()
            ->and(array_map(static fn (SplFileInfo $file): string => $file->getFilename(), File::files(public_path('build/assets'))))
            ->toBe(['app-new.css', 'app-old.css', 'app-old.js', 'chunk-old.css', 'font-old.woff2'])
            ->and(File::get(public_path('build/manifest.json')))->toContain('app-new.css')
            ->and(File::glob(storage_path('framework/capell-previous-build-*')))->toBe([]);
    });

    it('keeps the previous build in use when the new one fails', function (): void {
        ($this->build)(1);

        expect(Artisan::call('capell:frontend-after-install', ['--no-interaction' => true, '--apply' => true]))->toBe(1)
            ->and($this->invalidator->calls)->toBe(0)
            ->and(File::get(public_path('build/manifest.json')))->toContain('app-old.css')
            ->and(File::exists(public_path('build/assets/app-old.css')))->toBeTrue();
        Process::assertRan(fn ($process): bool => $process->command === ['npm', 'run', 'build']);
    });

    it('still builds where the stored pages cannot be reached', function (): void {
        ($this->build)(0);
        app()->instance(FrontendOutputCacheInvalidator::class, new class implements FrontendOutputCacheInvalidator
        {
            #[Override]
            public function invalidateAll(): void
            {
                throw new RuntimeException('no database here');
            }
        });

        expect(Artisan::call('capell:frontend-after-install', ['--no-interaction' => true, '--apply' => true]))->toBe(0)
            ->and(Artisan::output())->toContain('stored pages could not be refreshed: no database here');
    });
});
