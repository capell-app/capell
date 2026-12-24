<?php

declare(strict_types=1);

use Capell\Core\Enums\RuntimeRole;
use Capell\Core\Support\PackageRegistry\RunningPackageRemoval;
use Capell\Core\Support\PackageRegistry\UnloadablePackages;
use Capell\Core\Support\Runtime\RuntimeRolePackageManifest;
use Capell\Core\Support\Runtime\RuntimeRoleProviderPolicy;
use Capell\Tests\Fixtures\RuntimeRole\FrontendPreviewRuntimeRoleProvider;
use Composer\Autoload\ClassLoader;
use Illuminate\Filesystem\Filesystem;

/*
 * A package that cannot be loaded stops the request, unless it is being removed or added. The example is a package that
 * checks every request, which Laravel discovers.
 */

const CHECKING_PACKAGE = 'vendor/request-check';

beforeEach(function (): void {
    $this->files = new Filesystem;
    $this->root = sys_get_temp_dir() . '/capell-unloadable-' . bin2hex(random_bytes(6));
    $this->cache = $this->root . '/bootstrap/cache';
    $this->provider = 'RequestCheck' . bin2hex(random_bytes(4)) . '\\Provider';
    $this->providerFile = $this->root . '/vendor/vendor/request-check/Provider.php';
    $this->files->ensureDirectoryExists($this->root . '/vendor/composer');
    $this->files->ensureDirectoryExists(dirname($this->providerFile));
    $this->files->ensureDirectoryExists($this->cache);

    $this->loader = new ClassLoader;
    $this->loader->register();
});

afterEach(function (): void {
    $this->loader->unregister();
    is_file($this->providerFile) && chmod($this->providerFile, 0o644);
    $this->files->deleteDirectory($this->root);
});

/** @param list<string> $names */
function installedByComposer(string $root, array $names, string $provider): void
{
    file_put_contents($root . '/vendor/composer/installed.json', json_encode(['packages' => array_map(static fn (string $name): array => [
        'name' => $name,
        'extra' => ['laravel' => ['providers' => [$name === CHECKING_PACKAGE ? $provider : FrontendPreviewRuntimeRoleProvider::class]]],
    ], $names)], JSON_THROW_ON_ERROR));
}

/** @param array<string, mixed> $lock */
function lockedByComposer(string $root, array $lock): void
{
    file_put_contents($root . '/composer.lock', json_encode(['packages' => [], 'packages-dev' => [], ...$lock], JSON_THROW_ON_ERROR));
}

function providerInClassMap(ClassLoader $loader, string $provider, string $file): void
{
    $loader->addClassMap([$provider => $file]);
}

function workingProvider(string $provider, string $file): void
{
    file_put_contents($file, '<?php namespace ' . strstr($provider, '\\', true) . '; class Provider extends \Illuminate\Support\ServiceProvider { public function register(): void {} }');
}

function manifestOfOneRequest(string $root, ?UnloadablePackages $unloadable = null): RuntimeRolePackageManifest
{
    return new RuntimeRolePackageManifest(
        new Filesystem,
        $root,
        $root . '/bootstrap/cache/capell-runtime/combined/packages.php',
        $root . '/bootstrap/cache/packages.php',
        RuntimeRole::Combined,
        new RuntimeRoleProviderPolicy,
        $unloadable ?? new UnloadablePackages($root, $root . '/bootstrap/cache'),
    );
}

/** @return list<string> what one request loads; it throws when Laravel cannot load a listed provider */
function providersOfOneRequest(string $root, ?UnloadablePackages $unloadable = null): array
{
    $providers = array_values(manifestOfOneRequest($root, $unloadable)->providers());

    // What Laravel does with the list: it creates every provider, and a warning ends the request like an error.
    set_error_handler(static fn (int $level, string $message, string $file, int $line): bool => (error_reporting() & $level) !== 0 && throw new ErrorException($message, 0, $level, $file, $line));

    try {
        array_map(static fn (string $provider): object => new $provider(app()), $providers);
    } finally {
        restore_error_handler();
    }

    return $providers;
}

dataset('why the provider cannot be loaded', [
    'its file is missing' => 'missing',
    'its file cannot be read' => 'unreadable',
    'the class map does not name it' => 'unnamed',
]);

function breakProvider(string $why, ClassLoader $loader, string $provider, string $file): void
{
    if ($why !== 'unnamed') {
        providerInClassMap($loader, $provider, $file);
    }

    if ($why === 'unreadable') {
        workingProvider($provider, $file);
        chmod($file, 0);
    }
}

