<?php

declare(strict_types=1);

use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Support\Widgets\WidgetDiscovery;
use Capell\Admin\Tests\Fixtures\Widgets\AlternateHeroWidget;
use Capell\Admin\Tests\Fixtures\Widgets\HeroWidget;
use Capell\Admin\Tests\Fixtures\Widgets\StateIntegrityFilamentWidget;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Finder\SplFileInfo;

beforeEach(function (): void {
    CapellAdmin::clearCachedWidgets();
});

afterEach(function (): void {
    CapellAdmin::clearCachedWidgets();
});

it('cacheWidgets writes a PHP file at the expected path', function (): void {
    $filesystem = resolve(Filesystem::class);

    expect($filesystem->exists(CapellAdmin::getWidgetCachePath()))->toBeFalse();

    CapellAdmin::cacheWidgets();

    expect($filesystem->exists(CapellAdmin::getWidgetCachePath()))->toBeTrue();
});

it('cacheWidgets includes discovered widgets in the cache file', function (): void {
    $fixturesDir = __DIR__ . '/../../Fixtures/Widgets';

    CapellAdmin::registerDiscoverableWidgets($fixturesDir, 'Capell\\Admin\\Tests\\Fixtures\\Widgets');
    CapellAdmin::cacheWidgets();

    /** @var array<string, class-string> $cached */
    $cached = require CapellAdmin::getWidgetCachePath();

    expect($cached)->toBeArray()
        ->and($cached)->toHaveKey('hero')
        ->and($cached['hero'])->toBe(HeroWidget::class);
});

it('restoreCachedWidgets registers all cached entries into the admin widget registry', function (): void {
    // The widget's folder is not registered as a source, so only the cache file can bring it in.
    $discovery = resolve(WidgetDiscovery::class);

    expect($discovery->registeredWidgets())->not->toHaveKey('hero');

    resolve(Filesystem::class)->put(CapellAdmin::getWidgetCachePath(), '<?php return ' . var_export(['hero' => HeroWidget::class], true) . ';');

    CapellAdmin::restoreCachedWidgets();

    expect($discovery->registeredWidgets()['hero'] ?? null)->toBe(HeroWidget::class);
});

it('does not let a cached widget replace an authoritative registration', function (): void {
    $cachePath = CapellAdmin::getWidgetCachePath();
    $filesystem = resolve(Filesystem::class);
    $filesystem->put($cachePath, '<?php return ' . var_export(['hero' => AlternateHeroWidget::class], true) . ';');

    $discovery = resolve(WidgetDiscovery::class);
    $discovery->registerAuthoritative(HeroWidget::class);

    CapellAdmin::restoreCachedWidgets();

    expect($discovery->registeredWidgets()['hero'] ?? null)->toBe(HeroWidget::class);
});

it('clearCachedWidgets removes the cache file', function (): void {
    CapellAdmin::cacheWidgets();

    $filesystem = resolve(Filesystem::class);

    expect($filesystem->exists(CapellAdmin::getWidgetCachePath()))->toBeTrue();

    CapellAdmin::clearCachedWidgets();

    expect($filesystem->exists(CapellAdmin::getWidgetCachePath()))->toBeFalse();
});

it('rescans registered sources after an active widget cache is cleared', function (): void {
    $firstSource = '/fixtures/widgets/first';
    $secondSource = '/fixtures/widgets/second';
    $filesystem = Mockery::mock(Filesystem::class)->makePartial();
    $filesystem->shouldReceive('isDirectory')->with($firstSource)->andReturnTrue();
    $filesystem->shouldReceive('isDirectory')->with($secondSource)->andReturnTrue();
    $filesystem->shouldReceive('allFiles')->with($firstSource)->andReturn([
        new SplFileInfo(__DIR__ . '/../../Fixtures/Widgets/HeroWidget.php', '', 'HeroWidget.php'),
    ]);
    $filesystem->shouldReceive('allFiles')->with($secondSource)->andReturn([
        new SplFileInfo(__DIR__ . '/../../Fixtures/Widgets/StateIntegrityFilamentWidget.php', '', 'StateIntegrityFilamentWidget.php'),
    ]);
    $discovery = new WidgetDiscovery($filesystem);
    $cachePath = $discovery->getWidgetCachePath();
    $filesystem->ensureDirectoryExists(dirname($cachePath));
    $filesystem->put($cachePath, '<?php return ' . var_export(['hero' => HeroWidget::class], true) . ';');

    try {
        $isCached = whileServingAWebRequest(fn (): bool => $discovery->hasCachedWidgets());

        expect($isCached)->toBeTrue();

        $discovery->registerDiscoverableWidgets($firstSource, 'Capell\\Admin\\Tests\\Fixtures\\Widgets');

        expect($discovery->registeredWidgets())->toHaveKey('hero');

        $discovery->registerDiscoverableWidgets($secondSource, 'Capell\\Admin\\Tests\\Fixtures\\Widgets');

        expect($discovery->registeredWidgets())->not->toHaveKey('capell-app.state-integrity');

        $discovery->clearCachedWidgets();

        expect($discovery->registeredWidgets())->toHaveKey('hero')
            ->toHaveKey('capell-app.state-integrity', StateIntegrityFilamentWidget::class);
    } finally {
        $filesystem->delete($cachePath);
    }
});

it('hasCachedWidgets returns false when no cache file exists', function (): void {
    expect(CapellAdmin::hasCachedWidgets())->toBeFalse();
});

it('hasCachedWidgets is guarded by the console environment check', function (): void {
    CapellAdmin::cacheWidgets();

    expect(new WidgetDiscovery()->hasCachedWidgets())->toBeFalse()
        ->and(whileServingAWebRequest(fn (): bool => new WidgetDiscovery()->hasCachedWidgets()))->toBeTrue();
});

/**
 * @template TResult
 *
 * @param  Closure(): TResult  $callback
 * @return TResult
 */
function whileServingAWebRequest(Closure $callback): mixed
{
    $console = new ReflectionProperty(app(), 'isRunningInConsole');
    $original = $console->getValue(app());
    $console->setValue(app(), false);

    try {
        return $callback();
    } finally {
        $console->setValue(app(), $original);
    }
}
