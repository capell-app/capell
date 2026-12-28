<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Frontend\Exceptions\ThemeChainException;
use Capell\Frontend\Support\View\ThemeChainResolver;

function makeThemeManifest(string $name, ?string $extends = null, ?string $themeKey = null): CapellManifestData
{
    return CapellManifestData::fromArray(capellManifestV3Array(
        name: $name,
        surfaces: ['frontend'],
        overrides: [
            'kind' => 'theme',
            'extends' => $extends,
            'themeKey' => $themeKey,
        ],
    ));
}

function registerThemePackagePath(string $name, string $path): void
{
    CapellCore::registerPackage($name, path: $path);
}

it('returns no package paths for the built in default theme', function (): void {
    $registry = new CapellPackageRegistry;
    $resolver = new ThemeChainResolver($registry, cachePath: '/nonexistent/path.php');

    $theme = Theme::factory()->make(['key' => 'default']);
    $paths = $resolver->resolve($theme);

    expect($paths)->toBe([]);
});

it('resolves single-level package theme with no extends', function (): void {
    $registry = new CapellPackageRegistry;
    $registry->fill([
        'capell-app/theme-corporate' => makeThemeManifest('capell-app/theme-corporate', themeKey: 'corporate'),
    ]);

    $resolver = new ThemeChainResolver($registry, cachePath: '/nonexistent/path.php');

    $theme = Theme::factory()->make(['key' => 'corporate']);
    registerThemePackagePath('capell-app/theme-corporate', '/themes/corporate');

    expect($resolver->resolve($theme))->toBe(['/themes/corporate/resources/views']);
});

it('resolves two-level extends chain, most-specific first', function (): void {
    $registry = new CapellPackageRegistry;
    // `extends` references the parent by its theme key ('base'), not its
    // composer package name — the same key space the starting theme resolves
    // through.
    $registry->fill([
        'vendor/base-theme' => makeThemeManifest('vendor/base-theme', themeKey: 'base'),
        'vendor/my-theme' => makeThemeManifest('vendor/my-theme', extends: 'base'),
    ]);
    registerThemePackagePath('vendor/base-theme', '/themes/base');
    registerThemePackagePath('vendor/my-theme', '/themes/my');

    $resolver = new ThemeChainResolver($registry, cachePath: '/nonexistent/path.php');

    $theme = Theme::factory()->make(['key' => 'my']);
    $paths = $resolver->resolve($theme);

    expect($paths)->toBe(['/themes/my/resources/views', '/themes/base/resources/views']);
});

it('resolves a child theme extending the foundation theme by its "default" key', function (): void {
    // Mirrors production: the foundation package is named
    // "capell-app/foundation-theme" but registers theme key "default", and
    // every vertical theme declares extends: "default". Resolving extends by
    // package name (the old behaviour) threw here; by key it walks the chain.
    $registry = new CapellPackageRegistry;
    $registry->fill([
        'capell-app/foundation-theme' => makeThemeManifest('capell-app/foundation-theme', themeKey: 'default'),
        'capell-app/theme-api-platform' => makeThemeManifest('capell-app/theme-api-platform', extends: 'default', themeKey: 'api-platform'),
    ]);
    registerThemePackagePath('capell-app/foundation-theme', '/themes/foundation');
    registerThemePackagePath('capell-app/theme-api-platform', '/themes/api-platform');

    $resolver = new ThemeChainResolver($registry, cachePath: '/nonexistent/path.php');

    $theme = Theme::factory()->make(['key' => 'api-platform']);

    expect($resolver->resolve($theme))->toBe(['/themes/api-platform/resources/views', '/themes/foundation/resources/views']);
});

it('resolves explicit child theme key over derived package key', function (): void {
    $registry = new CapellPackageRegistry;
    $registry->fill([
        'vendor/harbour-theme' => makeThemeManifest('vendor/harbour-theme', themeKey: 'corporate'),
    ]);
    registerThemePackagePath('vendor/harbour-theme', '/themes/harbour');

    $resolver = new ThemeChainResolver($registry, cachePath: '/nonexistent/path.php');

    expect($resolver->resolve(Theme::factory()->make(['key' => 'corporate'])))->toBe(['/themes/harbour/resources/views'])
        ->and($resolver->resolve(Theme::factory()->make(['key' => 'harbour'])))->toBe([]);
});

it('throws ThemeChainException when a theme chain contains a cycle', function (): void {
    $registry = new CapellPackageRegistry;
    $registry->fill([
        'vendor/theme-a' => makeThemeManifest('vendor/theme-a', extends: 'b', themeKey: 'a'),
        'vendor/theme-b' => makeThemeManifest('vendor/theme-b', extends: 'a', themeKey: 'b'),
    ]);

    $resolver = new ThemeChainResolver($registry, cachePath: '/nonexistent/path.php');

    $theme = Theme::factory()->make(['key' => 'a']);

    expect(fn (): array => $resolver->resolve($theme))->toThrow(ThemeChainException::class);
});

it('throws ThemeChainException when extends target not in registry', function (): void {
    $registry = new CapellPackageRegistry;
    $registry->fill([
        'vendor/my-theme' => makeThemeManifest('vendor/my-theme', extends: 'missing-base'),
    ]);

    $resolver = new ThemeChainResolver($registry, cachePath: '/nonexistent/path.php');

    $theme = Theme::factory()->make(['key' => 'my']);

    expect(fn (): array => $resolver->resolve($theme))->toThrow(ThemeChainException::class);
});

it('returns theme paths from compiled cache without touching registry', function (): void {
    $cacheFile = tempnam(sys_get_temp_dir(), 'capell-theme-chain-test');
    file_put_contents($cacheFile, '<?php return ["default" => ["/cached/path/views"]];');

    $registry = new CapellPackageRegistry;
    // Registry is empty — if resolver hits it, there'd be no result

    $resolver = new ThemeChainResolver($registry, cachePath: $cacheFile);

    $theme = Theme::factory()->make(['key' => 'default']);
    $paths = $resolver->resolve($theme);

    unlink($cacheFile);

    expect($paths)->toBe(['/cached/path/views']);
});
