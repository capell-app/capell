<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Cache\AdminCacheCleaner;
use Capell\Admin\Tests\Fixtures\Autoload\ClearCacheCommandTestCleaner;
use Capell\Core\Facades\CapellCore;
use Capell\Core\ThemeStudio\Discovery\LocalAppThemeDefinitionRepository;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;

it('forgets what Capell cached', function (): void {
    CapellCore::setToCache('clear-cache-command-probe', 'stored');
    expect(CapellCore::getFromCache('clear-cache-command-probe'))->toBe('stored');

    artisanCommand('capell:admin-clear-cache')
        ->assertExitCode(0)
        ->run();

    expect(CapellCore::getFromCache('clear-cache-command-probe'))->toBeNull();
});

it('finds a view added in front of the one already in use', function (): void {
    $root = storage_path('framework/testing/clear-cache-command-views');
    File::ensureDirectoryExists($root . '/first');
    File::ensureDirectoryExists($root . '/second');
    File::put($root . '/second/probe.blade.php', 'second');

    try {
        View::addNamespace('clear-cache-probe', [$root . '/first', $root . '/second']);
        expect(View::getFinder()->find('clear-cache-probe::probe'))->toBe($root . '/second/probe.blade.php');
        File::put($root . '/first/probe.blade.php', 'first');

        artisanCommand('capell:admin-clear-cache')
            ->assertExitCode(0)
            ->run();

        expect(View::getFinder()->find('clear-cache-probe::probe'))->toBe($root . '/first/probe.blade.php');
    } finally {
        File::deleteDirectory($root);
    }
});

it('removes the local app theme definition cache file', function (): void {
    $cachePath = resolve(LocalAppThemeDefinitionRepository::class)->cachePath();
    file_put_contents($cachePath, '<?php return [];');

    artisanCommand('capell:admin-clear-cache')
        ->assertExitCode(0)
        ->run();

    expect(file_exists($cachePath))->toBeFalse();
});

it('clears the cache a package adds to the command', function (): void {
    ClearCacheCommandTestCleaner::$executionOrder = [];
    app()->tag([ClearCacheCommandTestCleaner::class], AdminCacheCleaner::TAG);

    artisanCommand('capell:admin-clear-cache')
        ->assertExitCode(0)
        ->run();

    expect(ClearCacheCommandTestCleaner::$executionOrder)->toBe(['tagged-cache']);
});
