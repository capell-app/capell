<?php

declare(strict_types=1);

namespace Capell\Core\Support\Bootstrap;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptRegistry;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\Manifest\Exceptions\InvalidManifestException;
use Capell\Core\Support\Manifest\ManifestLoader;
use Capell\Core\Support\PackageRegistry\CapellPackageLoader;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\Support\PackageRegistry\ListedPackageFiles;
use Capell\Core\Support\PackageRegistry\UnloadablePackages;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Throwable;

final readonly class PackageRegistryBootstrapper
{
    public function __construct(
        private Application $app,
        private ManifestLoader $manifestLoader,
    ) {}

    public function bootstrap(): void
    {
        $this->bindLifecycleModelContext();

        $registry = $this->app->make(CapellPackageRegistry::class);
        $cachePath = $this->app->bootstrapPath('cache/capell-package-manifests.php');
        $manifests = $this->manifests($cachePath);

        $registry->fill([
            ...$registry->all(),
            ...$manifests,
        ]);
        foreach ($manifests as $manifest) {
            CapellCore::registerManifestPackage(
                $manifest,
                CapellCore::getInstalledPrettyVersion($manifest->name),
            );
        }

        new CapellPackageLoader(
            $this->app,
            $registry,
            receipts: $this->app->make(ExtensionContributionReceiptRegistry::class),
        )->loadProviders();
    }

    private function bindLifecycleModelContext(): void
    {
        if (Container::getInstance() !== $this->app
            || $this->app->isBooted()
            || ! $this->app->bound('db')
            || ! $this->app->bound('events')) {
            return;
        }

        // Lifecycle gates query models before Laravel's database provider boots.
        // A refreshed application must not retain a previous, flushed container.
        Model::setConnectionResolver($this->app->make(ConnectionResolverInterface::class));
        Model::setEventDispatcher($this->app->make(Dispatcher::class));
    }

    /** @return array<string, CapellManifestData> */
    private function manifests(string $cachePath): array
    {
        if (file_exists($cachePath)) {
            // `composer require` adds packages without touching this cache. Outside production a cache
            // older than Composer's install record would hide them, so rediscover instead. Production,
            // console included, keeps the deployed cache: a vendor tree unpacked after
            // capell:package-cache must not turn every boot into a full discovery.
            if (! $this->app->environment('production') && $this->composerChangedSince($cachePath)) {
                return $this->manifestLoader->discover();
            }

            return $this->cachedManifests($cachePath);
        }

        if ($this->canDiscoverOnDemand()) {
            return $this->manifestLoader->discover();
        }

        throw new RuntimeException('The Capell package manifest cache is missing. Run [php artisan capell:package-cache] during deployment.');
    }

    /**
     * Discovery walks every installed package's manifest, which is far too
     * expensive to repeat on each web request — so production keeps the hard
     * failure, making a skipped deploy step loud rather than quietly slow.
     * Outside production that cost does not matter and a 500 on every page
     * does, so rebuild on demand instead.
     */
    private function canDiscoverOnDemand(): bool
    {
        if ($this->app->runningInConsole()) {
            return true;
        }

        return ! $this->app->environment('production');
    }

    private function composerChangedSince(string $cachePath): bool
    {
        $installedPath = $this->app->basePath('vendor/composer/installed.json');

        if (! is_file($installedPath)) {
            return false;
        }

        clearstatcache(true, $installedPath);
        clearstatcache(true, $cachePath);

        return filemtime($installedPath) > filemtime($cachePath);
    }

    /** @return array<string, CapellManifestData> */
    private function cachedManifests(string $cachePath): array
    {
        try {
            return $this->readCachedManifests($cachePath);
        } catch (Throwable) {
            // A first failure is ambiguous. The file may be genuinely corrupt,
            // or the read may have been torn — truncated reads happen on
            // virtualised and network filesystems, and surface as a ParseError
            // past the end of the file, exactly like real corruption. Deleting
            // on the first failure turns a retryable glitch into an outage that
            // lasts until someone reruns the command by hand, so re-read once:
            // a torn read will not reproduce, genuine corruption will.
        }

        clearstatcache(true, $cachePath);

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($cachePath, true);
        }

        try {
            return $this->readCachedManifests($cachePath);
        } catch (Throwable $throwable) {
            // Production keeps the file: capell:package-cache writes over it, and until then a visitor's request could
            // not build another.
            if (! $this->app->environment('production')) {
                @unlink($cachePath);
            }

            if ($this->canDiscoverOnDemand()) {
                return $this->manifestLoader->discover();
            }

            throw new RuntimeException('The Capell package manifest cache is invalid. Run [php artisan capell:package-cache] during deployment.', $throwable->getCode(), previous: $throwable);
        }
    }

    /** @return array<string, CapellManifestData> */
    private function readCachedManifests(string $cachePath): array
    {
        $cached = require $cachePath;

        throw_unless(is_array($cached), InvalidManifestException::class, 'Cached Capell package manifest must return an array.');

        $manifests = [];
        $unloadable = $this->app->make(UnloadablePackages::class);

        foreach ($cached as $name => $entry) {
            $path = is_array($entry) ? ($entry['installPath'] ?? null) : null;

            if ($unloadable->isLeaving((string) $name)) {
                continue;
            }

            // Composer deletes a package seconds before this list is built again. The other packages still load. One that
            // the site should have stays on the list, and stops the request when its provider cannot be loaded.
            if (ListedPackageFiles::areGone((string) $name, is_string($path) ? $path : null)) {
                if ($unloadable->mayLeaveOut((string) $name)) {
                    continue;
                }

                $unloadable->noteIncomplete((string) $name);
            }

            $manifests[$name] = $this->normalizeCachedManifest($entry);
        }

        return $manifests;
    }

    private function normalizeCachedManifest(mixed $manifest): CapellManifestData
    {
        if ($manifest instanceof CapellManifestData) {
            return $manifest;
        }

        throw_unless(is_array($manifest), InvalidManifestException::class, 'Cached Capell package entries must be manifest arrays.');

        return CapellManifestData::fromArray($manifest);
    }
}
