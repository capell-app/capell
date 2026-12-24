<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Actions\Runtime\BuildRuntimeRoleProviderManifestsAction;
use Capell\Core\Enums\RuntimeRole;
use Capell\Core\Exceptions\PackageCacheRebuildException;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Composer\ComposerAutoloaderReloader;
use Capell\Core\Support\Composer\ComposerProcessEnvironment;
use Capell\Core\Support\Composer\ComposerStateSnapshot;
use Capell\Core\Support\Deployment\ReleaseRootWriteGuard;
use Capell\Core\Support\Json\JsonCodec;
use Capell\Core\Support\PackageRegistry\PackageCacheFreshness;
use Capell\Core\Support\PackageRegistry\RunningPackageRemoval;
use Capell\Core\Support\Process\ArtisanSubprocessRunner;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Core\Support\Process\RuntimeBinaryResolver;
use Capell\Core\Support\Runtime\RuntimeRoleCachePaths;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\PackageManifest;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Throwable;

/**
 * @method static array{package: string, status: string, message: string, output: string, cache_cleared: bool} run(string $name, ?callable $finalize = null, bool $requiresServerSideTooling = false, ?int $timeoutSeconds = null)
 */
class RemovePackageAction
{
    use AsFake;
    use AsObject;

    private const int PACKAGE_CACHE_TIMEOUT_SECONDS = 300;

    public function __construct(
        private readonly ProcessFactoryInterface $processFactory,
        private readonly Filesystem $files,
        private readonly ReleaseRootWriteGuard $releaseRootWriteGuard = new ReleaseRootWriteGuard,
    ) {}

    /**
     * @return array{package: string, status: string, message: string, output: string, cache_cleared: bool}
     */
    public function handle(
        string $name,
        ?callable $finalize = null,
        bool $requiresServerSideTooling = false,
        ?int $timeoutSeconds = null,
    ): array {
        throw_if($timeoutSeconds !== null && $timeoutSeconds < 1, RuntimeException::class, 'No job time remains for the Composer package removal.');

        $this->assertReleaseRootWritable($requiresServerSideTooling);
        $running = RunningPackageRemoval::begin(app()->bootstrapPath('cache'), $name);

        try {
            return $this->removeAndRebuild($running, $name, $finalize, $timeoutSeconds);
        } finally {
            $running->end();
        }
    }

    /** @return array{package: string, status: string, message: string, output: string, cache_cleared: bool} */
    private function removeAndRebuild(RunningPackageRemoval $running, string $name, ?callable $finalize, ?int $timeoutSeconds): array
    {
        $snapshot = ComposerStateSnapshot::capture($this->files);

        // Keep Laravel's current provider manifest valid while Composer still
        // has the package on disk. Clearing it here lets a concurrent request
        // rebuild the old provider list immediately before Composer removes the
        // provider class, leaving a stale packages.php and a fatal boot until
        // this operation reaches its post-Composer refresh.
        try {
            $this->prepareLaravelPackageManifestForRemoval($name);
        } catch (Throwable $throwable) {
            $this->restoreLaravelPackageManifest();

            throw $throwable;
        }

        $freshness = resolve(PackageCacheFreshness::class);
        if (! app()->environment('production') && ! $this->files->exists($freshness->cachePath())) {
            // Without a cache each request works out the packages for itself, except in production.
            return $this->remove($snapshot, $running, $name, $finalize, $timeoutSeconds);
        }

        $startedAt = hrtime(true);

        try {
            $result = $this->remove($snapshot, $running, $name, $finalize, $timeoutSeconds);
        } catch (Throwable $throwable) {
            $this->rebuildPackageCacheAfterFailure($throwable, $freshness, $timeoutSeconds, $startedAt);

            throw $throwable;
        }

        try {
            $this->rebuildPackageCache($freshness, $timeoutSeconds, $startedAt);
        } catch (Throwable $throwable) {
            // Composer finished, so the removal stands: undoing it would not mend the cache.
            throw PackageCacheRebuildException::afterRemoving($name, $throwable);
        }

        return $result;
    }

