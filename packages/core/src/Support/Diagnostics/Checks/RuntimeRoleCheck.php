<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Enums\RuntimeRole;
use Capell\Core\Support\Runtime\ApplicationProviderList;
use Capell\Core\Support\Runtime\RuntimeRoleBootstrap;
use Capell\Core\Support\Runtime\RuntimeRoleCachePaths;
use Capell\Core\Support\Runtime\RuntimeRolePackageManifest;
use Capell\Core\Support\Runtime\RuntimeRoleProviderPolicy;
use Capell\Core\Support\Runtime\RuntimeRoleResolver;
use Composer\InstalledVersions;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\PackageManifest;
use Illuminate\Support\Arr;
use Override;
use Throwable;

final class RuntimeRoleCheck extends AbstractDoctorCheck
{
    public function __construct(
        private readonly Application $application,
        private readonly RuntimeRoleResolver $resolver,
        private readonly RuntimeRoleCachePaths $paths,
        private readonly RuntimeRoleProviderPolicy $policy,
    ) {}

    protected function id(): string
    {
        return 'core.runtime.role';
    }

    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Critical;
    }

    protected function run(bool $installSummary): DoctorCheckResultData
    {
        $selection = $this->resolver->selection();
        $role = $selection->role;
        $requiredPaths = [
            $this->paths->packages($role),
            $this->paths->services($role),
            $this->paths->metadata(),
        ];
        $evidence = [
            'configured_value' => $selection->configuredValue,
            'role' => $role->value,
            'valid' => $selection->valid,
            'required_paths' => $requiredPaths,
        ];

        if (! $selection->valid) {
            return $this->failed(
                $evidence,
                (string) __('capell-core::doctor.runtime_role.invalid', ['value' => $selection->configuredValue]),
                (string) __('capell-core::doctor.runtime_role.invalid_remediation'),
            );
        }

        // An embedded install leaves the host's bootstrap/app.php alone, so Laravel's own package manifest and cache
        // paths are the right ones there and the generated role manifests go unused.
        if ($role === RuntimeRole::Combined && InstallMode::isEmbedded() && ! RuntimeRoleBootstrap::isConfigured($this->application)) {
            return $this->passed($evidence, (string) __('capell-core::doctor.runtime_role.embedded'));
        }

        $missingPaths = array_values(array_filter($requiredPaths, static fn (string $path): bool => ! is_file($path)));
        $evidence['missing_paths'] = $missingPaths;

        if ($missingPaths !== []) {
            if ($role === RuntimeRole::Combined && count($missingPaths) === count($requiredPaths)) {
                return $this->passed(
                    $evidence,
                    (string) __('capell-core::doctor.runtime_role.combined'),
                    (string) __('capell-core::doctor.runtime_role.combined_remediation'),
                );
            }

            return $this->failed(
                $evidence,
                (string) __('capell-core::doctor.runtime_role.incomplete', ['role' => $role->value]),
                (string) __('capell-core::doctor.runtime_role.incomplete_remediation'),
            );
        }

        $metadata = $this->readArray($this->paths->metadata());
        $packages = $this->readArray($this->paths->packages($role));
        $services = $this->readArray($this->paths->services($role));

        if ($metadata === null || $packages === null || $services === null) {
            return $this->failed(
                $evidence,
                (string) __('capell-core::doctor.runtime_role.unreadable', ['role' => $role->value]),
                (string) __('capell-core::doctor.runtime_role.unreadable_remediation'),
            );
        }

        $errors = $this->sourceHashErrors($metadata);
        $errors = [...$errors, ...$this->cachePathErrors($role)];

        if ($role !== RuntimeRole::Combined && ! RuntimeRoleBootstrap::isConfigured($this->application)) {
            $errors[] = 'RuntimeRoleBootstrap::configure($app) has not run in bootstrap/app.php, so the role is recorded but not enforced.';
        }

        if (! $this->application->bound(PackageManifest::class)
            || ! $this->application->make(PackageManifest::class) instanceof RuntimeRolePackageManifest) {
            $errors[] = 'Laravel is not using the role-aware package manifest.';
        }

        $providerGraph = array_values(array_unique([
            ...$this->packageProviders($packages),
            ...$this->stringList(is_array($services['providers'] ?? null) ? $services['providers'] : null),
        ]));
        $loadedProviders = array_keys(array_filter(
            $this->application->getLoadedProviders(),
            static fn (bool $loaded): bool => $loaded,
        ));
        $evidence['provider_count'] = count($providerGraph);
        $evidence['loaded_provider_count'] = count($loadedProviders);

        if ($role === RuntimeRole::Public) {
            $authoringPackages = array_values(array_filter(
                array_keys($packages),
                $this->policy->isAuthoringPackage(...),
            ));
            $authoringProviders = array_values(array_filter(
                [...$providerGraph, ...$this->packageAliases($packages), ...$loadedProviders],
                $this->policy->isAuthoringProvider(...),
            ));
            $evidence['authoring_packages'] = array_values(array_unique($authoringPackages));
            $evidence['authoring_providers'] = array_values(array_unique($authoringProviders));
            $evidence['providers_left_out'] = $this->providersLeftOutByManifest();

            if ($authoringPackages !== []) {
                $errors[] = 'The public package manifest contains authoring-only packages.';
            }

            if ($authoringProviders !== []) {
                $errors[] = 'The public provider graph contains authoring-only providers.';
            }
        }

        if ($role === RuntimeRole::Authoring && InstalledVersions::isInstalled('capell-app/frontend')) {
            if (! array_any($providerGraph, $this->policy->isFrontendProvider(...))) {
                $errors[] = 'The authoring provider graph does not contain Frontend, so authenticated previews cannot use the public renderer.';
            }

            if (! array_any($loadedProviders, $this->policy->isFrontendProvider(...))) {
                $errors[] = 'Frontend is not loaded in the authoring process, so authenticated previews cannot use the public renderer.';
            }
        }

        if ($errors !== []) {
            $evidence['errors'] = $errors;

            return $this->failed(
                $evidence,
                (string) __('capell-core::doctor.runtime_role.mismatch', ['role' => $role->value]),
                (string) __('capell-core::doctor.runtime_role.mismatch_remediation'),
            );
        }

        $message = (string) __('capell-core::doctor.runtime_role.passed', ['role' => $role->value]);
        $leftOut = $evidence['providers_left_out'] ?? [];

        if ($leftOut !== []) {
            $message .= ' ' . __('capell-core::doctor.runtime_role.left_out', ['providers' => implode('; ', array_map(
                static fn (string $package, array $providers): string => sprintf('%s (%s)', $package, implode(', ', $providers)),
                array_keys($leftOut),
                $leftOut,
            ))]);
        }

        return $this->passed($evidence, $message);
    }

    #[Override]
    protected function severityFor(DoctorCheckResultData $result): DoctorCheckSeverity
    {
        return ($result->evidence['provider_list_edited_since_config_cache'] ?? false) === true
            ? DoctorCheckSeverity::Warning
            : $this->severity();
    }

    /** @return array<string, list<string>> */
    private function providersLeftOutByManifest(): array
    {
        // Laravel's full list, before any role filtered it.
        $source = $this->application->bootstrapPath('cache/packages.php');

        if (! $this->application->bound(PackageManifest::class) || ! is_file($source)) {
            return [];
        }

        return $this->policy->providersLeftOutByManifest(
            $this->readArray($source) ?? [],
            $this->application->make(PackageManifest::class)->vendorPath,
        );
    }

    /** @param array<string, mixed> $evidence */
    private function passed(array $evidence, string $message, ?string $remediation = null): DoctorCheckResultData
    {
        if ($this->providerListEditedSinceConfigCache()) {
            return $this->failed(
                [...$evidence, 'provider_list_edited_since_config_cache' => true],
                (string) __('capell-core::doctor.runtime_role.providers_edited'),
                (string) __('capell-core::doctor.runtime_role.providers_edited_remediation'),
            );
        }

        return new DoctorCheckResultData(
            label: (string) __('capell-core::doctor.runtime_role.label'),
            passed: true,
            message: $message,
            remediation: $remediation,
            severity: $this->severity(),
            evidence: $evidence,
        );
    }

    private function providerListEditedSinceConfigCache(): bool
    {
        $path = $this->application->getCachedConfigPath();

        if (! is_file($path)) {
            return false;
        }

        // Read from the file, not the loaded configuration: this process may have cached it again since it booted.
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }

        // Absent from a cache written before this was recorded, or by a web request.
        $cachedHash = Arr::get($this->readArray($path) ?? [], ApplicationProviderList::CONFIG_HASH_KEY);

        return is_string($cachedHash) && $cachedHash !== new ApplicationProviderList($this->application)->hash();
    }

    /** @param array<string, mixed> $evidence */
    private function failed(array $evidence, string $message, string $remediation): DoctorCheckResultData
    {
        return new DoctorCheckResultData(
            label: (string) __('capell-core::doctor.runtime_role.label'),
            passed: false,
            message: $message,
            remediation: $remediation,
            severity: $this->severity(),
            evidence: $evidence,
        );
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return list<string>
     */
    private function sourceHashErrors(array $metadata): array
    {
        $errors = [];
        $sourcePackagesPath = $this->application->bootstrapPath('cache/packages.php');
        $expectedRoles = array_map(
            static fn (RuntimeRole $role): string => $role->value,
            RuntimeRole::deploymentRoles(),
        );

        if (($metadata['schema_version'] ?? null) !== 1) {
            $errors[] = 'The generated role manifest schema version is unsupported.';
        }

        if (($metadata['roles'] ?? null) !== $expectedRoles) {
            $errors[] = 'The generated role manifest does not contain every immutable deployment role.';
        }

        if (is_file($sourcePackagesPath)
            && ($metadata['source_packages_sha256'] ?? null) !== hash_file('sha256', $sourcePackagesPath)) {
            $errors[] = 'The generated role manifests do not match bootstrap/cache/packages.php.';
        }

        return $errors;
    }

    /** @return list<string> */
    private function cachePathErrors(RuntimeRole $role): array
    {
        $expected = [
            'config' => $this->paths->config($role),
            'packages' => $this->paths->packages($role),
            'services' => $this->paths->services($role),
            'routes' => $this->paths->routes($role),
            'events' => $this->paths->events($role),
        ];
        $actual = [
            'config' => $this->application->getCachedConfigPath(),
            'packages' => $this->application->getCachedPackagesPath(),
            'services' => $this->application->getCachedServicesPath(),
            'routes' => $this->application->getCachedRoutesPath(),
            'events' => $this->application->getCachedEventsPath(),
        ];
        $errors = [];

        foreach ($expected as $cache => $path) {
            if ($actual[$cache] !== $path) {
                $errors[] = sprintf('The %s cache path is not isolated for the [%s] role.', $cache, $role->value);
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $packages
     * @return list<string>
     */
    private function packageProviders(array $packages): array
    {
        $providers = [];

        foreach ($packages as $configuration) {
            if (! is_array($configuration)) {
                continue;
            }

            $providers = [...$providers, ...$this->stringList($configuration['providers'] ?? null)];
        }

        return $providers;
    }

    /**
     * @param  array<string, mixed>  $packages
     * @return list<string>
     */
    private function packageAliases(array $packages): array
    {
        $aliases = [];

        foreach ($packages as $configuration) {
            if (! is_array($configuration)) {
                continue;
            }

            $aliases = [...$aliases, ...$this->stringList($configuration['aliases'] ?? null)];
        }

        return $aliases;
    }

    /** @return array<string, mixed>|null */
    private function readArray(string $path): ?array
    {
        try {
            $value = require $path;
        } catch (Throwable) {
            return null;
        }

        return is_array($value) ? $value : null;
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        return is_array($value)
            ? array_values(array_filter($value, is_string(...)))
            : [];
    }
}
