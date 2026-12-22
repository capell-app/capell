<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->files = new Filesystem;
    $this->basePath = sys_get_temp_dir() . '/capell-provider-list-' . bin2hex(random_bytes(6));

    foreach (['app/Providers', 'bootstrap/cache', 'config', 'vendor/composer'] as $directory) {
        $this->files->ensureDirectoryExists($this->basePath . '/' . $directory);
    }

    $this->files->put($this->basePath . '/vendor/composer/installed.json', '{"packages":[]}');

    foreach (['SiteProvider', 'ExtraProvider'] as $class) {
        $this->files->put(
            $this->basePath . '/app/Providers/' . $class . '.php',
            '<?php namespace App\Providers; class ' . $class . ' extends \Illuminate\Support\ServiceProvider {}',
        );
    }
});

afterEach(function (): void {
    $this->files->deleteDirectory($this->basePath);
});

it('follows a condition in the provider list at each boot, not when the manifests were built', function (string $role): void {
    writeApplicationProviderList($this->basePath, 'array_merge([App\Providers\SiteProvider::class], getenv("EXTRA_PROVIDER") === "on" ? [App\Providers\ExtraProvider::class] : [])');

    foreach (['off' => 'on', 'on' => 'off'] as $whenBuilt => $whenBooted) {
        runApplicationProviderFixture($this->basePath, 'build', $role, ['EXTRA_PROVIDER' => $whenBuilt])->mustRun();

        expect(bootedApplicationProviders($this->basePath, $role, ['EXTRA_PROVIDER' => $whenBooted]))
            ->toBe($whenBooted === 'on' ? ['App\Providers\SiteProvider', 'App\Providers\ExtraProvider'] : ['App\Providers\SiteProvider']);
    }
})->with(['combined', 'public', 'authoring']);

it('boots and rebuilds after a package named in a class_exists condition is removed', function (): void {
    $packagePath = $this->basePath . '/app/OptionalPackageProvider.php';
    $this->files->put($packagePath, '<?php namespace App; class OptionalPackageProvider extends \Illuminate\Support\ServiceProvider {}');
    $this->files->put($this->basePath . '/app/Providers/OptionalProvider.php', '<?php namespace App\Providers; class OptionalProvider extends \App\OptionalPackageProvider {}');
    writeApplicationProviderList($this->basePath, 'array_merge([App\Providers\SiteProvider::class], class_exists(App\OptionalPackageProvider::class) ? [App\Providers\OptionalProvider::class] : [])');

    runApplicationProviderFixture($this->basePath, 'build', 'combined')->mustRun();
    expect(bootedApplicationProviders($this->basePath, 'combined'))->toContain('App\Providers\OptionalProvider');

    $this->files->delete($packagePath);

    expect(bootedApplicationProviders($this->basePath, 'combined'))->toBe(['App\Providers\SiteProvider']);
    runApplicationProviderFixture($this->basePath, 'build', 'combined')->mustRun();
});

it('leaves nothing out of date for new processes when a long-running process builds after an edit', function (string $role): void {
    writeApplicationProviderList($this->basePath, '[App\Providers\SiteProvider::class]');
    writeApplicationProviderList($this->basePath, '[App\Providers\ExtraProvider::class]', 'providers.next.php');

    // The process keeps the compiled file it booted with, as a worker without timestamp checks does.
    runApplicationProviderFixture($this->basePath, 'edit-and-build', $role)->mustRun();

    expect(bootedApplicationProviders($this->basePath, $role))->toBe(['App\Providers\ExtraProvider'])
        ->and((require $this->basePath . '/bootstrap/cache/capell-runtime/' . $role . '/services.php')['providers'])
        ->toContain('App\Providers\ExtraProvider')
        ->not->toContain('App\Providers\SiteProvider');
})->with(['combined', 'public', 'authoring']);

it('boots without application providers when the list file is missing, as Laravel does', function (): void {
    expect(bootedApplicationProviders($this->basePath, 'combined'))->toBe([]);
});

it('stops the boot when the list file is half-written', function (string $contents, string $message): void {
    $this->files->put($this->basePath . '/bootstrap/providers.php', $contents);
    $process = runApplicationProviderFixture($this->basePath, 'boot', 'combined');
    $process->run();

    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getOutput() . $process->getErrorOutput())->toContain($message);
})->with([
    'cut off part-way' => ['<?php return [', 'Parse error'],
    'empty' => ['', 'must return an array'],
]);