    /** @return array{package: string, status: string, message: string, output: string, cache_cleared: bool} */
    private function remove(ComposerStateSnapshot $snapshot, RunningPackageRemoval $running, string $name, ?callable $finalize, ?int $timeoutSeconds): array
    {
        $composerPath = $snapshot->composerPath;
        $lockPath = $snapshot->lockPath;
        $originalComposer = $snapshot->composerContents;
        $composer = new RuntimeBinaryResolver()->composer();
        $command = [...$composer, 'remove', $name, '--no-interaction', '--no-scripts', '--no-plugins', '--no-audit', '--no-progress'];
        $composerSucceeded = false;

        try {
            $bundleUpdate = $this->prepareBundleDeletion($name, $composerPath, $originalComposer);
            if ($bundleUpdate['complete']) {
                return $this->success($name, 'Bundle requirements were already promoted.');
            }

            if ($bundleUpdate['update_members'] !== []) {
                $command = [
                    ...$composer,
                    'update',
                    ...$bundleUpdate['update_members'],
                    '--with-dependencies',
                    '--no-interaction',
                    '--no-scripts',
                    '--no-plugins',
                    // Parity with the Marketplace install runner: a non-interactive
                    // run should not spend its timeout on output nobody reads.
                    '--no-audit',
                    '--no-progress',
                ];
            }

            $process = $this->processFactory->make($command, base_path());

            $process->setEnv(ComposerProcessEnvironment::forInstall($_SERVER));
            $process->setTimeout($timeoutSeconds ?? $this->composerTimeoutSeconds());
            $process->run();

            $this->clearLaravelPackageManifests();

            $errorOutput = $process->getErrorOutput();
            $standardOutput = $process->getOutput();

            throw_unless($process->isSuccessful(), RuntimeException::class, $this->safeComposerFailureMessage());
            $composerSucceeded = true;

            throw_if(($standardOutput === '' || $standardOutput === '0') && ($errorOutput === '' || $errorOutput === '0'), RuntimeException::class, sprintf("Package '%s' removal produced no output.", $name));

            $this->assertPackageAbsentFromLock($name, $lockPath);
            $this->refreshRuntimeRoleManifests();
            if ($finalize !== null) {
                $finalize();
            }

            return $this->success($name, $standardOutput);
        } catch (Throwable $throwable) {
            // The lock file asks for them again seconds before their files are back.
            $running->add($snapshot->packagesGoneFromLock());
            $snapshot->restoreFiles();

            if ($composerSucceeded) {
                try {
                    $snapshot->restoreInstalledPackages($this->processFactory);
                } catch (Throwable) {
                    $snapshot->restoreFiles();

                    throw new RuntimeException('Composer files were restored after package removal failed, but the installed package graph could not be recovered. '
                    . 'Composer output was withheld because it may contain credentials. Installed dependencies may not match composer.lock. '
                    . 'Run "composer install --no-interaction --no-scripts" from the application root in a trusted terminal.', $throwable->getCode(), previous: $throwable);
                }
            }

            try {
                $this->restoreLaravelPackageManifest();
            } catch (Throwable $manifestThrowable) {
                throw new RuntimeException(
                    sprintf(
                        'Composer package removal failed and the previous package graph was restored, but Laravel package discovery could not be rebuilt. Removal error: %s Package discovery error: %s',
                        $throwable->getMessage(),
                        $manifestThrowable->getMessage(),
                    ),
                    $manifestThrowable->getCode(),
                    previous: $manifestThrowable,
                );
            }

            throw $throwable;
        }
    }

