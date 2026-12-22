<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\View;

use Capell\Core\Contracts\Extensions\RecordsExtensionContributionReceipt;
use Capell\Core\Enums\ExtensionContributionType;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Octane\Resettable;
use Composer\InstalledVersions;
use Illuminate\View\FileViewFinder;

/**
 * Orders the `capell::` views of a page: the application's own, the live theme's and its parents',
 * then those of other packages.
 */
final class ThemeViewRegistrar implements Resettable
{
    private ?string $registeredKey = null;

    /** @var list<string> */
    private array $themePaths = [];

    /** @var list<string> */
    private array $registeredPaths = [];

    /**
     * Paths the application and other packages registered under `capell::`, first match first.
     *
     * @var list<string>
     */
    private array $sharedPaths = [];

    /** @var array<string, bool> */
    private array $packagePaths = [];

    private readonly string $frontendViews;

    /**
     * @param  list<string>|null  $fallbackPaths  Exactly these go below the theme. Null keeps what the application and other packages registered.
     */
    public function __construct(
        private readonly FileViewFinder $finder,
        private readonly ?array $fallbackPaths = null,
        private readonly ?RecordsExtensionContributionReceipt $receipts = null,
    ) {
        $this->frontendViews = dirname(__DIR__, 3) . '/resources/views';
    }

    /**
     * Register theme view paths under the `capell::` namespace.
     *
     * Paths are provided most-specific first. replaceNamespace() prevents
     * stale paths from a previous request/theme from remaining as fallbacks
     * under Octane or other long-lived workers.
     *
     * @param  list<string>  $paths  Most-specific first.
     */
    public function register(array $paths, string $themeKey): void
    {
        $appOverride = resource_path('themes/' . $themeKey);
        if ($themeKey !== '' && is_dir($appOverride)) {
            array_unshift($paths, $appOverride);
        }

        if (! $this->apply(array_values(array_filter($paths, static fn (string $path): bool => $path !== '')), $themeKey)) {
            return;
        }

        $this->receipts?->recordContribution(
            ExtensionContributionType::Asset,
            'theme-view:' . $themeKey,
            $this->themePaths[0] ?? self::class,
            self::class,
            'frontend',
        );
    }

    /** Puts views the application added since the theme was registered above the theme's. */
    public function refresh(): void
    {
        if ($this->registeredKey !== null) {
            $this->apply($this->themePaths, $this->registeredKey);
        }
    }

    public function flushOctaneState(): void
    {
        $this->replaceNamespace($this->order([]));
        $this->registeredKey = null;
        $this->themePaths = [];
    }

    /** @param  list<string>  $themePaths */
    private function apply(array $themePaths, string $themeKey): bool
    {
        $paths = $this->order($themePaths);

        if ($themeKey === $this->registeredKey
            && $paths === $this->registeredPaths
            && $paths === ($this->finder->getHints()['capell'] ?? null)) {
            return false;
        }

        $this->replaceNamespace($paths);
        $this->registeredKey = $themeKey;
        $this->themePaths = $themePaths;

        return true;
    }

    /**
     * @param  list<string>  $themePaths
     * @return list<string>
     */
    private function order(array $themePaths): array
    {
        if ($this->fallbackPaths !== null) {
            return array_values(array_unique([...$themePaths, ...$this->fallbackPaths]));
        }

        $sharedPaths = $this->sharedPaths();

        return array_values(array_unique([
            ...array_filter($sharedPaths, fn (string $path): bool => ! $this->belongsToPackage($path)),
            ...$themePaths,
            ...array_filter($sharedPaths, $this->belongsToPackage(...)),
            $this->frontendViews,
        ]));
    }

    /**
     * Anything in the namespace that this registrar did not put there, including paths added since its last change.
     *
     * @return list<string>
     */
    private function sharedPaths(): array
    {
        $current = array_filter($this->finder->getHints()['capell'] ?? [], is_string(...));
        $own = array_diff($this->registeredPaths, $this->sharedPaths);

        return $this->sharedPaths = array_values(array_unique([...array_diff($current, $own), ...$this->sharedPaths]));
    }

    /** The namespace does not say who added a path, so a path inside an installed package is that package's. */
    private function belongsToPackage(string $path): bool
    {
        return $this->packagePaths[$path] ??= array_any(
            $this->packageDirectories(),
            fn (string $directory): bool => str_starts_with($this->directory($path), $directory),
        );
    }

    /** @return list<string> */
    private function packageDirectories(): array
    {
        $root = InstalledVersions::getRootPackage()['name'];
        $paths = [dirname($this->frontendViews, 2)];

        foreach (InstalledVersions::getInstalledPackages() as $package) {
            $paths[] = $package === $root ? null : InstalledVersions::getInstallPath($package);
        }

        foreach (CapellCore::getPackages(withoutCore: false) as $package) {
            $paths[] = $package->path;
        }

        $application = $this->directory(base_path());
        $directories = [];

        foreach ($paths as $path) {
            $directory = $path === null || $path === '' ? null : $this->directory($path);

            // A package's own test application lives inside a package; its views are still the application's.
            if ($directory !== null && ! str_starts_with($application, $directory)) {
                $directories[] = $directory;
            }
        }

        return $directories;
    }

    private function directory(string $path): string
    {
        return rtrim(realpath($path) ?: $path, '/') . '/';
    }

    /** @param list<string> $paths */
    private function replaceNamespace(array $paths): void
    {
        // FileViewFinder caches resolved names independently from namespace
        // hints. Clear it whenever a long-lived worker changes theme chains.
        $this->finder->flush();
        $this->finder->replaceNamespace('capell', $paths);

        $this->registeredPaths = $paths;
    }
}
