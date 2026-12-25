<?php

declare(strict_types=1);

use Capell\Core\Support\Activity\ActivityLogCompat;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

it('loads the exact vendor aliases with a generated Composer classmap', function (string $manifestPath, string $optimisation): void {
    $root = dirname(__DIR__, 6);
    $temporary = sys_get_temp_dir() . '/capell-activity-autoload-' . bin2hex(random_bytes(8));

    try {
        $manifest = json_decode(File::get($root . '/' . $manifestPath), true, flags: JSON_THROW_ON_ERROR);
        $manifestDirectory = dirname($root . '/' . $manifestPath);
        $coreSource = rtrim($manifestDirectory . '/' . $manifest['autoload']['psr-4']['Capell\\Core\\'], '/');
        File::copyDirectory($coreSource, $temporary . '/src');
        $source = getenv('CAPELL_ACTIVITYLOG_SOURCE') ?: $root . '/vendor/spatie/laravel-activitylog';
        $files = array_map(
            static function (string $path) use ($coreSource, $manifestDirectory): string {
                $sourcePath = $manifestDirectory . '/' . ltrim($path, '/');
                $relativePath = str_starts_with($sourcePath, $coreSource . '/')
                    ? substr($sourcePath, strlen($coreSource) + 1)
                    : throw new RuntimeException('Composer autoload file is outside the Core PSR-4 source: ' . $path);

                throw_unless(File::exists($sourcePath), RuntimeException::class, 'Composer autoload file does not exist: ' . $sourcePath);

                return 'src/' . $relativePath;
            },
            array_values(array_filter(
                $manifest['autoload']['files'] ?? [],
                static fn (string $path): bool => in_array($manifestDirectory . '/' . ltrim($path, '/'), [
                    $coreSource . '/Support/Activity/EarlierActivityLogNames.php',
                    $coreSource . '/Support/Activity/LogOptions.php',
                    $coreSource . '/Support/Activity/VendorLogsActivity.php',
                ], true),
            )),
        );
        expect($files)->toBe(['src/Support/Activity/EarlierActivityLogNames.php', 'src/Support/Activity/LogOptions.php', 'src/Support/Activity/VendorLogsActivity.php']);
        File::put($temporary . '/composer.json', json_encode([
            'name' => 'capell-test/activity-autoload',
            'autoload' => [
                'psr-4' => ['Capell\\Core\\' => 'src/', 'Spatie\\Activitylog\\' => $source . '/src/'],
                // A fresh application can load Core's files before Laravel's helpers, so they must not need them.
                'files' => [...$files, $root . '/vendor/laravel/framework/src/Illuminate/Support/helpers.php'],
            ],
        ], JSON_THROW_ON_ERROR));
        // A caller may select its own manifest or vendor directory through the
        // environment; the temporary project must use the one written here.
        $dump = new Process(['composer', 'dump-autoload', $optimisation, '--no-plugins', '--no-scripts'], $temporary, [
            'COMPOSER_DISABLE_NETWORK' => '1',
            'COMPOSER' => false,
            'COMPOSER_VENDOR_DIR' => false,
        ]);
        $dump->mustRun();

        File::put($temporary . '/check.php', <<<'PHP'
<?php
declare(strict_types=1);
$loader = require __DIR__ . '/vendor/autoload.php';
$options = \Capell\Core\Support\Activity\LogOptions::defaults();
$coreTrait = trait_exists(\Capell\Core\Support\Activity\LogsActivity::class);
require __DIR__ . '/src/Support/Activity/LogOptions.php';
require __DIR__ . '/src/Support/Activity/VendorLogsActivity.php';
echo json_encode([
    'authoritative' => $loader->isClassMapAuthoritative(),
    'options' => $options::class,
    'core_trait' => $coreTrait,
    'vendor_trait' => trait_exists(\Capell\Core\Support\Activity\VendorLogsActivity::class, false),
], JSON_THROW_ON_ERROR);
PHP);
        $check = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', $temporary . '/check.php']);
        $check->mustRun();
        $result = json_decode($check->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        expect($result)->toMatchArray([
            'authoritative' => $optimisation === '--classmap-authoritative',
            'options' => ActivityLogCompat::logOptionsClass(),
            'core_trait' => true,
            'vendor_trait' => true,
        ]);
        expect($check->getErrorOutput())->toBe('');
    } finally {
        File::deleteDirectory($temporary);
    }
})->with(['aggregate' => ['composer.json'], 'Core package' => ['packages/core/composer.json']])
    ->with(['authoritative' => ['--classmap-authoritative'], 'optimised' => ['-o']]);

it('loads a User model written for version 4 of the activity log when version 5 is installed', function (): void {
    $root = dirname(__DIR__, 6);
    $temporary = sys_get_temp_dir() . '/capell-activity-names-' . bin2hex(random_bytes(8));
    $version5 = getenv('CAPELL_ACTIVITYLOG_SOURCE') ? getenv('CAPELL_ACTIVITYLOG_SOURCE') . '/src' : $temporary . '/version-5';

    try {
        foreach (['Models/Concerns/LogsActivity.php', 'Support/LogOptions.php'] as $file) {
            File::ensureDirectoryExists(dirname($temporary . '/version-5/' . $file));
            File::copy($root . '/packages/core/tests/fixtures/activitylog-version-5/' . $file . '.stub', $temporary . '/version-5/' . $file);
        }

        File::put($temporary . '/User.php', <<<'PHP'
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class User extends Model
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll()->dontSubmitEmptyLogs();
    }
}
PHP);
        File::put($temporary . '/check.php', <<<'PHP'
<?php
[, $root, $version5] = $argv;
$manifest = json_decode(file_get_contents($root . '/packages/core/composer.json'), true, flags: JSON_THROW_ON_ERROR);
$packages = require $root . '/vendor/composer/autoload_psr4.php';
require $root . '/vendor/composer/ClassLoader.php';
$loader = new Composer\Autoload\ClassLoader;
$loader->setPsr4('Illuminate\\', $packages['Illuminate\\']);
$loader->setPsr4('Illuminate\\Support\\', $packages['Illuminate\\Support\\']);
$loader->setPsr4('Capell\\Core\\', [$root . '/packages/core/src']);
$loader->setPsr4('Spatie\\Activitylog\\', [$version5]);
$loader->register();
foreach ($manifest['autoload']['files'] as $file) {
    require $root . '/packages/core/' . $file;
}
require __DIR__ . '/User.php';
$options = (new ReflectionClass(App\Models\User::class))->newInstanceWithoutConstructor()->getActivitylogOptions();
echo json_encode([
    'version_5' => $options instanceof Spatie\Activitylog\Support\LogOptions,
    'attributes' => $options->logAttributes,
    'empty' => $options->logEmptyChanges,
    'other' => class_exists('Spatie\\Activitylog\\NoSuchName'),
], JSON_THROW_ON_ERROR);
PHP);
        $check = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', $temporary . '/check.php', $root, $version5]);
        $check->mustRun();

        expect(json_decode($check->getOutput(), true, flags: JSON_THROW_ON_ERROR))
            ->toBe(['version_5' => true, 'attributes' => ['*'], 'empty' => false, 'other' => false]);
    } finally {
        File::deleteDirectory($temporary);
    }
});
