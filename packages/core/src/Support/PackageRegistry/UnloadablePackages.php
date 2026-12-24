<?php

declare(strict_types=1);

namespace Capell\Core\Support\PackageRegistry;

use Capell\Core\Support\Composer\ComposerAutoloaderReloader;
use Capell\Core\Support\Composer\ComposerLockPackages;
use Illuminate\Contracts\Foundation\Application;
use Throwable;

/**
 * Decides whether this request may go on without a package that cannot be loaded.
 *
 * It may when the package is on its way out or in: composer.lock no longer has it (Composer writes that file before it
 * deletes anything), Capell's note of a running removal names it, or it is new to a folder that already has a saved
 * list. In every other case the site should have the package, so the request fails. Without a composer.lock or a saved
 * list there is nothing to go by, and it fails as well.
 */
final class UnloadablePackages
{
    /** @var array<string, true> */
    private array $leftOut = [];

    /** @var array<string, true> */
    private array $incomplete = [];

    /** @var list<string> */
    private array $leaving = [];

    /** @var array<string, string>|null */
    private ?array $lockAfterRemoval = null;

    private bool $classMapIsFresh = false;

    /** @param bool $inspecting a command that only reports, such as Doctor, goes on so that it can name the package */
    public function __construct(
        private readonly string $basePath,
        private readonly string $cacheDirectory,
        private readonly bool $inspecting = false,
    ) {}

    /** One for each application, whoever asks first. With runtime roles that is Laravel's own package list. */
    public static function of(Application $application): self
    {
        $application->singletonIf(self::class, static fn (): self => new self(
            $application->basePath(),
            $application->bootstrapPath('cache'),
        ));

        return $application->make(self::class);
    }

    /**
     * @param  list<string>  $providers  the package's service providers, when it is one of them that cannot be loaded
     * @param  array<array-key, mixed>|null  $savedList  the packages that worked in this folder before; null when none were saved
     */
    public function mayLeaveOut(string $package, array $providers = [], ?array $savedList = null): bool
    {
        if (isset($this->leftOut[$package])) {
            return true;
        }

        $locked = ComposerLockPackages::read($this->basePath . '/composer.lock');

        if ($locked !== null && ! isset($locked[strtolower($package)])) {
            // Composer deletes one package after another, so the others it takes along go now as well.
            $this->lockAfterRemoval = $locked;

            return true;
        }

        if (in_array($package, $this->readLeaving(), true)) {
            // While the lock file still asks for the package, a list built now would lose it for good.
            if ($locked !== null) {
                $this->leftOut[$package] = true;
            }

            return true;
        }

        if ($providers !== [] && $this->loadWithFreshClassMap($providers)) {
            return false;
        }

        if (! $this->inspecting && ($locked === null || $savedList === null || isset($savedList[$package]))) {
            return false;
        }

        return $this->leftOut[$package] = true;
    }

    /**
     * The packages of a removal that is running now, for the rest of this request too. Such a package is left out from
     * the start, although it can still be loaded, so that no request needs its files after they are gone.
     *
     * @return list<string>
     */
    public function readLeaving(): array
    {
        return $this->leaving = RunningPackageRemoval::packages($this->cacheDirectory);
    }

    /**
     * Asks no file, so it costs an ordinary request nothing. Laravel's list comes first, and by then it has read the note
     * of a running removal, or the lock file when a package was gone from it.
     */
    public function isLeaving(string $package): bool
    {
        return in_array($package, $this->leaving, true)
            || ($this->lockAfterRemoval !== null && ! isset($this->lockAfterRemoval[strtolower($package)]));
    }

    /** A package the site should have has lost files, and its providers may still load. The request goes on with it. */
    public function noteIncomplete(string $package): void
    {
        $this->incomplete[$package] = true;
    }

    /** @return list<string> the packages composer.lock still asks for and this process runs without, wholly or in part */
    public function leftOut(): array
    {
        return array_keys([...$this->leftOut, ...$this->incomplete]);
    }

    /**
     * For a moment after Composer has written its class map, PHP can still hold the one from before, which does not name
     * a package that was just added or put back.
     *
     * @param  list<string>  $providers
     */
    private function loadWithFreshClassMap(array $providers): bool
    {
        $directory = $this->basePath . '/vendor/composer';

        if (! $this->classMapIsFresh && is_file($directory . '/autoload_classmap.php')) {
            $this->classMapIsFresh = true;

            try {
                // Read once before the class loader is replaced, because Composer may be writing them right now.
                foreach (['installed', 'autoload_namespaces', 'autoload_psr4', 'autoload_classmap', 'autoload_files'] as $file) {
                    $path = $directory . '/' . $file . '.php';
                    function_exists('opcache_invalidate') && @opcache_invalidate($path, true);

                    if (is_file($path) && ! is_array(include $path)) {
                        return false;
                    }
                }

                ComposerAutoloaderReloader::reload($this->basePath . '/vendor');
            } catch (Throwable) {
                return false;
            }
        }

        return array_all($providers, static fn (string $provider): bool => @class_exists($provider));
    }
}
