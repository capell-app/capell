<?php

declare(strict_types=1);

namespace Capell\Core\Support\Runtime;

use Capell\Core\Enums\RuntimeRole;
use Capell\Core\Support\PackageRegistry\UnloadablePackages;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\PackageManifest;
use Override;
use Throwable;

final class RuntimeRolePackageManifest extends PackageManifest
{
    private readonly string $runtimeManifestPath;

    private readonly ComposerInstallIdentity $identity;

    private readonly UnloadablePackages $unloadable;

    public function __construct(
        Filesystem $files,
        string $basePath,
        string $manifestPath,
        private readonly string $sourceManifestPath,
        private readonly RuntimeRole $role,
        private readonly RuntimeRoleProviderPolicy $policy,
        ?UnloadablePackages $unloadable = null,
    ) {
        parent::__construct($files, $basePath, $manifestPath);
        $this->runtimeManifestPath = $manifestPath;
        $this->identity = new ComposerInstallIdentity($files, $basePath);
        $this->unloadable = $unloadable ?? new UnloadablePackages($basePath, dirname($sourceManifestPath));
    }

    #[Override]
    public function build(): void
    {
        $savedList = $this->savedList();
        $snapshot = $this->identity->snapshot();

        new PackageManifest(
            $this->files,
            $this->basePath,
            $this->sourceManifestPath,
        )->build();
        $this->invalidateOpcache($this->sourceManifestPath);
        $this->identity->record($this->sourceIdentityPath(), $snapshot);

        $this->manifest = $this->loadableManifest($savedList, $snapshot);
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getManifest(): array
    {
        if (is_array($this->manifest)) {
            return $this->manifest;
        }

        if (is_file($this->runtimeManifestPath) && $this->identity->matches($this->runtimeIdentityPath())) {
            $manifest = $this->files->getRequire($this->runtimeManifestPath);

            if (is_array($manifest)) {
                return $this->manifest = $this->withoutPackagesOnTheirWay($this->filterManifest($manifest), null);
            }
        }

        $savedList = $this->savedList();

        // Taken before any rebuild so a change made meanwhile is caught on the next boot.
        $snapshot = $this->identity->snapshot();

        if (! is_file($this->sourceManifestPath) || ! $this->identity->matches($this->sourceIdentityPath())) {
            try {
                new PackageManifest(
                    $this->files,
                    $this->basePath,
                    $this->sourceManifestPath,
                )->build();
                $this->invalidateOpcache($this->sourceManifestPath);
                $this->identity->record($this->sourceIdentityPath(), $snapshot);
            } catch (Throwable) {
                // A read-only bootstrap/cache cannot hold the rebuilt source manifest, and the
                // existing one is known to be stale: derive the current manifest in memory.
                return $this->manifest = $this->withoutPackagesOnTheirWay($this->filterManifest($this->buildInMemory()), $savedList);
            }
        }

        return $this->manifest = $this->loadableManifest($savedList, $snapshot);
    }

    /**
     * Saved only when nothing is left out. Otherwise a package that is being added would count as one the site already had.
     *
     * @param  array<array-key, mixed>|null  $savedList
     * @param  array{sha256: string, size: int, mtime: int, generated_at: int}|null  $snapshot
     * @return array<string, mixed>
     */
    private function loadableManifest(?array $savedList, ?array $snapshot): array
    {
        $manifest = $this->filteredSourceManifest();
        $this->unloadable->readLeaving();
        $loadable = $this->withoutPackagesOnTheirWay($manifest, $savedList);

        if ($loadable === $manifest) {
            $this->persistRuntimeManifest($manifest, $snapshot);
        }

        return $loadable;
    }

    /**
     * While Composer works, a package can be listed with its files gone, or be there before the new class map names
     * its classes. Such a package is left out while it is being removed or added. Any other provider that cannot be
     * loaded stays on the list, and Laravel stops the request over it.
     *
     * @param  array<string, mixed>  $manifest
     * @param  array<array-key, mixed>|null  $savedList
     * @return array<string, mixed>
     */
    private function withoutPackagesOnTheirWay(array $manifest, ?array $savedList): array
    {
        foreach ($manifest as $package => $configuration) {
            $providers = is_array($configuration)
                ? array_values(array_filter((array) ($configuration['providers'] ?? []), is_string(...)))
                : [];

            if ($this->policy->existingProviders($providers) !== $providers && $this->unloadable->mayLeaveOut($package, $providers, $savedList)) {
                unset($manifest[$package]);
            }
        }

        return array_filter($manifest, fn (string $package): bool => ! $this->unloadable->isLeaving($package), ARRAY_FILTER_USE_KEY);
    }

    /** @return array<array-key, mixed>|null */
    private function savedList(): ?array
    {
        try {
            $list = is_file($this->runtimeManifestPath) ? $this->files->getRequire($this->runtimeManifestPath) : null;
        } catch (Throwable) {
            return null;
        }

        return is_array($list) ? $list : null;
    }

    /** @return array<string, mixed> */
    private function buildInMemory(): array
    {
        // A unique temporary path keeps opcache from serving an earlier manifest.
        $temporary = sys_get_temp_dir() . '/capell-package-manifest-' . bin2hex(random_bytes(8)) . '.php';

        try {
            new PackageManifest($this->files, $this->basePath, $temporary)->build();
            $manifest = $this->files->getRequire($temporary);
        } finally {
            $this->files->delete($temporary);
        }

        return is_array($manifest) ? $manifest : [];
    }

    private function runtimeIdentityPath(): string
    {
        return dirname($this->runtimeManifestPath) . '/install-identity.php';
    }

    private function sourceIdentityPath(): string
    {
        return dirname($this->sourceManifestPath) . '/capell-runtime/source-install-identity.php';
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array{sha256: string, size: int, mtime: int, generated_at: int}|null  $snapshot
     */
    private function persistRuntimeManifest(array $manifest, ?array $snapshot): void
    {
        // An empty manifest may come from a half-written installed.json; never trust it for later boots.
        if ($manifest === []) {
            return;
        }

        try {
            $this->files->ensureDirectoryExists(dirname($this->runtimeManifestPath));
            $this->files->replace(
                $this->runtimeManifestPath,
                '<?php return ' . var_export($manifest, return: true) . ';' . PHP_EOL,
            );
            $this->invalidateOpcache($this->runtimeManifestPath);
            $this->identity->record($this->runtimeIdentityPath(), $snapshot);
        } catch (Throwable) {
            // A read-only bootstrap/cache must still boot from the in-memory manifest.
        }
    }

    /** @return array<string, mixed> */
    private function filteredSourceManifest(): array
    {
        $source = is_file($this->sourceManifestPath)
            ? $this->files->getRequire($this->sourceManifestPath)
            : [];

        if (! is_array($source)) {
            return [];
        }

        return $this->filterManifest($source);
    }

    /**
     * @param  array<string, mixed>  $source
     * @return array<string, mixed>
     */
    private function filterManifest(array $source): array
    {
        $manifest = [];

        foreach ($source as $package => $configuration) {
            if (! is_string($package)) {
                continue;
            }

            if (! is_array($configuration)) {
                continue;
            }

            $filtered = $this->policy->filterLaravelPackage($package, $configuration, $this->role);

            if (is_array($filtered)) {
                $manifest[$package] = $filtered;
            }
        }

        return $manifest;
    }

    private function invalidateOpcache(string $path): void
    {
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
    }
}
