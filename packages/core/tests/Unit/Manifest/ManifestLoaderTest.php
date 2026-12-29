<?php

declare(strict_types=1);

use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\Manifest\Exceptions\InvalidManifestException;
use Capell\Core\Support\Manifest\ManifestLoader;
use Capell\Core\Support\Manifest\ManifestValidator;
use Composer\Autoload\ClassLoader;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

function makeManifestFile(array $data, ?array $composerJson = null): string
{
    $directory = sys_get_temp_dir() . '/capell-manifest-' . bin2hex(random_bytes(6));
    mkdir($directory, recursive: true);

    file_put_contents($directory . '/capell.json', json_encode($data, JSON_THROW_ON_ERROR));

    if ($composerJson !== null) {
        file_put_contents($directory . '/composer.json', json_encode($composerJson, JSON_THROW_ON_ERROR));
    }

    return $directory . '/capell.json';
}

it('loads a valid manifest v3 capell.json from a given path', function (): void {
    $path = makeManifestFile(manifestV3LoaderFixture(), manifestV3LoaderComposerJson());

    $loader = new ManifestLoader(new ManifestValidator);
    $manifest = $loader->load($path);

    expect($manifest)->toBeInstanceOf(CapellManifestData::class)
        ->and($manifest->manifestVersion)->toBe(3)
        ->and($manifest->name)->toBe('vendor/package')
        ->and($manifest->capellApiVersion)->toBe('^1.0')
        ->and($manifest->kind)->toBe('package');
});

it('falls back to the composer support docs url when the manifest omits a documentation url', function (): void {
    $composerJson = manifestV3LoaderComposerJson();
    $composerJson['support'] = ['docs' => 'https://docs.capell.app/packages/package'];

    $path = makeManifestFile(manifestV3LoaderFixture(), $composerJson);

    $manifest = new ManifestLoader(new ManifestValidator)->load($path);

    expect($manifest->documentationUrl)->toBe('https://docs.capell.app/packages/package');
});

it('prefers the manifest documentation url over the composer support docs url', function (): void {
    $manifestData = manifestV3LoaderFixture();
    $manifestData['documentationUrl'] = 'https://docs.capell.app/packages/manifest';

    $composerJson = manifestV3LoaderComposerJson();
    $composerJson['support'] = ['docs' => 'https://docs.capell.app/packages/composer'];

    $path = makeManifestFile($manifestData, $composerJson);

    $manifest = new ManifestLoader(new ManifestValidator)->load($path);

    expect($manifest->documentationUrl)->toBe('https://docs.capell.app/packages/manifest');
});

it('discovers the current monorepo package manifests by package name', function (): void {
    $manifests = new ManifestLoader(new ManifestValidator)->discover();

    expect($manifests)
        ->toHaveKeys([
            'capell-app/admin',
            'capell-app/core',
            'capell-app/frontend',
            'capell-app/marketplace',
        ])
        ->and($manifests['capell-app/core']->manifestVersion)->toBe(3)
        ->and($manifests['capell-app/core']->installPath)->toBe(realpath(dirname(__DIR__, 3)));
});

it('rejects legacy manifest v2 capell.json files on direct load', function (): void {
    $path = makeManifestFile([
        'manifest-version' => 2,
        'name' => 'vendor/package',
        'kind' => 'package',
        'capell-version' => '^1.0',
        'surfaces' => ['admin'],
    ]);

    expect(fn (): CapellManifestData => new ManifestLoader(new ManifestValidator)->load($path))
        ->toThrow(InvalidManifestException::class, 'manifest-version 3');
});

it('throws when the file does not exist', function (): void {
    $loader = new ManifestLoader(new ManifestValidator);

    expect(fn (): CapellManifestData => $loader->load('/nonexistent/path/capell.json'))
        ->toThrow(InvalidManifestException::class, 'not found at');
});