    /**
     * Writes the package cache again in a fresh process, because this one loaded its classes and its list of packages
     * before Composer changed them. The new files replace the old ones in one step. Until then visitors get the old
     * list, which is safe: a listed package that composer.lock no longer has is passed over once its files are gone.
     */
    private function rebuildPackageCache(PackageCacheFreshness $freshness, ?int $timeoutSeconds, int $startedAt): void
    {
        $timeout = self::PACKAGE_CACHE_TIMEOUT_SECONDS;
        if ($timeoutSeconds !== null) {
            $spent = intdiv(hrtime(true) - $startedAt, 1_000_000_000);
            $timeout = max(1, min($timeout, $timeoutSeconds - $spent));
        }

        $exitCode = new ArtisanSubprocessRunner($this->processFactory)
            ->run(['capell:package-cache', '--no-interaction'], static fn (string $line): null => null, $timeout);

        throw_if($exitCode !== 0, RuntimeException::class, sprintf('capell:package-cache ended with exit code %d.', $exitCode));

        // The other process cannot clear what this server's PHP keeps in memory.
        array_map($this->invalidateOpcache(...), [$freshness->cachePath(), $freshness->themeChainPath(), $freshness->identityPath()]);
    }

    /** The removal's own error comes first; a cache that cannot be built either is added to it. */
    private function rebuildPackageCacheAfterFailure(Throwable $failure, PackageCacheFreshness $freshness, ?int $timeoutSeconds, int $startedAt): void
    {
        try {
            $this->rebuildPackageCache($freshness, $timeoutSeconds, $startedAt);
        } catch (Throwable) {
            throw new RuntimeException(
                $failure->getMessage() . ' The Capell package cache could not be built again either. ' . PackageCacheRebuildException::REMEDY,
                previous: $failure,
            );
        }
    }

    /**
     * A removal rewrites composer.json, composer.lock and vendor/, and deletes
     * cached manifests under bootstrap/cache, so it is exactly as destructive to
     * an immutable release root as an install is. The install path has always
     * refused those hosts; without this the same host would silently permit the
     * removal, and the asymmetry is the bug.
     *
     * CAPELL_SERVER_SIDE_TOOLING is a property of the call site rather than of
     * the removal, so the caller decides. It gates unattended Composer writes
     * driven by an HTTP request — the admin panel's package deletion — and must
     * stay false for `capell:install` and the uninstall command, which an
     * operator triggers directly and which would otherwise force every operator
     * to set the variable.
     */
    private function assertReleaseRootWritable(bool $requiresServerSideTooling): void
    {
        $this->releaseRootWriteGuard->assertWritable(
            operation: 'Removing a package with Composer',
            relativePaths: ['composer.json', 'composer.lock', 'vendor', 'bootstrap/cache'],
            requiresServerSideTooling: $requiresServerSideTooling,
        );
    }

    /**
     * The same budget every other Composer run on this host gets.
     *
     * Read from `capell.process.composer.timeout_seconds` rather than carrying a
     * literal of its own: a removal is the same kind of work as an install, on
     * the same network, against the same vendor directory, and the queued
     * uninstall runs it inside a job whose whole timeout chain is derived from
     * this key. A second, smaller number here would have made the removal the
     * one Composer operation that timed out on a host the operator had already
     * tuned — and it would have done so 300 seconds into an uninstall that had
     * already run the extension's lifecycle.
     */
    private function composerTimeoutSeconds(): int
    {
        $configured = config('capell.process.composer.timeout_seconds', 600);

        return is_numeric($configured) && (int) $configured > 0 ? (int) $configured : 600;
    }

    private function safeComposerFailureMessage(): string
    {
        return 'Composer could not complete the package removal. Composer output was withheld because it may contain credentials. '
            . 'Run the removal from the application root in a trusted terminal, resolve the reported Composer error, then retry.';
    }

    private function assertPackageAbsentFromLock(string $name, string $lockPath): void
    {
        if (! $this->files->exists($lockPath)) {
            return;
        }

        $lock = json_decode($this->files->get($lockPath), true, flags: JSON_THROW_ON_ERROR);
        throw_unless(is_array($lock), RuntimeException::class, 'The application composer.lock file is invalid.');

        foreach (['packages', 'packages-dev'] as $section) {
            $packages = is_array($lock[$section] ?? null) ? $lock[$section] : [];

            foreach ($packages as $package) {
                if (is_array($package) && ($package['name'] ?? null) === $name) {
                    throw new RuntimeException(sprintf("Package '%s' remains installed in composer.lock.", $name));
                }
            }
        }
    }

