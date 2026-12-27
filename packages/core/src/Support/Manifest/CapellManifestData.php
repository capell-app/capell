<?php

declare(strict_types=1);

namespace Capell\Core\Support\Manifest;

use Capell\Core\Data\Manifest\ExtensionCapabilityContractsData;
use Capell\Core\Data\Manifest\ExtensionCommercialData;
use Capell\Core\Data\Manifest\ExtensionContributionData;
use Capell\Core\Data\Manifest\ExtensionContributionTraceabilityData;
use Capell\Core\Data\Manifest\ExtensionDependencyData;
use Capell\Core\Data\Manifest\ExtensionHealthCheckData;
use Capell\Core\Data\Manifest\ExtensionInstallTipData;
use Capell\Core\Data\Manifest\ExtensionLegacyTableData;
use Capell\Core\Data\Manifest\ExtensionPerformanceBudgetData;
use Capell\Core\Data\Manifest\ExtensionProviderData;
use Capell\Core\Data\Manifest\ExtensionScreenshotData;
use Capell\Core\Data\Manifest\ExtensionSecurityData;
use Capell\Core\Enums\ExtensionManifestVersion;
use Capell\Core\Enums\PackageRole;
use Capell\Core\Support\Manifest\Exceptions\InvalidManifestException;
use Illuminate\Support\ServiceProvider;