it('warns in Doctor only when the list was edited after the configuration was cached', function (): void {
    writeApplicationProviderList($this->basePath, '[App\Providers\SiteProvider::class]');
    $configuration = runApplicationProviderFixture($this->basePath, 'build', 'combined')->mustRun()->getOutput();
    $configuration = json_decode($configuration, true, 512, JSON_THROW_ON_ERROR)['configuration'];

    $doctor = fn (): array => json_decode(
        runApplicationProviderFixture($this->basePath, 'doctor', 'combined')->mustRun()->getOutput(),
        true,
        512,
        JSON_THROW_ON_ERROR,
    )['doctor'];
    $cachePath = $this->basePath . '/bootstrap/cache/capell-runtime/combined/config.php';
    $this->files->put($cachePath, '<?php return ' . var_export($configuration, true) . ';');

    expect($doctor())->outcome->toBe('passed');

    writeApplicationProviderList($this->basePath, '[App\Providers\SiteProvider::class, App\Providers\ExtraProvider::class]');

    expect($doctor())
        ->outcome->toBe('warning')
        ->severity->toBe('warning')
        ->remediation->toContain('config:clear');

    $this->files->delete($cachePath);

    expect($doctor())->outcome->toBe('passed');
});

it('does not warn in Doctor when the same process cached the configuration again after the edit', function (): void {
    $this->files->put($this->basePath . '/bootstrap/app.php', <<<'PHP'
        <?php
        $app = Illuminate\Foundation\Application::configure(basePath: dirname(__DIR__))->create();
        Capell\Core\Support\Runtime\RuntimeRoleBootstrap::configure($app);
        return $app;
        PHP);
    writeApplicationProviderList($this->basePath, '[App\Providers\SiteProvider::class]');
    writeApplicationProviderList($this->basePath, '[App\Providers\SiteProvider::class]', 'providers.next.php');
    runApplicationProviderFixture($this->basePath, 'build', 'combined')->mustRun();
    runApplicationProviderFixture($this->basePath, 'recache-doctor', 'combined')->mustRun();
    writeApplicationProviderList($this->basePath, '[App\Providers\SiteProvider::class, App\Providers\ExtraProvider::class]', 'providers.next.php');

    $output = runApplicationProviderFixture($this->basePath, 'recache-doctor', 'combined')->mustRun()->getOutput();

    expect(json_decode($output, true, 512, JSON_THROW_ON_ERROR)['doctor'])->outcome->toBe('passed')
        ->and(bootedApplicationProviders($this->basePath, 'combined'))->toContain('App\Providers\ExtraProvider');
});

it('deletes only the provider list copies an earlier version left when it builds', function (): void {
    writeApplicationProviderList($this->basePath, '[App\Providers\SiteProvider::class]');
    $runtimePath = $this->basePath . '/bootstrap/cache/capell-runtime';

    foreach (['combined', 'public', 'authoring', 'other'] as $directory) {
        $this->files->ensureDirectoryExists($runtimePath . '/' . $directory);
        $this->files->put($runtimePath . '/' . $directory . '/providers.php', '<?php return [];');
        $this->files->put($runtimePath . '/' . $directory . '/routes-v7.php', '<?php');
    }

    runApplicationProviderFixture($this->basePath, 'build', 'combined')->mustRun();

    foreach (['combined', 'public', 'authoring'] as $role) {
        expect($runtimePath . '/' . $role . '/providers.php')->not->toBeFile()
            ->and($runtimePath . '/' . $role . '/routes-v7.php')->toBeFile();
    }

    expect($runtimePath . '/other/providers.php')->toBeFile()
        ->and($this->basePath . '/bootstrap/providers.php')->toBeFile();
});

function writeApplicationProviderList(string $basePath, string $expression, string $file = 'providers.php'): void
{
    file_put_contents($basePath . '/bootstrap/' . $file, '<?php return ' . $expression . ';');
}

/** @param array<string, string> $environment */
function runApplicationProviderFixture(string $basePath, string $action, string $role, array $environment = []): Process
{
    $repositoryPath = dirname(__DIR__, 5);

    return new Process([
        PHP_BINARY,
        '-d', 'opcache.enable_cli=1',
        '-d', 'opcache.validate_timestamps=0',
        '-d', 'opcache.file_update_protection=0',
        $repositoryPath . '/tests/fixtures/RuntimeRole/boot-application.php',
        $basePath,
        $action,
    ], $repositoryPath, [
        'CAPELL_RUNTIME_ROLE' => $role,
        'CAPELL_TESTBENCH_RUNTIME_ROLE' => false,
        'APP_CONFIG_CACHE' => false,
        'APP_PACKAGES_CACHE' => false,
        'APP_SERVICES_CACHE' => false,
        'APP_ROUTES_CACHE' => false,
        'APP_EVENTS_CACHE' => false,
        'CAPELL_RUNTIME_CACHE_STAGING' => false,
        ...$environment,
    ]);
}

/**
 * @param  array<string, string>  $environment
 * @return list<string>
 */
function bootedApplicationProviders(string $basePath, string $role, array $environment = []): array
{
    $output = runApplicationProviderFixture($basePath, 'boot', $role, $environment)->mustRun()->getOutput();

    return json_decode($output, true, 512, JSON_THROW_ON_ERROR)['providers'];
}
