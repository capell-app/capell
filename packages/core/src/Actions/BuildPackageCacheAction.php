<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Actions\Runtime\BuildRuntimeRoleProviderManifestsAction;
use Capell\Core\Exceptions\PackagesLeftOutException;
use Capell\Core\Support\Console\StoredCommandList;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\Manifest\ManifestLoader;
use Capell\Core\Support\Manifest\ThemeManifestKey;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\Support\PackageRegistry\PackageCacheFreshness;
use Capell\Core\Support\Process\ArtisanSubprocessRunner;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Core\ThemeStudio\Discovery\LocalAppThemeDefinitionRepository;
use Composer\InstalledVersions;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Env;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use OutOfBoundsException;
use RuntimeException;

/**
 * @method static void run(array<string, CapellManifestData>|null $manifests = null)
 */
class BuildPackageCacheAction
{
    use AsFake;
    use AsObject;

    /** Tells the second process that it is one, so that it never starts a third. */
    public const string SECOND_PROCESS = 'CAPELL_PACKAGE_CACHE_SECOND_PROCESS';

    /** What working out the packages takes on a site with all of them, and some room. */
    private const int MEMORY_FOR_THE_PACKAGES = 24 * 1024 * 1024;

    private const int SECOND_PROCESS_TIMEOUT_SECONDS = 300;

    public function __construct(
        private readonly Application $application,
        private readonly Filesystem $files,
        private readonly ManifestLoader $manifestLoader,
        private readonly LocalAppThemeDefinitionRepository $localAppThemes,
        private readonly BuildRuntimeRoleProviderManifestsAction $buildRuntimeRoleProviderManifests,
        private readonly PackageCacheFreshness $freshness,
        private readonly StoredCommandList $commands,
        private readonly ProcessFactoryInterface $processes,
    ) {}

    /** @param array<string, CapellManifestData>|null $manifests */
    public function handle(?array $manifests = null): void
    {
        // A cache built now would be without a package that composer.lock asks for, and nothing would miss it any more.
        $leftOut = $this->freshness->leftOut();
        throw_if($leftOut !== [], RuntimeException::class, PackagesLeftOutException::describe($leftOut));

        if ($manifests === null && $this->needsSecondProcess()) {
            $this->commands->store();
            $this->buildInSecondProcess();

            return;
        }

        // Taken before discovery, so a Composer change made while the cache is built is reported as stale.
        $installed = $this->freshness->snapshot();
        $manifests ??= $this->manifestLoader->discover();

        // Everything that can go wrong comes before the first of the two lists is replaced, and the package list goes
        // last: after a failure the site still runs on the list it had.
        $packages = $this->packages($manifests);
        $themeChains = $this->themeChains($manifests);
        $this->localAppThemes->writeCache();
        $this->buildRuntimeRoleProviderManifests->run();
        $this->commands->store();

        $this->replace('cache/capell-theme-chain.php', $themeChains);
        $this->replace('cache/capell-package-manifests.php', $packages);
        $this->freshness->recordBuilt($installed);
    }

    /**
     * Until the names of the commands are stored, this process holds the class of every command. On a site with many
     * packages that leaves too little of PHP's usual 128 MB for the packages. A process that starts after the names
     * are stored has room for them.
     */
    private function needsSecondProcess(): bool
    {
        $limit = ini_parse_quantity(ini_get('memory_limit'));

        return $limit > 0
            && $limit - memory_get_usage(true) < self::MEMORY_FOR_THE_PACKAGES
            && $this->application->runningInConsole()
            && ! is_file($this->commands->path())
            && Env::get(self::SECOND_PROCESS) === null;
    }

    private function buildInSecondProcess(): void
    {
        $lastLine = '';
        $exitCode = new ArtisanSubprocessRunner($this->processes)->run(
            ['capell:package-cache', '--no-interaction'],
            static function (string $line) use (&$lastLine): void {
                $lastLine = $line;
            },
            self::SECOND_PROCESS_TIMEOUT_SECONDS,
            [self::SECOND_PROCESS => '1'],
        );

        throw_if($exitCode !== 0, RuntimeException::class, sprintf('capell:package-cache ended with exit code %d. %s', $exitCode, $lastLine));
    }

    /** @param array<string, mixed> $list */
    private function replace(string $path, array $list): void
    {
        $this->files->replace(
            $this->application->bootstrapPath($path),
            '<?php return ' . var_export($list, return: true) . ';' . PHP_EOL,
        );
    }

    /**
     * @param  array<string, CapellManifestData>  $manifests
     * @return array<string, array<string, mixed>>
     */
    private function packages(array $manifests): array
    {
        return array_map(
            fn (CapellManifestData $manifest): array => $manifest->toArray(),
            $manifests,
        );
    }

    /**
     * @param  array<string, CapellManifestData>  $manifests
     * @return array<string, list<string>>
     */
    private function themeChains(array $manifests): array
    {
        $registry = new CapellPackageRegistry;
        $registry->fill($manifests);

        $chain = [];

        foreach ($manifests as $manifest) {
            if ($manifest->kind !== 'theme') {
                continue;
            }

            $chain[ThemeManifestKey::resolve($manifest)] = $this->walkChain($manifest, $registry);
        }

        return $chain;
    }

    /**
     * @param  list<string>  $visitedPackages
     * @return list<string>
     */
    private function walkChain(
        CapellManifestData $manifest,
        CapellPackageRegistry $registry,
        array $visitedPackages = [],
    ): array {
        if (in_array($manifest->name, $visitedPackages, true)) {
            throw new OutOfBoundsException(sprintf('Theme inheritance cycle detected for [%s].', $manifest->name));
        }

        $visitedPackages[] = $manifest->name;

        $viewPath = $this->resolveViewPath($manifest);
        $paths = $viewPath !== '' ? [$viewPath] : [];

        if ($manifest->extends === null) {
            return $paths;
        }

        $parent = $this->resolveParentManifest($manifest->extends, $registry);

        if (! $parent instanceof CapellManifestData) {
            throw new OutOfBoundsException(sprintf(
                'Theme package [%s] extends missing package [%s].',
                $manifest->name,
                $manifest->extends,
            ));
        }

        return array_merge($paths, $this->walkChain($parent, $registry, $visitedPackages));
    }

    private function resolveParentManifest(string $extends, CapellPackageRegistry $registry): ?CapellManifestData
    {
        $parent = $registry->get($extends);

        if ($parent instanceof CapellManifestData) {
            return $parent;
        }

        foreach ($registry->all() as $candidate) {
            if ($candidate->kind === 'theme' && $candidate->themeKey === $extends) {
                return $candidate;
            }
        }

        return null;
    }

    private function resolveViewPath(CapellManifestData $manifest): string
    {
        try {
            $installPath = InstalledVersions::getInstallPath($manifest->name);
        } catch (OutOfBoundsException) {
            $installPath = null;
        }

        $installPath ??= $manifest->installPath;

        if ($installPath === null) {
            return '';
        }

        return rtrim($installPath, '/') . '/resources/views';
    }
}
