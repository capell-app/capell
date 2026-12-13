<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Static;

use Capell\Core\Contracts\PublicRead\PublicArtefactFence;
use Capell\Core\Support\Filesystem\DirectoryCreator;
use Capell\Core\Support\PublicRead\PublicArtefactPermit;
use Closure;
use Composer\InstalledVersions;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Override;
use RuntimeException;
use Symfony\Component\Finder\Finder;

final class StaticPageArtifactStore implements PublicArtefactFence
{
    /** @var array<string, true> Ownership lock files this process holds. */
    private static array $heldLocks = [];

    public function root(): string
    {
        $configuredPath = config('capell-frontend.static_artifacts_path');

        return is_string($configuredPath) && $configuredPath !== ''
            ? $configuredPath
            : storage_path('framework/capell-static-artifacts');
    }

    public function manifestPath(): string
    {
        return $this->root() . '/manifest.json';
    }

    public function livewireVersion(): string
    {
        $version = InstalledVersions::getVersion('livewire/livewire');
        throw_unless(is_string($version) && $version !== '', RuntimeException::class, 'The installed Livewire version cannot be determined.');

        return $version;
    }

    public function hasCurrentLivewireVersion(): bool
    {
        if (File::exists($this->manifestPath())) {
            return ($this->readManifest()['livewire_version'] ?? null) === $this->livewireVersion();
        }

        if (! File::isDirectory($this->root())) {
            return true;
        }

        // An absent receipt does not make previously exported snapshots safe.
        return ! Finder::create()->files()->ignoreDotFiles(false)->ignoreVCS(false)->name('/\.html$/i')->in($this->root())->hasResults();
    }

    public function assertCurrentLivewireVersion(): void
    {
        throw_unless($this->hasCurrentLivewireVersion(), RuntimeException::class, __('capell-frontend::messages.static_livewire_version_changed'));
    }

    public function invalidateStaleLivewireExport(): bool
    {
        return $this->exclusive(function (): bool {
            if ($this->hasCurrentLivewireVersion()) {
                return false;
            }

            // Keep the publication gate closed even after all old HTML is gone.
            // Invalidate before withdrawing bytes, so an interrupted purge fails closed.
            $manifest = $this->readManifest();
            $manifest['livewire_version'] = null;
            $this->writeManifest($manifest);
            // The web server serves these files without consulting the manifest.
            $this->forgetObsoleteHtml([]);

            return true;
        });
    }

    /** @param list<string> $retainedFiles */
    public function forgetObsoleteHtml(array $retainedFiles): void
    {
        $this->withOwnershipLock(function (array $ownership) use ($retainedFiles): void {
            $retained = array_fill_keys($retainedFiles, true);

            foreach (Finder::create()->files()->ignoreDotFiles(false)->ignoreVCS(false)->name('/\.html$/i')->in($this->root()) as $file) {
                $relative = $file->getRelativePathname();
                if (isset($retained[$relative])) {
                    continue;
                }

                $this->forgetHtml($relative);
                throw_if(File::exists($file->getPathname()), RuntimeException::class, __('capell-frontend::messages.static_artifact_write_failed', ['path' => $relative]));
                unset($ownership[$relative]);
            }

            $this->writeOwnership($ownership);
        });
    }

    /**
     * The ownership lock: held by every export write (through
     * PublishPublicArtefactAction) and every purge, with no lease.
     */
    #[Override]
    public function exclusive(Closure $callback): mixed
    {
        return $this->withOwnershipLock(static fn (array $ownership): mixed => $callback());
    }

    #[Override]
    public function fenceIdentity(): string
    {
        return 'static:' . $this->ownershipPath();
    }

    /**
     * Static exports are served without Laravel, so every write needs the
     * permit PublishPublicArtefactAction issues under this store's lock.
     */
    public function putHtml(PublicArtefactPermit $permit, string $file, string $contents): void
    {
        $permit->assertActiveFor($this);
        $path = $this->pathWithinRoot($file);

        $this->writeAtomically($path, $contents);
    }

