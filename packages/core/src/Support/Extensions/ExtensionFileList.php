<?php

declare(strict_types=1);

namespace Capell\Core\Support\Extensions;

use Capell\Core\Contracts\AdminExtensionFiles;
use Capell\Core\Data\PackageData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Packages\TrustedCorePackages;
use Composer\InstalledVersions;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\ServiceProvider;
use JsonException;

/**
 * The files each active extension needs below the public directory: what its providers publish under an "assets" tag,
 * and the admin files it, or a package it requires, registered.
 *
 * Laravel only knows what a provider publishes while it runs in the console, so discover() is for the console. It is
 * noted in storage, where a web request reads it back for as long as the same extensions are active.
 *
 * @phpstan-type FileList array<string, list<array{from: string, to: string}>>
 */
final readonly class ExtensionFileList
{
    private const string NOTE = 'framework/capell-extension-files.json';

    public function __construct(private Application $app, private Filesystem $files) {}

    /** @return array<string, PackageData> */
    public function activeExtensions(): array
    {
        $extensions = [];

        foreach (CapellCore::getPackages(withoutCore: false) as $package) {
            if ($package instanceof PackageData && $package->isInstalled() && ! $package->isCore() && ! TrustedCorePackages::contains($package->name)) {
                $extensions[$package->name] = $package;
            }
        }

        ksort($extensions);

        return $extensions;
    }

    /** @return FileList */
    public function discover(): array
    {
        $roots = array_filter(array_map($this->root(...), $this->activeExtensions()));

        return array_merge_recursive($this->published($roots), $this->adminFiles($roots));
    }

    /** @param FileList $list */
    public function note(array $list): void
    {
        $path = $this->app->storagePath(self::NOTE);
        $this->files->ensureDirectoryExists(dirname($path));
        $this->files->replace($path, json_encode(['for' => $this->fingerprint(), 'files' => $list], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /** @return FileList|null null when nothing was noted for the extensions that are active now */
    public function noted(): ?array
    {
        $path = $this->app->storagePath(self::NOTE);

        if (! $this->files->isFile($path)) {
            return null;
        }

        try {
            $note = json_decode($this->files->get($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($note) && ($note['for'] ?? null) === $this->fingerprint() && is_array($note['files'] ?? null) ? $note['files'] : null;
    }

    /**
     * Compared by content: a copy's date says when it was made, not which release it came from.
     *
     * @param  FileList  $list
     * @return list<string> the extensions with a file that is missing or differs from the package's own
     */
    public function outOfDate(array $list): array
    {
        return array_keys(array_filter($list, fn (array $files): bool => array_any(
            $files,
            fn (array $file): bool => is_file($file['from']) && ! $this->same($file['from'], $file['to']),
        )));
    }

    public function same(string $from, string $to): bool
    {
        return is_file($to) && filesize($from) === filesize($to) && hash_file('xxh128', $from) === hash_file('xxh128', $to);
    }

    /**
     * Only files that come from the extension itself and go below public/vendor, where a package's own copies live:
     * a file elsewhere in public may be the owner's. Other tags hold what an owner chooses to publish, such as example
     * pictures.
     *
     * @param  array<string, string>  $roots
     * @return FileList
     */
    private function published(array $roots): array
    {
        $list = [];
        $vendor = $this->app->publicPath('vendor') . DIRECTORY_SEPARATOR;

        foreach (ServiceProvider::$publishGroups as $tag => $paths) {
            if (! str_ends_with((string) $tag, '-assets')) {
                continue;
            }

            foreach ($paths as $from => $to) {
                $source = realpath((string) $from);
                $extension = $source === false ? null : $this->owner($source, $roots);
                if ($source === false) {
                    continue;
                }

                if ($extension === null) {
                    continue;
                }

                if (! str_starts_with((string) $to, $vendor)) {
                    continue;
                }

                if (str_contains((string) $to, '..')) {
                    continue;
                }

                foreach ($this->pairs($source, rtrim((string) $to, '/\\')) as $target => $file) {
                    $list[$extension][$target] = ['from' => $file, 'to' => $target];
                }
            }
        }

        return array_map(array_values(...), $list);
    }

    /**
     * @param  array<string, string>  $roots
     * @return FileList
     */
    private function adminFiles(array $roots): array
    {
        if (! $this->app->bound(AdminExtensionFiles::class)) {
            return [];
        }

        $required = array_map($this->requiredPackages(...), $roots);
        $list = [];

        foreach ($this->app->make(AdminExtensionFiles::class)->files() as $file) {
            $source = realpath($file['from']);

            if ($source === false) {
                continue;
            }

            $extension = $this->owner($source, $roots)
                ?? array_find_key($required, static fn (array $packages): bool => in_array($file['package'], $packages, true));

            if ($extension !== null) {
                $list[$extension][] = ['from' => $source, 'to' => $file['to']];
            }
        }

        return $list;
    }

    /** @return array<string, string> target => source */
    private function pairs(string $source, string $target): array
    {
        if (is_file($source)) {
            return [$target => $source];
        }

        $pairs = [];

        foreach ($this->files->allFiles($source) as $file) {
            $pairs[$target . DIRECTORY_SEPARATOR . $file->getRelativePathname()] = $file->getPathname();
        }

        return $pairs;
    }

    /** @param array<string, string> $roots */
    private function owner(string $source, array $roots): ?string
    {
        return array_find_key($roots, static fn (string $root): bool => str_starts_with($source, $root . DIRECTORY_SEPARATOR));
    }

    private function root(PackageData $package): ?string
    {
        $path = $package->path ?? (InstalledVersions::isInstalled($package->name) ? InstalledVersions::getInstallPath($package->name) : null);

        return $path === null ? null : (realpath($path) ?: null);
    }

    /** @return list<string> */
    private function requiredPackages(string $root): array
    {
        $composer = is_file($root . '/composer.json') ? json_decode($this->files->get($root . '/composer.json'), true) : null;

        return is_array($composer) && is_array($composer['require'] ?? null) ? array_map(strval(...), array_keys($composer['require'])) : [];
    }

    /** Changes with every Composer run, every extension turned on or off, and every new release directory. */
    private function fingerprint(): string
    {
        $installed = $this->app->basePath('vendor/composer/installed.json');

        return hash('xxh128', implode('|', [
            $this->app->basePath(),
            $this->app->publicPath(),
            is_file($installed) ? (string) hash_file('xxh128', $installed) : '',
            ...array_keys($this->activeExtensions()),
        ]));
    }
}
