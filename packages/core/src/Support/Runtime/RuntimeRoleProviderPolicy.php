<?php

declare(strict_types=1);

namespace Capell\Core\Support\Runtime;

use Capell\Core\Data\Manifest\ExtensionProviderData;
use Capell\Core\Enums\RuntimeRole;

final class RuntimeRoleProviderPolicy
{
    /** @var list<string> */
    private const array AUTHORING_PACKAGE_NAMES = [
        'capell-app/admin',
        'capell-app/marketplace',
        'lara-zeus/spatie-translatable',
        'tanmuhittin/laravel-google-translate',
    ];

    /** @var list<string> */
    private const array AUTHORING_PROVIDER_PREFIXES = [
        'Capell\\Admin\\',
        'Capell\\Marketplace\\',
        'Filament\\',
    ];

    /** @var list<string> */
    private const array AUTHORING_PROVIDER_FRAGMENTS = [
        '\\Filament\\',
        'FilamentTinyEditor\\',
        'FilamentShield\\',
        'FilamentAdjacencyList\\',
        'FilamentImpersonate\\',
        'FilamentPeek\\',
        'FilamentSelectTree\\',
        'BadgeableColumn\\',
        'IconPicker\\',
        'PluginEssentials\\',
        'SpatieTranslatable\\',
        'LaravelGoogleTranslate\\',
    ];

    /**
     * @param  array<string, mixed>  $configuration
     * @return array<string, mixed>|null
     */
    public function filterLaravelPackage(string $package, array $configuration, RuntimeRole $role): ?array
    {
        if ($role->loadsAuthoringProviders()) {
            return $configuration;
        }

        if ($this->isAuthoringPackage($package)) {
            return null;
        }

        $containsAuthoringEntries = $this->containsAuthoringEntries($configuration);
        $providers = $configuration['providers'] ?? [];
        if (is_array($providers)) {
            $configuration['providers'] = array_values(array_filter(
                $providers,
                fn (mixed $provider): bool => is_string($provider) && ! $this->isAuthoringProvider($provider),
            ));
        }

        $aliases = $configuration['aliases'] ?? [];
        if (array_key_exists('aliases', $configuration) && is_array($aliases)) {
            $configuration['aliases'] = array_filter(
                $aliases,
                fn (mixed $alias): bool => ! is_string($alias) || ! $this->isAuthoringProvider($alias),
            );
        }

        if ($containsAuthoringEntries
            && ($configuration['providers'] ?? []) === []
            && ($configuration['aliases'] ?? []) === []) {
            return null;
        }

        return $configuration;
    }

    /**
     * Filter what Composer's packages offer Laravel. An extension names in capell.json which of
     * its providers belong to the admin, so one with an ordinary class name is left out too.
     *
     * @param  array<array-key, mixed>  $packages
     * @param  string|null  $vendorPath  Null for a saved list, which capell:package-cache or a Composer change builds again.
     * @return array<string, mixed>
     */
    public function filterLaravelPackages(array $packages, RuntimeRole $role, ?string $vendorPath): array
    {
        $filtered = [];

        foreach ($packages as $package => $configuration) {
            if (! is_string($package)) {
                continue;
            }

            if (! is_array($configuration)) {
                continue;
            }

            $configuration = $this->filterLaravelPackage($package, $configuration, $role);

            if ($configuration === null) {
                continue;
            }

            if ($vendorPath !== null && ! $role->loadsAuthoringProviders() && is_array($configuration['providers'] ?? null)) {
                $configuration['providers'] = array_values(array_diff(
                    array_filter($configuration['providers'], is_string(...)),
                    $this->declaredAuthoringProviders($vendorPath . '/' . $package . '/capell.json'),
                ));
            }

            $filtered[$package] = $configuration;
        }

        return $filtered;
    }