    /** Ownership is private and cumulative; the public manifest is only a receipt. */
    public function putOwnedHtml(PublicArtefactPermit $permit, string $file, string $contents, int $siteId): void
    {
        $permit->assertActiveFor($this);
        $this->withOwnershipLock(function (array $ownership) use ($permit, $file, $contents, $siteId): void {
            // Persist before publishing bytes, retaining former owners in case
            // replacement fails and leaves their previous content on disk.
            $this->pathWithinRoot($file);
            throw_unless($siteId > 0, InvalidArgumentException::class, 'Static artifact ownership requires a site.');
            $relative = ltrim($file, '/');
            $ownership[$relative] = array_values(array_unique([...($ownership[$relative] ?? []), $siteId]));
            $this->writeOwnership($ownership);
            $this->putHtml($permit, $file, $contents);
        });
    }

    public function ownershipPath(): string
    {
        $this->ensureDirectory($this->root());
        $root = realpath($this->root());
        throw_if($root === false, RuntimeException::class, 'Static artifact root cannot be resolved.');
        $directory = storage_path('framework/capell-static-ownership');
        $this->ensureDirectory($directory, 0700);
        $resolvedDirectory = realpath($directory);
        throw_if($resolvedDirectory === false || str_starts_with($resolvedDirectory . '/', rtrim($root, '/') . '/'), RuntimeException::class, 'Static artifact ownership must be outside the export root.');

        return $resolvedDirectory . '/' . hash('sha256', $root) . '.json';
    }

    public function purgeSite(int $siteId): void
    {
        $this->withOwnershipLock(function (array $ownership) use ($siteId): void {
            $manifest = $this->readManifest();
            $remove = array_fill_keys(array_keys(array_filter($ownership, fn (array $owners): bool => in_array($siteId, $owners, true))), true);
            // Legacy receipts may have been overwritten by another site's export.
            // No fingerprint can recover ownership: remove untracked managed HTML
            // conservatively rather than certify that unknown files are safe.
            foreach (Finder::create()->files()->ignoreDotFiles(false)->ignoreVCS(false)->in($this->root()) as $file) {
                if (strtolower($file->getExtension()) !== 'html') {
                    continue;
                }

                $relative = $file->getRelativePathname();
                if (! isset($ownership[$relative])) {
                    $remove[$relative] = true;
                }
            }

            foreach (($manifest['artifacts'] ?? []) as $artifact) {
                if (is_string($artifact['file'] ?? null) && ! isset($ownership[ltrim($artifact['file'], '/')])) {
                    $remove[ltrim($artifact['file'], '/')] = true;
                }
            }

            foreach (array_keys($remove) as $file) {
                $this->forgetHtml($file);
                throw_if(File::exists($this->pathWithinRoot($file)), RuntimeException::class, 'A private import export could not be removed.');
                unset($ownership[$file]);
            }

            $manifest['artifacts'] = array_values(array_filter($manifest['artifacts'] ?? [], fn (array $artifact): bool => ! isset($remove[ltrim($artifact['file'] ?? '', '/')])));
            if (File::exists($this->manifestPath())) {
                $this->writeManifest($manifest);
            }

            $this->writeOwnership($ownership);
        });
    }