it('stops the request over a locked package that Laravel discovers', function (array $lock, string $why): void {
    installedByComposer($this->root, [CHECKING_PACKAGE, 'vendor/other'], $this->provider);
    lockedByComposer($this->root, $lock);
    breakProvider($why, $this->loader, $this->provider, $this->providerFile);

    // The second request would find a saved list, if the first one had written one.
    expect(fn (): array => providersOfOneRequest($this->root))->toThrow(Throwable::class, $why === 'unnamed' ? $this->provider : 'Provider.php')
        ->and(fn (): array => providersOfOneRequest($this->root))->toThrow(Throwable::class);
})->with([
    'a normal requirement' => [['packages' => [['name' => CHECKING_PACKAGE], ['name' => 'vendor/other']]]],
    'a development requirement' => [['packages' => [['name' => 'vendor/other']], 'packages-dev' => [['name' => CHECKING_PACKAGE]]]],
    'a path repository' => [['packages' => [['name' => CHECKING_PACKAGE, 'version' => 'dev-main', 'dist' => ['type' => 'path', 'url' => '../request-check'], 'transport-options' => ['symlink' => true]]]]],
    'replaced by another package' => [['packages' => [['name' => 'vendor/suite', 'replace' => [CHECKING_PACKAGE => 'self.version']]]]],
    'provided by another package' => [['packages' => [['name' => 'vendor/suite', 'provide' => [CHECKING_PACKAGE => '1.0']]]]],
    'written with capitals' => [['packages' => [['name' => 'Vendor/Request-Check']]]],
])->with('why the provider cannot be loaded');

it('stops the request when there is no usable lock file to go by', function (?string $lock): void {
    installedByComposer($this->root, [CHECKING_PACKAGE], $this->provider);
    $lock === null || file_put_contents($this->root . '/composer.lock', $lock);

    expect(fn (): array => providersOfOneRequest($this->root))->toThrow(Throwable::class, $this->provider);
})->with(['none' => null, 'a damaged one' => '{"packages": [', 'one without packages' => '{}']);

it('stops the request over a package that is new to the folder when there is no lock file', function (): void {
    installedByComposer($this->root, ['vendor/other'], $this->provider);
    providersOfOneRequest($this->root);
    installedByComposer($this->root, [CHECKING_PACKAGE, 'vendor/other'], $this->provider);

    expect(fn (): array => providersOfOneRequest($this->root))->toThrow(Throwable::class, $this->provider);
});

it('keeps stopping requests over a package that worked here before', function (): void {
    installedByComposer($this->root, [CHECKING_PACKAGE], $this->provider);
    lockedByComposer($this->root, ['packages' => [['name' => CHECKING_PACKAGE]]]);
    workingProvider($this->provider, $this->providerFile);
    providerInClassMap($this->loader, $this->provider, $this->providerFile);
    $list = $this->cache . '/capell-runtime/combined/packages.php';

    // A list as a request saves it, without loading the class in this process.
    $this->files->ensureDirectoryExists(dirname($list));
    $this->files->put($list, '<?php return ' . var_export([CHECKING_PACKAGE => ['providers' => [$this->provider]]], true) . ';');
    unlink($this->providerFile);

    expect(fn (): array => providersOfOneRequest($this->root))->toThrow(Throwable::class, 'Provider.php');
});

it('answers without a package that composer.lock no longer has', function (string $why): void {
    installedByComposer($this->root, [CHECKING_PACKAGE, 'vendor/other'], $this->provider);
    lockedByComposer($this->root, ['packages' => [['name' => 'vendor/other']]]);
    breakProvider($why, $this->loader, $this->provider, $this->providerFile);
    $unloadable = new UnloadablePackages($this->root, $this->cache);

    expect(providersOfOneRequest($this->root, $unloadable))->toBe([FrontendPreviewRuntimeRoleProvider::class])
        ->and(providersOfOneRequest($this->root))->toBe([FrontendPreviewRuntimeRoleProvider::class])
        ->and($unloadable->leftOut())->toBe([]);
})->with('why the provider cannot be loaded');