    /**
     * @return array{complete: bool, update_members: list<string>}
     */
    private function prepareBundleDeletion(string $name, string $composerPath, ?string $composerContents): array
    {
        if (! CapellCore::hasPackage($name) || CapellCore::getPackage($name)->getKind() !== 'bundle') {
            return ['complete' => false, 'update_members' => []];
        }

        throw_if($composerContents === null, RuntimeException::class, 'The application composer.json file is unavailable.');

        $bundle = CapellCore::getPackage($name);
        $composer = json_decode($composerContents, true, flags: JSON_THROW_ON_ERROR);
        throw_unless(is_array($composer), RuntimeException::class, 'The application composer.json file is invalid.');

        $require = is_array($composer['require'] ?? null) ? $composer['require'] : [];
        $requireDev = is_array($composer['require-dev'] ?? null) ? $composer['require-dev'] : [];
        $bundleWasDirect = array_key_exists($name, $require) || array_key_exists($name, $requireDev);
        $constraints = $this->bundleMemberConstraints($bundle->path);
        $promoted = [];

        foreach ($bundle->getRequirements() as $memberName) {
            if (array_key_exists($memberName, $require)) {
                continue;
            }

            if (array_key_exists($memberName, $requireDev)) {
                continue;
            }

            $require[$memberName] = $constraints[$memberName] ?? '^1.0';
            $promoted[] = $memberName;
        }

        if (! $bundleWasDirect && $promoted === []) {
            return ['complete' => false, 'update_members' => array_values($bundle->getRequirements())];
        }

        ksort($require);
        $composer['require'] = $require;
        $encoded = JsonCodec::encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        $this->files->replace($composerPath, $encoded);

        return ['complete' => false, 'update_members' => $bundleWasDirect ? [] : $promoted];
    }