    /**
     * The providers Composer offers Laravel that capell.json lists for the admin and for nobody else, which the
     * public role therefore leaves out. Those the role leaves out by their name are the admin's own and not named.
     *
     * @param  array<array-key, mixed>  $packages
     * @return array<string, list<string>>
     */
    public function providersLeftOutByManifest(array $packages, string $vendorPath): array
    {
        $leftOut = [];

        foreach ($packages as $package => $configuration) {
            if (! is_string($package)) {
                continue;
            }

            if (! is_array($configuration)) {
                continue;
            }

            if ($this->isAuthoringPackage($package)) {
                continue;
            }

            $declared = $this->declaredProviders($vendorPath . '/' . $package . '/capell.json');

            if (! $declared instanceof ExtensionProviderData) {
                continue;
            }

            $providers = array_values(array_filter(
                array_intersect(
                    array_filter((array) ($configuration['providers'] ?? []), is_string(...)),
                    array_diff($declared->admin, $this->extensionProviders($declared, RuntimeRole::Public)),
                ),
                fn (string $provider): bool => ! $this->isAuthoringProvider($provider),
            ));

            if ($providers !== []) {
                $leftOut[$package] = $providers;
            }
        }

        return $leftOut;
    }

    /**
     * @param  list<string>  $providers
     * @return list<string>
     */
    public function filterProviders(array $providers, RuntimeRole $role): array
    {
        if ($role->loadsAuthoringProviders()) {
            return array_values(array_unique($providers));
        }

        return array_values(array_unique(array_filter(
            $providers,
            fn (string $provider): bool => ! $this->isAuthoringProvider($provider),
        )));
    }

    /**
     * Drop classes that do not exist, as Laravel does for bootstrap/providers.php. An optimised
     * Composer classmap still names a deleted file and warns when it cannot be included; the
     * class is reported missing either way, so that warning must not reach the response.
     *
     * @param  list<string>  $providers
     * @return list<string>
     */
    public function existingProviders(array $providers): array
    {
        return array_values(array_filter(
            $providers,
            static fn (string $provider): bool => @class_exists($provider),
        ));
    }

    /** @return list<class-string> */
    public function extensionProviders(ExtensionProviderData $providers, RuntimeRole $role): array
    {
        if ($role->loadsAuthoringProviders()) {
            return array_values(array_unique($providers->all()));
        }

        return array_values(array_unique([
            ...$providers->metadata,
            ...$providers->runtime,
            ...$providers->frontend,
            ...$providers->auth,
        ]));
    }

    public function isAuthoringProvider(string $provider): bool
    {
        foreach (self::AUTHORING_PROVIDER_PREFIXES as $prefix) {
            if (str_starts_with($provider, $prefix)) {
                return true;
            }
        }

        return array_any(
            self::AUTHORING_PROVIDER_FRAGMENTS,
            fn (string $fragment): bool => str_contains($provider, $fragment),
        );
    }

    public function isFrontendProvider(string $provider): bool
    {
        return str_starts_with($provider, 'Capell\\Frontend\\')
            && str_ends_with($provider, '\\FrontendServiceProvider');
    }

    public function isAuthoringPackage(string $package): bool
    {
        return in_array($package, self::AUTHORING_PACKAGE_NAMES, true)
            || str_starts_with($package, 'filament/')
            || str_contains($package, '/filament-')
            || str_contains($package, 'filament-plugin');
    }

    /** @return list<string> */
    private function declaredAuthoringProviders(string $manifestPath): array
    {
        $providers = $this->declaredProviders($manifestPath);

        if (! $providers instanceof ExtensionProviderData) {
            return [];
        }

        return array_values(array_diff(
            [...$providers->admin, ...$providers->install],
            $this->extensionProviders($providers, RuntimeRole::Public),
        ));
    }

    private function declaredProviders(string $manifestPath): ?ExtensionProviderData
    {
        $manifest = is_file($manifestPath) ? json_decode((string) file_get_contents($manifestPath), true) : null;
        $buckets = is_array($manifest) ? ($manifest['providers'] ?? null) : null;

        return is_array($buckets) ? ExtensionProviderData::fromArray($buckets) : null;
    }

    /** @param array<string, mixed> $configuration */
    private function containsAuthoringEntries(array $configuration): bool
    {
        $providers = $configuration['providers'] ?? [];
        $aliases = $configuration['aliases'] ?? [];

        return (is_array($providers) && array_any(
            $providers,
            fn (mixed $provider): bool => is_string($provider) && $this->isAuthoringProvider($provider),
        )) || (is_array($aliases) && array_any(
            $aliases,
            fn (mixed $alias): bool => is_string($alias) && $this->isAuthoringProvider($alias),
        ));
    }
}
