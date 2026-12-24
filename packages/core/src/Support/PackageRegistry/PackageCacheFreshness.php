<?php

declare(strict_types=1);

namespace Capell\Core\Support\PackageRegistry;

use Capell\Core\Enums\PackageCacheState;
use Capell\Core\Support\Runtime\ComposerInstallIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\Filesystem;
use Throwable;

/**
 * Compares the Capell package cache with the Composer packages installed now.
 *
 * Production boots from the cache without rediscovering, so a cache built before
 * `composer install` changed the vendor tree hides new packages and, after a
 * removal, lists packages that are gone. The cache build records
 * the identity of `vendor/composer/installed.json`; this class reports when the
 * two no longer match, or when the automatic rebuild after `package:discover`
 * failed, so Doctor, Site Health and `/up` can say so.
 */
final readonly class PackageCacheFreshness
{
    public const string CACHE_FILE = 'capell-package-manifests.php';

    public const string IDENTITY_FILE = 'capell-package-cache-identity.php';

    public const string REBUILD_FAILED_FILE = 'capell-package-cache.stale';

    public const string REBUILD_EXPECTED_FILE = 'capell-package-cache.rebuilding';

    public const string REMEDIATION = 'Run php artisan capell:package-cache in the release, then reload PHP-FPM or restart Octane and the queue workers.';

    private ComposerInstallIdentity $identity;

    public function __construct(
        private Filesystem $files,
        string $basePath,
        private string $cacheDirectory,
    ) {
        $this->identity = new ComposerInstallIdentity($files, $basePath);
    }

    /**
     * Taken before the cache is built, so a Composer change made during the build is
     * reported on the next check.
     *
     * @return array{sha256: string, size: int, mtime: int, generated_at: int}|null
     */
    public function snapshot(): ?array
    {
        return $this->identity->snapshot();
    }

    /** @param array{sha256: string, size: int, mtime: int, generated_at: int}|null $snapshot */
    public function recordBuilt(?array $snapshot): void
    {
        $this->identity->record($this->identityPath(), $snapshot);
        $this->files->delete($this->rebuildFailedPath());
    }

    /**
     * Said before Capell changes the packages itself: until it has built the cache again, a difference is expected and
     * the old cache still serves. It lapses by itself, so an operation that was killed does not hide the difference.
     */
    public function expectRebuildWithin(int $seconds): void
    {
        try {
            $this->files->ensureDirectoryExists($this->cacheDirectory);
            $this->files->replace($this->rebuildExpectedPath(), (string) CarbonImmutable::now()->addSeconds($seconds)->getTimestamp());
        } catch (Throwable) {
            // Without the note `/up` only reports the difference sooner.
        }
    }

    public function forgetExpectedRebuild(): void
    {
        $this->files->delete($this->rebuildExpectedPath());
    }

    public function isRebuildExpected(): bool
    {
        $path = $this->rebuildExpectedPath();
        $until = is_file($path) ? @file_get_contents($path) : false;

        return is_string($until) && (int) $until > CarbonImmutable::now()->getTimestamp();
    }

    public function recordRebuildFailure(Throwable $throwable): void
    {
        try {
            $this->files->ensureDirectoryExists($this->cacheDirectory);
            $this->files->replace($this->rebuildFailedPath(), $throwable::class . PHP_EOL);
        } catch (Throwable) {
            // A read-only cache directory still leaves the identity mismatch to report.
        }
    }

    public function state(): PackageCacheState
    {
        if (! is_file($this->cachePath())) {
            return PackageCacheState::Missing;
        }

        if ($this->rebuildFailure() !== null) {
            return PackageCacheState::RebuildFailed;
        }

        // Composer writes its record after it has deleted files, so a removal that was cut off can leave the two alike.
        return $this->identity->matches($this->identityPath()) && ! $this->listsPackageWithoutFiles()
            ? PackageCacheState::Current
            : PackageCacheState::Stale;
    }

    /** The exception class the last automatic rebuild failed with, when it failed. */
    public function rebuildFailure(): ?string
    {
        $path = $this->rebuildFailedPath();

        if (! is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);
        $class = is_string($contents) ? trim($contents) : '';

        return $class !== '' ? $class : 'an unknown error';
    }

    /** One sentence an operator can act on, for the state given. */
    public function describe(PackageCacheState $state): string
    {
        return match ($state) {
            PackageCacheState::Current => 'The Capell package cache matches the installed Composer packages.',
            PackageCacheState::Missing => 'No Capell package cache has been built, so production web requests refuse to boot.',
            PackageCacheState::Stale => 'The installed Composer packages changed after the Capell package cache was built, so new packages are missing from the site and removed ones are left out.',
            PackageCacheState::RebuildFailed => sprintf('The automatic rebuild of the Capell package cache after composer install failed with %s, so the cache may still describe the packages installed before.', $this->rebuildFailure() ?? 'an unknown error'),
        };
    }

    public function cachePath(): string
    {
        return $this->cacheDirectory . '/' . self::CACHE_FILE;
    }

    public function themeChainPath(): string
    {
        return $this->cacheDirectory . '/capell-theme-chain.php';
    }

    public function identityPath(): string
    {
        return $this->cacheDirectory . '/' . self::IDENTITY_FILE;
    }

    public function rebuildFailedPath(): string
    {
        return $this->cacheDirectory . '/' . self::REBUILD_FAILED_FILE;
    }

    private function listsPackageWithoutFiles(): bool
    {
        try {
            $listed = $this->files->getRequire($this->cachePath());
        } catch (Throwable) {
            return false;
        }

        return is_array($listed) && array_any($listed, static function (mixed $entry, int|string $name): bool {
            $path = is_array($entry) ? ($entry['installPath'] ?? null) : null;

            return ListedPackageFiles::areGone((string) $name, is_string($path) ? $path : null);
        });
    }

    private function rebuildExpectedPath(): string
    {
        return $this->cacheDirectory . '/' . self::REBUILD_EXPECTED_FILE;
    }
}
