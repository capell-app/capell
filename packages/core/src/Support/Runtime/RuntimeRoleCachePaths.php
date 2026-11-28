<?php

declare(strict_types=1);

namespace Capell\Core\Support\Runtime;

use Capell\Core\Enums\RuntimeRole;
use Capell\Core\Exceptions\RuntimeRoleMisconfiguredException;
use Illuminate\Contracts\Foundation\Application;

final readonly class RuntimeRoleCachePaths
{
    /** A staging build name: letters, digits and hyphens, so it can never leave the role directory. */
    private const string STAGING_BUILD_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9-]{0,63}\z/';

    public function __construct(private Application $application) {}

    public function directory(): string
    {
        return $this->application->bootstrapPath('cache/capell-runtime');
    }

    public function packages(RuntimeRole $role): string
    {
        return $this->roleDirectory($role) . '/packages.php';
    }

    public function config(RuntimeRole $role): string
    {
        return $this->roleDirectory($role) . '/config.php';
    }

    public function providers(RuntimeRole $role): string
    {
        return $this->roleDirectory($role) . '/providers.php';
    }

    public function services(RuntimeRole $role): string
    {
        return $this->roleDirectory($role) . '/services.php';
    }

    public function routes(RuntimeRole $role): string
    {
        return $this->roleDirectory($role) . '/routes-v7.php';
    }

    public function events(RuntimeRole $role): string
    {
        return $this->roleDirectory($role) . '/events.php';
    }

    public function installIdentity(RuntimeRole $role): string
    {
        return $this->roleDirectory($role) . '/install-identity.php';
    }

    public function sourceInstallIdentity(): string
    {
        return $this->directory() . '/source-install-identity.php';
    }

    public function metadata(): string
    {
        return $this->directory() . '/manifest.php';
    }

    /**
     * The directory a serving-cache rebuild for one role writes into before it renames the
     * results over the role's own caches. It sits inside the role directory, so a staged
     * build can never be read as another role's cache.
     */
    public function stagingDirectory(RuntimeRole $role, string $build): string
    {
        if (preg_match(self::STAGING_BUILD_PATTERN, $build) !== 1) {
            throw RuntimeRoleMisconfiguredException::invalidCacheStaging($build);
        }

        return $this->roleDirectory($role) . '/.staging-' . $build;
    }

    public function stagedConfig(RuntimeRole $role, string $build): string
    {
        return $this->stagingDirectory($role, $build) . '/' . basename($this->config($role));
    }

    public function stagedRoutes(RuntimeRole $role, string $build): string
    {
        return $this->stagingDirectory($role, $build) . '/' . basename($this->routes($role));
    }

    /** @return list<string> */
    public function generatedProviderPaths(): array
    {
        $paths = [$this->metadata()];

        foreach (RuntimeRole::deploymentRoles() as $role) {
            $paths[] = $this->packages($role);
            $paths[] = $this->providers($role);
            $paths[] = $this->services($role);
        }

        return $paths;
    }

    private function roleDirectory(RuntimeRole $role): string
    {
        return $this->directory() . '/' . $role->value;
    }
}