    public function forgetHtml(string $file): void
    {
        // Forgetting a page that was never exported leaves no empty directory behind.
        $path = $this->pathWithinRoot($file, createDirectory: false);

        if (File::exists($path)) {
            File::delete($path);
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    public function writeManifest(array $manifest): void
    {
        $this->ensureDirectory($this->root());
        $this->writeAtomically($this->manifestPath(), json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    public function readManifest(): array
    {
        if (! File::exists($this->manifestPath())) {
            return ['generated_at' => null, 'artifacts' => []];
        }

        $decoded = json_decode(File::get($this->manifestPath()), true);

        return is_array($decoded) ? $decoded : ['generated_at' => null, 'artifacts' => []];
    }

    /**
     * Runs $callback with the current ownership under the ownership lock,
     * re-entering it when this process already holds it.
     *
     * @template T
     *
     * @param  Closure(array<string, list<int>>): T  $callback
     * @return T
     */
    private function withOwnershipLock(Closure $callback): mixed
    {
        $path = $this->ownershipPath();

        if (isset(self::$heldLocks[$path])) {
            return $callback($this->readOwnership($path));
        }

        $lock = fopen($path . '.lock', 'c+');
        throw_if($lock === false, RuntimeException::class, 'Static artifact ownership cannot be locked.');
        $acquired = false;

        try {
            throw_unless(chmod($path . '.lock', 0600) && flock($lock, LOCK_EX), RuntimeException::class, 'Static artifact ownership cannot be locked.');
            $acquired = true;
            self::$heldLocks[$path] = true;

            return $callback($this->readOwnership($path));
        } finally {
            if ($acquired) {
                unset(self::$heldLocks[$path]);
            }

            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array<string, list<int>> */
    private function readOwnership(string $path): array
    {
        $ownership = [];
        if (File::exists($path)) {
            $decoded = json_decode(File::get($path), true, 512, JSON_THROW_ON_ERROR);
            throw_unless(is_array($decoded) && ($decoded['version'] ?? null) === 1 && is_array($decoded['files'] ?? null), RuntimeException::class, 'Static artifact ownership is invalid.');
            foreach ($decoded['files'] as $file => $owners) {
                throw_unless(is_string($file) && is_array($owners) && $owners !== [] && array_is_list($owners) && array_all($owners, fn (mixed $owner): bool => is_int($owner) && $owner > 0), RuntimeException::class, 'Static artifact ownership is invalid.');
                $ownership[$file] = $owners;
            }
        }

        return $ownership;
    }

    /** @param array<string, list<int>> $ownership */
    private function writeOwnership(array $ownership): void
    {
        $this->writeAtomically($this->ownershipPath(), json_encode(['version' => 1, 'files' => $ownership], JSON_THROW_ON_ERROR), 0600);
    }

    private function writeAtomically(string $path, string $contents, ?int $mode = null): void
    {
        // Keep temporary writes beside the destination so the rename stays on the same filesystem.
        $temporaryPath = dirname($path) . '/.static-' . bin2hex(random_bytes(16));
        $message = __('capell-frontend::messages.static_artifact_write_failed', ['path' => $path]);

        try {
            throw_if(File::put($temporaryPath, $contents) !== strlen($contents), RuntimeException::class, $message);
            throw_unless(File::chmod($temporaryPath, $mode ?? (0666 & ~umask())), RuntimeException::class, $message);
            throw_unless(File::move($temporaryPath, $path), RuntimeException::class, $message);
        } finally {
            if (File::exists($temporaryPath)) {
                File::delete($temporaryPath);
            }
        }
    }

    /**
     * Every process that withdraws or writes an export creates these directories on first use, so two
     * of them can race to create the same one; the one that loses must not fail the withdrawal.
     */
    private function ensureDirectory(string $directory, int $mode = 0755): void
    {
        DirectoryCreator::ensure($directory, $mode, 'Static artifact directory cannot be created.');
    }

    private function pathWithinRoot(string $file, bool $createDirectory = true): string
    {
        $relativePath = ltrim($file, '/');

        throw_if($relativePath === ''
            || str_contains($relativePath, "\0")
            || str_contains($relativePath, '\\')
            || in_array('..', explode('/', $relativePath), true), InvalidArgumentException::class, 'Static artifact path must stay inside the artifact root.');

        $root = $this->root();
        $this->ensureDirectory($root);

        $resolvedRootPath = realpath($root);
        $rootPath = $resolvedRootPath !== false ? $resolvedRootPath : $root;
        $path = $rootPath . '/' . $relativePath;
        $directory = dirname($path);

        if ($createDirectory) {
            $this->ensureDirectory($directory);
        }

        $resolvedDirectoryPath = realpath($directory);
        $directoryPath = $resolvedDirectoryPath !== false ? $resolvedDirectoryPath : $directory;

        throw_unless(str_starts_with($directoryPath . '/', rtrim($rootPath, '/') . '/'), InvalidArgumentException::class, 'Static artifact path must stay inside the artifact root.');

        return $path;
    }
}