final class CapellManifestData
{
    /**
     * @param  list<string>  $surfaces
     * @param  list<string>  $requires
     * @param  list<string>  $supports
     * @param  list<string>  $conflicts
     * @param  list<ExtensionContributionData>  $contributes
     * @param  array<string, mixed>  $database
     * @param  array<string, mixed>  $commands
     * @param  array<string, mixed>  $actions
     * @param  list<string>  $settings
     * @param  list<string>  $permissions
     * @param  list<string>  $capabilities
     * @param  list<ExtensionHealthCheckData>  $healthChecks
     * @param  list<ExtensionScreenshotData>  $marketplaceScreenshots
     * @param  list<string>  $marketplaceCategories
     * @param  list<string>  $scopes
     * @param  list<array<string, mixed>>  $agentTools
     * @param  array<string, string>  $privacyPurposes  consent purpose => category, from privacy.purposes
     * @param  list<PackageRole>  $roles
     * @param  list<ExtensionInstallTipData>  $installTips
     * @param  list<ExtensionLegacyTableData>  $legacyTables
     */
    public function __construct(
        public int $manifestVersion,
        public string $name,
        public string $slug,
        public string $displayName,
        public string $kind,
        public string $capellApiVersion,
        public string $version,
        public ?string $description,
        public string $productGroup,
        public string $tier,
        public ?string $bundle,
        public array $surfaces,
        public ExtensionDependencyData $dependencies,
        public array $requires,
        public array $supports,
        public array $conflicts,
        public ExtensionProviderData $providers,
        public array $contributes,
        public array $database,
        public array $commands,
        public array $actions,
        public array $settings,
        public array $permissions,
        public array $capabilities,
        public ?ExtensionSecurityData $security,
        public ExtensionPerformanceBudgetData $performance,
        public array $healthChecks,
        public ExtensionCommercialData $commercial,
        public ?string $marketplaceSummary,
        public array $marketplaceScreenshots,
        public array $marketplaceCategories,
        public bool $marketplaceHidden = false,
        public array $scopes = [],
        public ?string $namespace = null,
        public ?string $extends = null,
        public ?string $themeKey = null,
        public string $runtime = 'blade',
        public bool $defaultSelected = false,
        public bool $demo = false,
        public int $order = 0,
        public ?string $installPath = null,
        public string $visibility = 'catalogue',
        public ?string $documentationUrl = null,
        public ?ExtensionContributionTraceabilityData $contributionTraceability = null,
        public array $agentTools = [],
        public ?string $agentToolsWaiverReason = null,
        public ?ExtensionCapabilityContractsData $capabilityContracts = null,
        public array $privacyPurposes = [],
        public array $roles = [],
        public int $rolePriority = 0,
        public array $installTips = [],
        public array $legacyTables = [],
        public string $launchStatus = 'shipped',
        public ?string $uninstallDataBehaviour = null,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data, ?string $installPath = null, ?string $documentationUrl = null): self
    {
        if (($data['manifest-version'] ?? null) !== ExtensionManifestVersion::V3->value) {
            throw InvalidManifestException::missingField('manifest-version 3');
        }

        $product = is_array($data['product'] ?? null) ? $data['product'] : [];
        $marketplace = is_array($data['marketplace'] ?? null) ? $data['marketplace'] : [];
        $agentToolsDeclaration = $data['agent_tools'] ?? null;
        $agentTools = is_array($agentToolsDeclaration) && array_is_list($agentToolsDeclaration)
            ? $agentToolsDeclaration
            : (is_array($agentToolsDeclaration) && is_array($agentToolsDeclaration['tools'] ?? null)
                && array_is_list($agentToolsDeclaration['tools']) ? $agentToolsDeclaration['tools'] : []);
        $agentToolsWaiverReason = $agentToolsDeclaration === 'none'
            ? self::stringValue($data['agent_tools_reason'] ?? null)
            : (is_array($agentToolsDeclaration) && ($agentToolsDeclaration['none'] ?? false) === true
                ? self::stringValue($agentToolsDeclaration['reason'] ?? null)
                : null);

        return new self(
            manifestVersion: ExtensionManifestVersion::V3->value,
            name: (string) $data['name'],
            slug: (string) $data['slug'],
            displayName: (string) $data['displayName'],
            kind: (string) $data['kind'],
            capellApiVersion: (string) $data['capellApiVersion'],
            version: (string) $data['version'],
            description: isset($data['description']) ? (string) $data['description'] : null,
            productGroup: (string) ($product['group'] ?? ''),
            tier: (string) ($product['tier'] ?? ''),
            bundle: isset($product['bundle']) ? (string) $product['bundle'] : null,
            surfaces: self::stringList($data['surfaces'] ?? []),
            dependencies: ExtensionDependencyData::fromArray(is_array($data['dependencies'] ?? null) ? $data['dependencies'] : []),
            requires: self::stringList($data['dependencies']['requires'] ?? []),
            supports: self::stringList($data['dependencies']['supports'] ?? []),
            conflicts: self::stringList($data['dependencies']['conflicts'] ?? []),
            providers: ExtensionProviderData::fromArray(is_array($data['providers'] ?? null) ? $data['providers'] : []),
            contributes: array_map(
                ExtensionContributionData::fromArray(...),
                self::arrayList($data['contributes'] ?? []),
            ),
            database: is_array($data['database'] ?? null) ? $data['database'] : [],
            commands: is_array($data['commands'] ?? null) ? $data['commands'] : [],
            actions: is_array($data['actions'] ?? null) ? $data['actions'] : [],
            settings: self::stringList($data['settings'] ?? []),
            permissions: self::stringList($data['permissions'] ?? []),
            capabilities: self::stringList($data['capabilities'] ?? []),
            security: is_array($data['security'] ?? null) ? ExtensionSecurityData::fromArray($data['security']) : null,
            performance: ExtensionPerformanceBudgetData::fromArray(is_array($data['performance'] ?? null) ? $data['performance'] : []),
            healthChecks: array_map(
                ExtensionHealthCheckData::fromArray(...),
                self::arrayList($data['healthChecks'] ?? []),
            ),
            commercial: ExtensionCommercialData::fromArray(is_array($data['commercial'] ?? null) ? $data['commercial'] : []),
            marketplaceSummary: isset($marketplace['summary']) ? (string) $marketplace['summary'] : null,
            marketplaceScreenshots: array_map(
                ExtensionScreenshotData::fromArray(...),
                self::arrayList($marketplace['screenshots'] ?? []),
            ),
            marketplaceCategories: self::stringList($marketplace['categories'] ?? []),
            marketplaceHidden: self::booleanValue($marketplace['hidden'] ?? false),
            scopes: self::stringList($data['scopes'] ?? []),
            namespace: isset($data['namespace']) ? (string) $data['namespace'] : null,
            extends: isset($data['extends']) ? (string) $data['extends'] : null,
            themeKey: isset($data['themeKey']) ? (string) $data['themeKey'] : null,
            runtime: isset($data['runtime']) ? (string) $data['runtime'] : 'blade',
            defaultSelected: self::booleanValue($data['defaultSelected'] ?? false),
            demo: self::booleanValue($data['demo'] ?? false),
            order: isset($data['order']) ? (int) $data['order'] : 0,
            installPath: $installPath ?? (isset($data['installPath']) ? (string) $data['installPath'] : null),
            visibility: isset($data['visibility']) ? (string) $data['visibility'] : 'catalogue',
            documentationUrl: self::stringValue($data['documentationUrl'] ?? null) ?? self::stringValue($documentationUrl),
            contributionTraceability: is_array($data['contributionTraceability'] ?? null)
                ? ExtensionContributionTraceabilityData::fromArray($data['contributionTraceability'])
                : null,
            agentTools: $agentTools,
            agentToolsWaiverReason: $agentToolsWaiverReason,
            capabilityContracts: is_array($data['capabilityContracts'] ?? null)
                ? ExtensionCapabilityContractsData::fromArray($data['capabilityContracts'])
                : null,
            privacyPurposes: self::privacyPurposes($data['privacy'] ?? null),
            roles: self::roles($data['roles'] ?? null),
            rolePriority: is_int($data['rolePriority'] ?? null) ? $data['rolePriority'] : 0,
            installTips: array_map(
                ExtensionInstallTipData::fromArray(...),
                self::arrayList(is_array($data['install'] ?? null) ? ($data['install']['tips'] ?? null) : null),
            ),
            legacyTables: array_map(
                ExtensionLegacyTableData::fromArray(...),
                self::arrayList(is_array($data['install'] ?? null) ? ($data['install']['legacyTables'] ?? null) : null),
            ),
            launchStatus: self::launchStatus($data['launchStatus'] ?? null),
            uninstallDataBehaviour: self::stringValue($data['uninstall']['dataBehaviour'] ?? null),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $marketplace = [
            'summary' => $this->marketplaceSummary,
            'screenshots' => array_map(
                static fn (ExtensionScreenshotData $screenshot): array => $screenshot->toArray(),
                $this->marketplaceScreenshots,
            ),
            'categories' => $this->marketplaceCategories,
        ];

        if ($this->marketplaceHidden) {
            $marketplace['hidden'] = true;
        }

        $data = [
            'manifest-version' => $this->manifestVersion,
            'name' => $this->name,
            'slug' => $this->slug,
            'displayName' => $this->displayName,
            'kind' => $this->kind,
            'capellApiVersion' => $this->capellApiVersion,
            'version' => $this->version,
            ...($this->description !== null ? ['description' => $this->description] : []),
            'product' => [
                'group' => $this->productGroup,
                'tier' => $this->tier,
                'bundle' => $this->bundle,
            ],
            'surfaces' => $this->surfaces,
            'dependencies' => $this->dependencies->toArray(),
            'providers' => $this->providers->toArray(),
            'contributes' => array_map(
                static fn (ExtensionContributionData $contribution): array => $contribution->toArray(),
                $this->contributes,
            ),
            'database' => $this->database,
            'commands' => $this->commands,
            'settings' => $this->settings,
            'permissions' => $this->permissions,
            'capabilities' => $this->capabilities,
            ...($this->security instanceof ExtensionSecurityData ? ['security' => $this->security->toArray()] : []),
            'performance' => $this->performance->toArray(),
            'healthChecks' => array_map(
                static fn (ExtensionHealthCheckData $healthCheck): array => $healthCheck->toArray(),
                $this->healthChecks,
            ),
            'commercial' => $this->commercial->toArray(),
            'marketplace' => $marketplace,
        ];

        if ($this->uninstallDataBehaviour !== null) {
            $data['uninstall'] = ['dataBehaviour' => $this->uninstallDataBehaviour];
        }

        if ($this->actions !== []) {
            $data['actions'] = $this->actions;
        }

        if ($this->scopes !== []) {
            $data['scopes'] = $this->scopes;
        }

        if ($this->capabilityContracts instanceof ExtensionCapabilityContractsData) {
            $data['capabilityContracts'] = $this->capabilityContracts->toArray();
        }

        if ($this->privacyPurposes !== []) {
            $data['privacy'] = ['purposes' => $this->privacyPurposes];
        }

        if ($this->namespace !== null) {
            $data['namespace'] = $this->namespace;
        }

        if ($this->extends !== null) {
            $data['extends'] = $this->extends;
        }

        if ($this->themeKey !== null) {
            $data['themeKey'] = $this->themeKey;
        }

        if ($this->runtime !== 'blade') {
            $data['runtime'] = $this->runtime;
        }

        if ($this->order !== 0) {
            $data['order'] = $this->order;
        }

        if ($this->defaultSelected) {
            $data['defaultSelected'] = true;
        }

        if ($this->roles !== []) {
            $data['roles'] = array_map(static fn (PackageRole $role): string => $role->value, $this->roles);
        }

        if ($this->rolePriority !== 0) {
            $data['rolePriority'] = $this->rolePriority;
        }

        $install = [
            ...($this->installTips !== [] ? ['tips' => array_map(
                static fn (ExtensionInstallTipData $tip): array => $tip->toArray(),
                $this->installTips,
            )] : []),
            ...($this->legacyTables !== [] ? ['legacyTables' => array_map(
                static fn (ExtensionLegacyTableData $table): array => $table->toArray(),
                $this->legacyTables,
            )] : []),
        ];

        if ($install !== []) {
            $data['install'] = $install;
        }

        if ($this->demo) {
            $data['demo'] = true;
        }

        if ($this->installPath !== null) {
            $data['installPath'] = $this->installPath;
        }

        if ($this->visibility !== 'catalogue') {
            $data['visibility'] = $this->visibility;
        }

        if ($this->documentationUrl !== null) {
            $data['documentationUrl'] = $this->documentationUrl;
        }

        if ($this->launchStatus !== 'shipped') {
            $data['launchStatus'] = $this->launchStatus;
        }

        if ($this->contributionTraceability instanceof ExtensionContributionTraceabilityData) {
            $data['contributionTraceability'] = $this->contributionTraceability->toArray();
        }

        if ($this->agentToolsWaiverReason !== null) {
            $data['agent_tools'] = 'none';
            $data['agent_tools_reason'] = $this->agentToolsWaiverReason;
        } elseif ($this->agentTools !== []) {
            $data['agent_tools'] = $this->agentTools;
        }

        return $data;
    }

    public function resolvedNamespace(): ?string
    {
        if ($this->namespace !== null) {
            return $this->namespace;
        }

        foreach ($this->providers->all() as $provider) {
            $parts = explode('\\', $provider);

            if (count($parts) >= 2) {
                return $parts[0] . '\\' . $parts[1];
            }
        }

        return null;
    }

    public function installCommand(): ?string
    {
        return self::stringValue($this->commands['install'] ?? null);
    }

    /** @return list<string> */
    public function installParams(): array
    {
        return self::stringList($this->commands['installParams'] ?? null);
    }

    public function setupCommand(): ?string
    {
        return self::stringValue($this->commands['setup'] ?? null);
    }

    /** @return list<string> */
    public function setupParams(): array
    {
        return self::stringList($this->commands['setupParams'] ?? null);
    }

    public function demoCommand(): ?string
    {
        return self::stringValue($this->commands['demo'] ?? null);
    }

    /** @return list<string> */
    public function demoParams(): array
    {
        return self::stringList($this->commands['demoParams'] ?? null);
    }

    public function afterInstallCommand(): ?string
    {
        return self::stringValue($this->commands['afterInstall'] ?? null);
    }

    /** @return list<string> */
    public function afterInstallParams(): array
    {
        return self::stringList($this->commands['afterInstallParams'] ?? null);
    }

    /** @return class-string|null */
    public function installAction(): ?string
    {
        return $this->classString($this->actions['install'] ?? null);
    }

    /** @return class-string|null */
    public function uninstallAction(): ?string
    {
        return $this->classString($this->actions['uninstall'] ?? null);
    }

    /** @return class-string|null */
    public function setupAction(): ?string
    {
        return $this->classString($this->actions['setup'] ?? null);
    }

    /** @return class-string|null */
    public function afterInstallAction(): ?string
    {
        return $this->classString($this->actions['afterInstall'] ?? null);
    }

    /** @return class-string<ServiceProvider>|null */
    public function serviceProviderClass(): ?string
    {
        $provider = $this->providers->all()[0] ?? null;

        if (! is_string($provider) || ! @is_subclass_of($provider, ServiceProvider::class)) {
            return null;
        }

        /** @var class-string<ServiceProvider> $provider */
        return $provider;
    }

    /**
     * The string purpose => category pairs of privacy.purposes, sorted by purpose.
     * ManifestValidator checks the names and categories; this only keeps strings.
     *
     * @return array<string, string>
     */
    private static function privacyPurposes(mixed $privacy): array
    {
        $purposes = is_array($privacy) && is_array($privacy['purposes'] ?? null) ? $privacy['purposes'] : [];
        $declared = [];

        foreach ($purposes as $purpose => $category) {
            if (is_string($purpose) && is_string($category)) {
                $declared[$purpose] = $category;
            }
        }

        ksort($declared);

        return $declared;
    }

    /**
     * Known roles only, in declaration order. ManifestValidator rejects unknown values;
     * this skips them so a manifest read without validation still hydrates.
     *
     * @return list<PackageRole>
     */
    private static function roles(mixed $value): array
    {
        $roles = [];

        foreach (self::stringList($value) as $role) {
            $resolved = PackageRole::tryFrom($role);

            if ($resolved instanceof PackageRole && ! in_array($resolved, $roles, true)) {
                $roles[] = $resolved;
            }
        }

        return $roles;
    }

    /**
     * An absent or unknown launch status reads as shipped, as an absent visibility reads as catalogue.
     */
    private static function launchStatus(mixed $value): string
    {
        return match ($value) {
            'preview', 'hidden' => $value,
            default => 'shipped',
        };
    }

    private static function stringValue(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private static function booleanValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value) || is_int($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        return false;
    }

    /** @return list<string> */
    private static function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, is_string(...)));
    }

    /** @return list<array<string, mixed>> */
    private static function arrayList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, is_array(...)));
    }

    /** @return class-string|null */
    private function classString(mixed $value): ?string
    {
        $class = self::stringValue($value);

        if ($class === null || ! ManifestClass::exists($class)) {
            return null;
        }

        /** @var class-string $class */
        return $class;
    }
}