    /** @return array<string, string> */
    private function bundleMemberConstraints(?string $packagePath): array
    {
        if ($packagePath === null || ! $this->files->exists($packagePath . '/composer.json')) {
            return [];
        }

        $composer = json_decode($this->files->get($packagePath . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $require = is_array($composer['require'] ?? null) ? $composer['require'] : [];

        return array_filter($require, static fn (mixed $constraint, mixed $package): bool => is_string($package) && is_string($constraint), ARRAY_FILTER_USE_BOTH);
    }

    /** @return array{package: string, status: string, message: string, output: string, cache_cleared: bool} */
    private function success(string $name, string $output): array
    {
        CapellCore::clearExtensionCache();

        return [
            'package' => $name,
            'status' => 'removed',
            'message' => sprintf("Package '%s' removed successfully.", $name),
            'output' => $output,
            'cache_cleared' => true,
        ];
    }

    /**
     * Composer runs with --no-scripts here too, so nothing replays the
     * application's post-autoload-dump chain after a removal.
     *
     * Laravel's package and service manifests, including generated role-specific
     * copies, are invalidated here. Role manifests are rebuilt after removal so
     * a later request cannot load a provider whose package is gone.
     *
     * Capell's own package cache is not among them. A production web request may
     * not work out the packages for itself, so a missing cache takes every page
     * down. handle() has a fresh process write the new one over it instead.
     *
     * The rest was left open by Task 2 and is settled as follows.
     *
     * The replay itself belongs to the caller, not here. Capell cannot
     * enumerate an application's post-autoload-dump chain — the application is
     * a different repository — and replaying it means running the host's own
     * scripts in a subprocess with a time budget, which this action has no
     * business owning: `capell:install` and `capell:extension-uninstall` are run
     * by an operator whose terminal is about to run Composer properly anyway,
     * and the admin panel's in-request path has no budget to spend. The one
     * caller that both needs it and can afford it is the queued uninstall, and
     * RunMarketplaceUninstallAttemptJob does it there, on the same shared
     * implementation an install uses. So the gap is closed where it matters and
     * not paid for where it does not.
     *
     * bootstrap/cache/config.php is deliberately still left alone. A removed
     * package leaves stale values behind rather than references to classes that
     * no longer exist, so it does not fatal; dropping a host's cached config as
     * a side effect of a package removal is a larger behaviour change than the
     * risk warrants, and the queued path's health check boots a fresh process
     * against exactly that cached config before declaring success — so a host
     * where it genuinely mattered fails loudly and rolls back rather than
     * silently carrying stale values. Republishing or clearing it stays the
     * operator's deploy step.
     *
     * Assets a removed plugin published into public/ are also left. They are
     * inert files, deleting them cannot be done safely — nothing records which
     * of them the package actually put there, and a wrong guess deletes an
     * operator's own file — and the same deploy step that rebuilds the config
     * cache is where a host that cares about them cleans up.
     */
    private function clearLaravelPackageManifests(): void
    {
        if ($this->shouldPreserveLaravelPackageManifestCacheFiles()) {
            return;
        }

        $paths = [
            base_path('bootstrap/cache/packages.php'),
            base_path('bootstrap/cache/services.php'),
        ];

        foreach (RuntimeRole::deploymentRoles() as $role) {
            $paths[] = app()->bootstrapPath('cache/capell-runtime/' . $role->value . '/packages.php');
            $paths[] = app()->bootstrapPath('cache/capell-runtime/' . $role->value . '/services.php');
        }

        $this->files->delete($paths);
        foreach ($paths as $path) {
            $this->invalidateOpcache($path);
        }
    }

    /**
     * Stop new requests from loading the provider Composer is about to remove.
     *
     * The package is still on disk at this point, so replacing packages.php
     * before deleting services.php is safe in both directions: a request that
     * wins the first race sees the old, still-loadable provider; one that wins
     * the second rebuilds the service manifest from the provider list with the
     * package already absent. Composer can then remove the files without a
     * request ever seeing a cache that points at a missing class.
     */
    private function prepareLaravelPackageManifestForRemoval(string $name): void
    {
        if ($this->shouldPreserveLaravelPackageManifestCacheFiles()) {
            return;
        }

        $manifestPath = base_path('bootstrap/cache/packages.php');

        if (! $this->files->isDirectory(dirname($manifestPath))) {
            return;
        }

        $packageManifest = $this->laravelPackageManifest($manifestPath);
        $packageManifest->build();

        $packages = $this->files->getRequire($manifestPath);

        throw_unless(is_array($packages), RuntimeException::class, 'Laravel package discovery did not produce a valid package manifest.');

        unset($packages[$name]);
        $this->forgetInstallIdentities();

        $this->files->replace(
            $manifestPath,
            '<?php return ' . var_export($packages, return: true) . ';' . PHP_EOL,
        );
        $this->invalidateOpcache($manifestPath);

        $servicesPath = base_path('bootstrap/cache/services.php');
        $servicesExisted = $this->files->exists($servicesPath);
        $servicesDeleted = $this->files->delete($servicesPath);
        throw_if($servicesExisted && ! $servicesDeleted, RuntimeException::class, 'Unable to clear the Laravel service manifest before package removal.');
        $this->invalidateOpcache($servicesPath);
        $packageManifest->manifest = $packages;

        foreach (RuntimeRole::deploymentRoles() as $role) {
            $directory = app()->bootstrapPath('cache/capell-runtime/' . $role->value);
            $rolePackagesPath = $directory . '/packages.php';
            if ($this->files->exists($rolePackagesPath)) {
                $rolePackages = $this->files->getRequire($rolePackagesPath);
                throw_unless(is_array($rolePackages), RuntimeException::class, 'The runtime role package manifest is invalid.');
                unset($rolePackages[$name]);
                $this->files->replace($rolePackagesPath, '<?php return ' . var_export($rolePackages, return: true) . ';' . PHP_EOL);
                $this->invalidateOpcache($rolePackagesPath);
            }

            $roleServicesPath = $directory . '/services.php';
            $roleServicesExisted = $this->files->exists($roleServicesPath);
            $roleServicesDeleted = $this->files->delete($roleServicesPath);
            throw_if($roleServicesExisted && ! $roleServicesDeleted, RuntimeException::class, 'Unable to clear a runtime role service manifest before package removal.');
            $this->invalidateOpcache($roleServicesPath);
        }

        // A visitor may have written the records again in between.
        $this->forgetInstallIdentities();
    }

    /**
     * The note of the running removal keeps the package out meanwhile. Without these records every request compares the
     * lists with the installed packages, so a removal that is cut off before Composer began does not lose the package.
     */
    private function forgetInstallIdentities(): void
    {
        $paths = new RuntimeRoleCachePaths(app());

        foreach ([$paths->sourceInstallIdentity(), ...array_map($paths->installIdentity(...), RuntimeRole::deploymentRoles())] as $path) {
            $this->files->delete($path);
            $this->invalidateOpcache($path);
        }
    }

    /** Restore the provider cache when Composer did not complete the removal. */
    private function restoreLaravelPackageManifest(): void
    {
        if ($this->shouldPreserveLaravelPackageManifestCacheFiles()) {
            return;
        }

        ComposerAutoloaderReloader::reload();

        $manifestPath = base_path('bootstrap/cache/packages.php');

        if (! $this->files->isDirectory(dirname($manifestPath))) {
            return;
        }

        $packageManifest = $this->laravelPackageManifest($manifestPath);
        $packageManifest->build();
        $this->invalidateOpcache($manifestPath);

        $packages = $this->files->getRequire($manifestPath);
        throw_unless(is_array($packages), RuntimeException::class, 'Laravel package discovery did not restore a valid package manifest.');
        $packageManifest->manifest = $packages;

        $servicesPath = base_path('bootstrap/cache/services.php');
        $this->files->delete($servicesPath);
        $this->invalidateOpcache($servicesPath);

        foreach (RuntimeRole::deploymentRoles() as $role) {
            foreach (['packages.php', 'services.php'] as $file) {
                $path = app()->bootstrapPath('cache/capell-runtime/' . $role->value . '/' . $file);
                $this->files->delete($path);
                $this->invalidateOpcache($path);
            }
        }

        $this->refreshRuntimeRoleManifests();
    }

    private function refreshRuntimeRoleManifests(): void
    {
        if ($this->shouldPreserveLaravelPackageManifestCacheFiles()
            || ! $this->files->exists(app()->bootstrapPath('cache/capell-runtime/manifest.php'))) {
            return;
        }

        ComposerAutoloaderReloader::reload();
        BuildRuntimeRoleProviderManifestsAction::run();
    }

    /**
     * Long-lived PHP workers may otherwise keep requiring the provider list
     * that existed before the atomic replacement. A restricted opcache API is
     * a refresh limitation, not a package-removal failure.
     */
    private function invalidateOpcache(string $path): void
    {
        clearstatcache(true, $path);

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
    }

    /**
     * Tests and maintenance commands may temporarily point Laravel at a
     * different application root. Reuse the container manifest only while it
     * represents that root; otherwise build an isolated manifest for the
     * current Composer consumer.
     */
    private function laravelPackageManifest(string $manifestPath): PackageManifest
    {
        $registered = resolve(PackageManifest::class);

        if ($registered->basePath === base_path() && $registered->manifestPath === $manifestPath) {
            return $registered;
        }

        return new PackageManifest($this->files, base_path(), $manifestPath);
    }

    /**
     * Under Testbench the application boots from a skeleton whose cached package manifests the
     * test harness relies on. Match the skeleton by name rather than by its vendor path, because
     * parallel test processes boot from per-process copies of it.
     */
    private function shouldPreserveLaravelPackageManifestCacheFiles(): bool
    {
        return app()->runningUnitTests()
            && str_contains(app()->bootstrapPath(), 'testbench');
    }
}
