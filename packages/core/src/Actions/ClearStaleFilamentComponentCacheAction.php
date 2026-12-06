<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * `filament:cache-components` writes each panel's pages, resources, widgets and Livewire components to
 * a PHP file that Filament trusts on every web request. When Composer removes the package that owned one
 * of those classes, every request fails with "Class not found" until the cache is cleared. Deleting a
 * panel cache that names a class Composer can no longer load lets that panel discover its components
 * again at runtime; `filament:cache-components` (or `optimize`) rebuilds it.
 *
 * Reads the cache files directly, so it needs no Filament panel and does nothing where Filament is absent.
 *
 * @method static list<string> run()
 */
class ClearStaleFilamentComponentCacheAction
{
    use AsFake;
    use AsObject;

    /** Cache keys holding component class names; the directory and namespace keys hold plain strings. */
    private const array COMPONENT_KEYS = ['livewireComponents', 'clusters', 'clusteredComponents', 'pages', 'resources', 'widgets'];

    public function __construct(
        private readonly Application $application,
        private readonly Repository $config,
        private readonly Filesystem $files,
    ) {}

    /** @return list<string> the cache files removed */
    public function handle(): array
    {
        $cleared = [];

        foreach ($this->files->glob($this->panelCacheDirectory() . DIRECTORY_SEPARATOR . '*.php') ?: [] as $path) {
            if ($this->isStale($path)) {
                $this->files->delete($path);
                $cleared[] = $path;
            }
        }

        return $cleared;
    }

    private function panelCacheDirectory(): string
    {
        // Mirrors Filament\Panel::getComponentCachePath().
        $cachePath = $this->config->get('filament.cache_path');

        return (is_string($cachePath) ? $cachePath : $this->application->basePath('bootstrap/cache/filament'))
            . DIRECTORY_SEPARATOR . 'panels';
    }

    private function isStale(string $path): bool
    {
        try {
            $cache = $this->files->getRequire($path);
        } catch (Throwable) {
            // Filament would fail requiring it too.
            return true;
        }

        if (! is_array($cache)) {
            return true;
        }

        foreach (self::COMPONENT_KEYS as $key) {
            foreach ($this->classNames($cache[$key] ?? []) as $class) {
                if (! $this->canLoad($class)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return iterable<string> */
    private function classNames(mixed $components): iterable
    {
        if (! is_array($components)) {
            return;
        }

        foreach ($components as $key => $value) {
            // Clustered components are keyed by their cluster class.
            if (is_string($key) && str_contains($key, '\\')) {
                yield $key;
            }

            if (is_string($value)) {
                yield $value;
            } elseif (is_array($value)) {
                yield from $this->classNames($value);
            }
        }
    }

    private function canLoad(string $class): bool
    {
        if (class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false)) {
            return true;
        }

        // Ask Composer where the file is rather than loading every cached class on the normal path.
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            if ($loader->findFile($class) !== false) {
                return true;
            }
        }

        // Another autoloader may still provide it; this only runs for a class Composer cannot find.
        try {
            return class_exists($class);
        } catch (Throwable) {
            return false;
        }
    }
}