it('leaves out every package that composer.lock no longer has as soon as the files of one are gone', function (): void {
    installedByComposer($this->root, [CHECKING_PACKAGE, 'vendor/needs-it', 'vendor/other'], $this->provider);
    lockedByComposer($this->root, ['packages' => [['name' => 'vendor/other']]]);
    $unloadable = new UnloadablePackages($this->root, $this->cache);

    // Still there, but it uses the package whose files went first.
    expect(providersOfOneRequest($this->root, $unloadable))->toHaveCount(1)
        ->and($unloadable->isLeaving('vendor/needs-it'))->toBeTrue()
        ->and($unloadable->isLeaving('vendor/other'))->toBeFalse();
});

it('answers without a package while Capell removes it, and has it back as soon as the removal ends', function (bool $undone): void {
    installedByComposer($this->root, [CHECKING_PACKAGE, 'vendor/other'], $this->provider);
    lockedByComposer($this->root, ['packages' => [['name' => CHECKING_PACKAGE], ['name' => 'vendor/other']]]);
    $removal = RunningPackageRemoval::begin($this->cache, 'vendor/asked-for');
    $removal->add([CHECKING_PACKAGE]);

    expect(providersOfOneRequest($this->root))->toBe([FrontendPreviewRuntimeRoleProvider::class]);

    if ($undone) {
        workingProvider($this->provider, $this->providerFile);
        providerInClassMap($this->loader, $this->provider, $this->providerFile);
    }

    $removal->end();

    if ($undone) {
        expect(providersOfOneRequest($this->root))->toBe([$this->provider, FrontendPreviewRuntimeRoleProvider::class]);
    } else {
        expect(fn (): array => providersOfOneRequest($this->root))->toThrow(Throwable::class, $this->provider);
    }
})->with(['the files are back' => true, 'the files are not back' => false]);

it('answers without a package that is new to a folder with a saved list, and says so', function (): void {
    installedByComposer($this->root, ['vendor/other'], $this->provider);
    lockedByComposer($this->root, ['packages' => [['name' => 'vendor/other']]]);
    providersOfOneRequest($this->root);

    installedByComposer($this->root, [CHECKING_PACKAGE, 'vendor/other'], $this->provider);
    lockedByComposer($this->root, ['packages' => [['name' => CHECKING_PACKAGE], ['name' => 'vendor/other']]]);
    $unloadable = new UnloadablePackages($this->root, $this->cache);

    expect(providersOfOneRequest($this->root, $unloadable))->toBe([FrontendPreviewRuntimeRoleProvider::class])
        ->and($unloadable->leftOut())->toBe([CHECKING_PACKAGE])
        // Still new to the next request: a list with a package left out is not saved.
        ->and(providersOfOneRequest($this->root))->toBe([FrontendPreviewRuntimeRoleProvider::class]);

    // Nor does `package:discover` save it, which every `composer install` runs, also one with nothing to install.
    manifestOfOneRequest($this->root)->build();
    expect(providersOfOneRequest($this->root))->toBe([FrontendPreviewRuntimeRoleProvider::class]);

    workingProvider($this->provider, $this->providerFile);
    providerInClassMap($this->loader, $this->provider, $this->providerFile);

    expect(providersOfOneRequest($this->root))->toBe([$this->provider, FrontendPreviewRuntimeRoleProvider::class]);
});

it('reads the class map again before it gives up on a package that was just put back', function (): void {
    installedByComposer($this->root, [CHECKING_PACKAGE], $this->provider);
    lockedByComposer($this->root, ['packages' => [['name' => CHECKING_PACKAGE]]]);
    workingProvider($this->provider, $this->providerFile);

    // Composer has written it, and this process still has the one from before.
    $written = $this->root . '/vendor/composer/autoload_classmap.php';
    file_put_contents($written, '<?php return ["damaged"');
    expect(fn (): array => providersOfOneRequest($this->root))->toThrow(Throwable::class, $this->provider);

    file_put_contents($written, '<?php return ' . var_export([$this->provider => $this->providerFile], true) . ';');

    try {
        expect(providersOfOneRequest($this->root))->toBe([$this->provider]);
    } finally {
        (ClassLoader::getRegisteredLoaders()[(string) realpath($this->root . '/vendor')] ?? null)?->unregister();
    }
});

it('lets a command that only reports go on without the package, so that it can name it', function (): void {
    installedByComposer($this->root, [CHECKING_PACKAGE], $this->provider);
    lockedByComposer($this->root, ['packages' => [['name' => CHECKING_PACKAGE]]]);
    $unloadable = new UnloadablePackages($this->root, $this->cache, inspecting: true);

    expect(providersOfOneRequest($this->root, $unloadable))->toBe([])
        ->and($unloadable->leftOut())->toBe([CHECKING_PACKAGE]);
});
