<?php

declare(strict_types=1);

use Capell\Core\Data\Manifest\ExtensionHealthCheckData;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\Manifest\ManifestClass;
use Capell\Core\Support\Manifest\ManifestValidator;
use Composer\Autoload\ClassLoader;
use Illuminate\Filesystem\Filesystem;
use Opis\JsonSchema\CompliantValidator;
use Symfony\Component\Process\Process;

/**
 * Runs the callback with the name of a class that Composer can find and that nothing has loaded.
 *
 * @param  Closure(string): void  $callback
 */
function withUnloadedManifestClass(Closure $callback): void
{
    $name = 'Unloaded' . bin2hex(random_bytes(6));
    $directory = sys_get_temp_dir() . '/capell-manifest-class-' . $name;
    $files = new Filesystem;
    $files->ensureDirectoryExists($directory);
    $files->put($directory . '/' . $name . '.php', sprintf('<?php namespace Capell\ManifestClassFixture; final class %s {}', $name));

    $loader = new ClassLoader;
    $loader->addPsr4('Capell\\ManifestClassFixture\\', $directory);
    $loader->register();

    try {
        $callback('Capell\\ManifestClassFixture\\' . $name);
    } finally {
        $loader->unregister();
        $files->deleteDirectory($directory);
    }
}

// Bug caught: every command loaded the health checks of all installed packages, only to see that they exist.
it('reads the health check a manifest names without loading its class', function (): void {
    withUnloadedManifestClass(function (string $class): void {
        $healthCheck = ExtensionHealthCheckData::fromArray(['key' => 'example', 'label' => 'Example', 'class' => $class]);

        expect($healthCheck->class)->toBe($class)
            ->and(class_exists($class, autoload: false))->toBeFalse()
            ->and(class_exists($class))->toBeTrue();
    });
});

it('reads the actions a manifest names without loading their classes', function (): void {
    withUnloadedManifestClass(function (string $class): void {
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/manifest-v3/valid-premium-package.json'), true, flags: JSON_THROW_ON_ERROR);
        $manifest = CapellManifestData::fromArray([...$fixture, 'actions' => ['setup' => $class, 'afterInstall' => 'Capell\\ManifestClassFixture\\Gone']]);

        expect($manifest->setupAction())->toBe($class)
            ->and($manifest->afterInstallAction())->toBeNull()
            ->and(class_exists($class, autoload: false))->toBeFalse();
    });
});

it('still leaves out a health check whose class is gone', function (): void {
    expect(ExtensionHealthCheckData::fromArray(['key' => 'example', 'label' => 'Example', 'class' => 'Capell\\ManifestClassFixture\\Gone'])->class)->toBeNull();
});

it('knows a class that only another autoloader knows, before and after it is loaded', function (): void {
    $name = 'Declared' . bin2hex(random_bytes(6));
    $autoloader = static function (string $class) use ($name): void {
        if ($class === $name) {
            eval('final class ' . $name . ' {}');
        }
    };
    spl_autoload_register($autoloader);

    try {
        expect(ManifestClass::exists($name))->toBeTrue()
            ->and(class_exists($name, autoload: false))->toBeTrue()
            ->and(ManifestClass::exists($name))->toBeTrue();
    } finally {
        spl_autoload_unregister($autoloader);
    }
});

// Bug caught: starting any command built the whole JSON schema engine, although manifests from the cache are not validated.
it('does not build the schema engine until a manifest is validated', function (): void {
    $code = 'require $argv[1]; new $argv[2]; echo class_exists($argv[3], false) ? "built" : "not built";';
    // Hang ceiling only.
    $process = new Process([PHP_BINARY, '-r', $code, dirname(__DIR__, 5) . '/vendor/autoload.php', ManifestValidator::class, CompliantValidator::class], timeout: 300);

    expect($process->mustRun()->getOutput())->toBe('not built');
});