it('skips discovered manifests that disappear during discovery', function (): void {
    $loader = new ManifestLoader(new ManifestValidator);
    $method = new ReflectionMethod($loader, 'loadDiscoveredManifest');

    $manifest = $method->invoke(
        $loader,
        '/nonexistent/path/capell.json',
        'vendor/package',
        'test discovery source',
    );

    expect($manifest)->toBeNull();
});

it('throws when the manifest is invalid JSON', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'capell-manifest-') . '.json';
    file_put_contents($path, '{ not valid json }');

    $loader = new ManifestLoader(new ManifestValidator);

    expect(fn (): CapellManifestData => $loader->load($path))
        ->toThrow(InvalidManifestException::class);

    unlink($path);
});

it('discovers only the path repository packages the project requires, and none with a manifest of an earlier version', function (): void {
    $root = sys_get_temp_dir() . '/capell-manifest-project-' . bin2hex(random_bytes(6));
    $manifests = [
        'required' => capellManifestV3Array(name: 'vendor/required'),
        'required-dev' => capellManifestV3Array(name: 'vendor/required-dev'),
        'autoloaded-only' => capellManifestV3Array(name: 'vendor/autoloaded-only'),
        'legacy' => ['manifest-version' => 2, 'name' => 'vendor/legacy'],
        'nameless' => capellManifestV3Array(name: 'vendor/nameless'),
    ];

    foreach ($manifests as $directory => $manifest) {
        File::ensureDirectoryExists($root . '/plugins/' . $directory);
        File::put($root . '/plugins/' . $directory . '/capell.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        File::put($root . '/plugins/' . $directory . '/composer.json', $directory === 'nameless' ? '{}' : json_encode(['name' => $manifest['name']], JSON_THROW_ON_ERROR));
    }

    File::put($root . '/composer.json', json_encode([
        'repositories' => [['type' => 'path', 'url' => 'plugins/*']],
        'require' => ['vendor/required' => '*', 'vendor/legacy' => '*', 'vendor/nameless' => '*'],
        'require-dev' => ['vendor/required-dev' => '*'],
        'autoload' => ['psr-4' => ['Vendor\\AutoloadedOnly\\' => 'plugins/autoloaded-only/src']],
    ], JSON_THROW_ON_ERROR));

    // The project folder is fixed for the life of a process, so a process of its own looks at this one.
    $code = 'require $argv[1]; define("TESTBENCH_WORKING_PATH", $argv[2]); echo json_encode(array_keys((new $argv[3](new $argv[4]))->discover()));';
    // Hang ceiling only.
    $process = new Process([PHP_BINARY, '-r', $code, dirname(__DIR__, 5) . '/vendor/autoload.php', $root, ManifestLoader::class, ManifestValidator::class], timeout: 300);

    try {
        $discovered = json_decode($process->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    } finally {
        File::deleteDirectory($root);
    }

    expect($discovered)->toContain('vendor/required', 'vendor/required-dev')
        ->not->toContain('vendor/autoloaded-only')
        ->not->toContain('vendor/legacy')
        ->not->toContain('vendor/nameless');
});

it('loads provider classes from every folder a package lists for its namespace', function (): void {
    $directory = sys_get_temp_dir() . '/capell-manifest-paths-' . bin2hex(random_bytes(6));
    $provider = 'Vendor\\SeveralFolders\\PackageServiceProvider';
    File::ensureDirectoryExists($directory . '/src');
    File::ensureDirectoryExists($directory . '/extra');
    File::put($directory . '/extra/PackageServiceProvider.php', '<?php namespace Vendor\SeveralFolders; final class PackageServiceProvider extends \Illuminate\Support\ServiceProvider {}');
    File::put($directory . '/composer.json', json_encode([
        'name' => 'vendor/several-folders',
        'autoload' => ['psr-4' => [
            'Vendor\\SeveralFolders\\' => ['src', '', 'missing', 'extra'],
            'Vendor\\Missing\\' => 'missing',
        ]],
    ], JSON_THROW_ON_ERROR));
    File::put($directory . '/capell.json', json_encode(capellManifestV3Array(
        name: 'vendor/several-folders',
        providers: ['runtime' => [$provider]],
    ), JSON_THROW_ON_ERROR));

    $manifest = new ManifestLoader(new ManifestValidator)->load($directory . '/capell.json');

    expect($manifest->name)->toBe('vendor/several-folders')
        ->and(class_exists($provider))->toBeTrue();
});

it('loads package-local psr-4 classes before validating manifest classes', function (): void {
    $directory = sys_get_temp_dir() . '/capell-manifest-local-autoload-' . bin2hex(random_bytes(6));
    $providerDirectory = $directory . '/src/Providers';

    mkdir($providerDirectory, recursive: true);

    file_put_contents(
        $providerDirectory . '/PackageServiceProvider.php',
        <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Vendor\LocalAutoload\Providers;

        use Illuminate\Support\ServiceProvider;

        final class PackageServiceProvider extends ServiceProvider
        {
        }
        PHP,
    );

    file_put_contents(
        $directory . '/composer.json',
        json_encode([
            'name' => 'vendor/local-autoload-package',
            'autoload' => [
                'psr-4' => [
                    'Vendor\\LocalAutoload\\' => 'src/',
                ],
            ],
        ], JSON_THROW_ON_ERROR),
    );

    file_put_contents(
        $directory . '/capell.json',
        json_encode(capellManifestV3Array(
            name: 'vendor/local-autoload-package',
            providers: [
                'runtime' => ['Vendor\\LocalAutoload\\Providers\\PackageServiceProvider'],
            ],
        ), JSON_THROW_ON_ERROR),
    );

    expect(class_exists('Vendor\\LocalAutoload\\Providers\\PackageServiceProvider'))->toBeFalse();

    $manifest = new ManifestLoader(new ManifestValidator)->load($directory . '/capell.json');

    expect($manifest->name)->toBe('vendor/local-autoload-package')
        ->and(class_exists('Vendor\\LocalAutoload\\Providers\\PackageServiceProvider'))->toBeTrue();
});

it('registers manifest autoloaders without adding Composer vendor directories', function (): void {
    $vendorDirectories = array_keys(ClassLoader::getRegisteredLoaders());
    $loader = new ManifestLoader(new ManifestValidator);
    $classes = [];

    foreach (['first', 'second'] as $suffix) {
        $directory = sys_get_temp_dir() . '/capell-manifest-shared-autoload-' . $suffix . '-' . bin2hex(random_bytes(6));
        $namespace = 'Vendor\\SharedAutoload' . ucfirst($suffix);
        $class = $namespace . '\\Providers\\PackageServiceProvider';
        $classes[] = $class;

        mkdir($directory . '/src/Providers', recursive: true);
        file_put_contents(
            $directory . '/src/Providers/PackageServiceProvider.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace}\\Providers;\n\nfinal class PackageServiceProvider extends \\Illuminate\\Support\\ServiceProvider\n{\n}\n",
        );
        file_put_contents($directory . '/composer.json', json_encode([
            'name' => 'vendor/shared-autoload-' . $suffix,
            'autoload' => ['psr-4' => [$namespace . '\\' => 'src/']],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($directory . '/capell.json', json_encode(capellManifestV3Array(
            name: 'vendor/shared-autoload-' . $suffix,
            providers: ['runtime' => [$class]],
        ), JSON_THROW_ON_ERROR));

        expect(class_exists($class))->toBeFalse();

        $loader->load($directory . '/capell.json');
    }

    // Composer's InstalledVersions stats "<vendor dir>/composer/installed.php"
    // for every registered loader on every version lookup, so manifest
    // directories must never be registered as vendor directories.
    expect(array_keys(ClassLoader::getRegisteredLoaders()))->toBe($vendorDirectories);

    foreach ($classes as $class) {
        expect(class_exists($class))->toBeTrue();
    }
});

function manifestV3LoaderFixture(): array
{
    return capellManifestV3Array();
}

function manifestV3LoaderComposerJson(): array
{
    return [
        'name' => 'vendor/package',
        'autoload' => [
            'psr-4' => [
                'Vendor\\Package\\' => 'src/',
            ],
        ],
    ];
}
