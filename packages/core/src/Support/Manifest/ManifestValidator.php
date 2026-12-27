<?php

declare(strict_types=1);

namespace Capell\Core\Support\Manifest;

use Capell\Core\Contracts\Agent\DefinesAgentTool;
use Capell\Core\Contracts\ContentGraph\ContentGraphExtractor;
use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Contracts\Extensions\ContributesWorkflowAttention;
use Capell\Core\Contracts\Extensions\ExtensionContribution;
use Capell\Core\Contracts\Extensions\RegistersExtensionAdminResource;
use Capell\Core\Contracts\Extensions\RegistersExtensionAsset;
use Capell\Core\Contracts\Extensions\RegistersExtensionBlueprintSubject;
use Capell\Core\Contracts\Extensions\RegistersExtensionBuilderBlock;
use Capell\Core\Contracts\Extensions\RegistersExtensionContentWidget;
use Capell\Core\Contracts\Extensions\RegistersExtensionFilamentWidget;
use Capell\Core\Contracts\Extensions\RegistersExtensionFrontendComponent;
use Capell\Core\Contracts\Extensions\RegistersExtensionOutboundEvent;
use Capell\Core\Contracts\Extensions\RegistersExtensionPageType;
use Capell\Core\Contracts\Extensions\RegistersExtensionPermission;
use Capell\Core\Contracts\Extensions\RegistersExtensionPublicRenderData;
use Capell\Core\Contracts\Extensions\RegistersExtensionRenderHook;
use Capell\Core\Contracts\Extensions\RegistersExtensionRoute;
use Capell\Core\Contracts\Extensions\RegistersExtensionSection;
use Capell\Core\Contracts\Extensions\RegistersExtensionSetting;
use Capell\Core\Contracts\Extensions\RunsExtensionMigration;
use Capell\Core\Contracts\Extensions\RunsScheduledExtensionJob;
use Capell\Core\Contracts\ManifestSectionValidator;
use Capell\Core\Enums\ExtensionContributionType;
use Capell\Core\Enums\ExtensionManifestVersion;
use Capell\Core\Enums\ExtensionSurface;
use Capell\Core\Support\Agent\AgentToolDefinitionNormalizer;
use Capell\Core\Support\Manifest\Exceptions\InvalidManifestException;
use Capell\Core\Support\Manifest\Validation\CapabilityContractsSectionValidator;
use Capell\Core\Support\Manifest\Validation\CommercialSectionValidator;
use Capell\Core\Support\Manifest\Validation\ManifestValidationRules;
use Capell\Core\Support\Manifest\Validation\MarketplaceSectionValidator;
use Capell\Core\Support\Manifest\Validation\PerformanceSectionValidator;
use Capell\Core\Support\Manifest\Validation\PrivacySectionValidator;
use Capell\Core\Support\Manifest\Validation\RolesAndInstallSectionValidator;
use Capell\Core\Support\Manifest\Validation\SecuritySectionValidator;
use Capell\Core\Support\Packages\TrustedCorePackages;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

final class ManifestValidator
{
    /** @var list<string> */
    public const array VALID_ROOT_FIELDS = [
        ManifestVocabulary::SCHEMA_KEY,
        'manifest-version',
        'name',
        'slug',
        'displayName',
        'kind',
        'capellApiVersion',
        'version',
        'description',
        'product',
        'namespace',
        'surfaces',
        'dependencies',
        'providers',
        'contributes',
        'contributionTraceability',
        'database',
        'commands',
        'actions',
        'settings',
        'permissions',
        'capabilities',
        'capabilityContracts',
        'privacy',
        'security',
        'performance',
        'healthChecks',
        'commercial',
        'marketplace',
        'scopes',
        'extends',
        'themeKey',
        'runtime',
        'defaultSelected',
        'roles',
        'rolePriority',
        'install',
        'uninstall',
        'demo',
        'order',
        'installPath',
        'visibility',
        'launchStatus',
        'documentationUrl',
        'agent_tools',
        'agent_tools_reason',
    ];

    /** @var list<string> */
    private const array VALID_KINDS = ['package', 'plugin', 'theme', 'integration', 'bundle'];

    /** @var list<string> */
    private const array VALID_VISIBILITIES = ['catalogue', 'support'];

    /** @var list<string> */
    private const array VALID_LAUNCH_STATUSES = ['shipped', 'preview', 'hidden'];

    /** @var list<string> */
    private const array REQUIRED_PROVIDER_BUCKETS = ['metadata', 'install', 'runtime', 'admin', 'frontend'];

    /** @var list<string> */
    private const array VALID_PROVIDER_BUCKETS = ['metadata', 'install', 'runtime', 'auth', 'admin', 'frontend'];

    /** @var list<string> */
    private const array TRUSTED_PLATFORM_NAMESPACE_PREFIXES = [
        'Capell\\Admin\\',
        'Capell\\Core\\',
        'Capell\\Frontend\\',
        'Capell\\Marketplace\\',
    ];

    private bool $loadClasses = true;

    private readonly ManifestValidationRules $rules;

    /** Built on first use: reading manifests from the cache validates none, and the schema engine is large. */
    private ?ManifestSchemaValidator $schemaValidator = null;

    /** @var list<ManifestSectionValidator> Run before the health check declarations are judged. */
    private readonly array $sectionValidatorsBeforeHealthChecks;

    /** @var list<ManifestSectionValidator> Run after the health check declarations are judged. */
    private readonly array $sectionValidatorsAfterHealthChecks;

    public function __construct()
    {
        $this->rules = new ManifestValidationRules;
        $this->sectionValidatorsBeforeHealthChecks = [
            new SecuritySectionValidator($this->rules),
            new PerformanceSectionValidator($this->rules),
        ];
        $this->sectionValidatorsAfterHealthChecks = [
            new CommercialSectionValidator,
            new MarketplaceSectionValidator($this->rules),
            new CapabilityContractsSectionValidator,
            new PrivacySectionValidator,
            new RolesAndInstallSectionValidator,
        ];
    }

    /**
     * Validate manifest structure and namespaces without loading package classes.
     * Class existence and contract checks must be performed separately before activation.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $composerJson
     */
    public function validateStructure(array $data, ?array $composerJson = null, ?string $packageName = null, ?string $discoverySource = null): void
    {
        // Built here so that every copy shares one engine.
        $this->schemaValidator();
        $validator = clone $this;
        $validator->loadClasses = false;
        $validator->validate($data, $composerJson, $packageName, $discoverySource);
    }

    /**
     * The structural problems of a manifest keyed by field path, for callers that report
     * instead of throw, such as Marketplace submission review. Validation stops at the
     * first problem, exactly as loading the package locally would, so local authoring
     * and submission see the same first failure.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $composerJson
     * @return array<string, string>
     */
    public function structureProblems(array $data, ?array $composerJson = null, ?string $packageName = null, ?string $discoverySource = null): array
    {
        try {
            $this->validateStructure($data, $composerJson, $packageName, $discoverySource);
        } catch (InvalidManifestException $invalidManifestException) {
            return [$invalidManifestException->field ?? 'manifest' => $invalidManifestException->getMessage()];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $composerJson
     */
    public function validate(
        array $data,
        ?array $composerJson = null,
        ?string $packageName = null,
        ?string $discoverySource = null,
    ): void {
        if (($data['manifest-version'] ?? null) !== ExtensionManifestVersion::V3->value) {
            throw InvalidManifestException::unsupportedManifestVersion($data['manifest-version'] ?? null);
        }

        if (array_key_exists('capell-version', $data)) {
            throw InvalidManifestException::invalidField('capell-version', 'manifest v3 uses capellApiVersion');
        }

        foreach (array_keys($data) as $field) {
            if (! in_array($field, self::VALID_ROOT_FIELDS, strict: true)) {
                throw InvalidManifestException::invalidField($field, 'is not part of manifest v3');
            }
        }

        $this->rules->requiredStrings($data, [
            'name',
            'slug',
            'displayName',
            'kind',
            'capellApiVersion',
            'version',
        ]);

        if (! in_array($packageName, [null, '', $data['name']], true)) {
            throw InvalidManifestException::packageNameMismatch(
                composerName: $packageName,
                manifestName: (string) $data['name'],
                source: $discoverySource ?? 'unknown source',
            );
        }

        if (! in_array($data['kind'], self::VALID_KINDS, strict: true)) {
            throw InvalidManifestException::invalidKind((string) $data['kind']);
        }

        $visibility = (string) ($data['visibility'] ?? 'catalogue');
        if (! in_array($visibility, self::VALID_VISIBILITIES, strict: true)) {
            throw InvalidManifestException::invalidField('visibility', 'must be one of: ' . implode(', ', self::VALID_VISIBILITIES));
        }

        if (array_key_exists('launchStatus', $data) && ! in_array($data['launchStatus'], self::VALID_LAUNCH_STATUSES, strict: true)) {
            throw InvalidManifestException::invalidField('launchStatus', 'must be one of: ' . implode(', ', self::VALID_LAUNCH_STATUSES));
        }

        if (! preg_match('/^[a-z0-9][a-z0-9-]*[a-z0-9]$/', (string) $data['slug'])) {
            throw InvalidManifestException::invalidField('slug', 'must use lowercase letters, numbers, and hyphens');
        }

        $this->validateProduct($data);
        $this->validateDependencies($data);
        $this->validateProviders($data);
        $this->rules->stringList($data, 'surfaces');
        $this->rules->stringList($data, 'settings', required: false);
        $this->rules->stringList($data, 'permissions', required: false);
        $this->rules->stringList($data, 'capabilities', required: false);

        foreach ($data['surfaces'] as $surface) {
            if (! in_array($surface, ExtensionSurface::values(), strict: true)) {
                throw InvalidManifestException::invalidSurface((string) $surface, ExtensionSurface::values());
            }
        }

        // Without composer.json (Marketplace submission review sees the manifest alone) namespace
        // ownership cannot be judged here; the install-time load proves it from the real autoload.
        $namespacePrefixes = $composerJson === null ? null : $this->composerNamespacePrefixes($composerJson);
        $isTrustedCore = TrustedCorePackages::contains((string) $data['name']);

        $this->validateClassList($data['providers'], $namespacePrefixes, $isTrustedCore, ServiceProvider::class);
        $this->validateContributions($data, $namespacePrefixes, $isTrustedCore);
        $this->validateContributionTraceability($data);

        foreach ($this->sectionValidatorsBeforeHealthChecks as $sectionValidator) {
            $sectionValidator->validate($data);
        }

        $this->validateHealthChecks($data, $namespacePrefixes, $isTrustedCore);

        foreach ($this->sectionValidatorsAfterHealthChecks as $sectionValidator) {
            $sectionValidator->validate($data);
        }

        $this->schemaValidator()->validate($data);
    }

    /** Preserve JSON objects and lists when validating a manifest file. */
    public function validateJsonSchema(string $json): void
    {
        $this->schemaValidator()->validateJson($json);
    }

    private function schemaValidator(): ManifestSchemaValidator
    {
        return $this->schemaValidator ??= new ManifestSchemaValidator;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $fields
     */
    /** @param array<string, mixed> $data */
    private function validateProduct(array $data): void
    {
        if (! is_array($data['product'] ?? null)) {
            throw InvalidManifestException::missingField('product');
        }

        $this->rules->requiredStrings($data['product'], ['group', 'tier']);

        if (! in_array($data['product']['tier'], ManifestVocabulary::PRODUCT_TIERS, strict: true)) {
            throw InvalidManifestException::invalidField('product.tier', 'must be one of: ' . implode(', ', ManifestVocabulary::PRODUCT_TIERS));
        }
    }

    /** @param array<string, mixed> $data */
    private function validateDependencies(array $data): void
    {
        if (! is_array($data['dependencies'] ?? null)) {
            throw InvalidManifestException::missingField('dependencies');
        }

        foreach (['requires', 'supports', 'conflicts'] as $field) {
            $this->rules->stringList($data['dependencies'], $field);
        }
    }

    /** @param array<string, mixed> $data */
    private function validateProviders(array $data): void
    {
        if (! is_array($data['providers'] ?? null)) {
            throw InvalidManifestException::missingField('providers');
        }

        $buckets = array_keys($data['providers']);

        $unexpected = array_values(array_diff($buckets, self::VALID_PROVIDER_BUCKETS));
        $missing = array_values(array_diff(self::REQUIRED_PROVIDER_BUCKETS, $buckets));

        if ($unexpected !== [] || $missing !== []) {
            throw InvalidManifestException::invalidProviderBuckets(
                array_map(strval(...), $unexpected),
                $missing,
                self::REQUIRED_PROVIDER_BUCKETS,
                self::VALID_PROVIDER_BUCKETS,
            );
        }

        foreach (self::VALID_PROVIDER_BUCKETS as $bucket) {
            $this->rules->stringList(
                $data['providers'],
                $bucket,
                required: in_array($bucket, self::REQUIRED_PROVIDER_BUCKETS, true),
            );
        }
    }

    /**
     * @param  array<string, list<class-string>>  $providers
     * @param  list<string>|null  $namespacePrefixes
     */
    private function validateClassList(
        array $providers,
        ?array $namespacePrefixes,
        bool $isTrustedCore,
        string $expectedType,
    ): void {
        foreach ($providers as $classes) {
            foreach ($classes as $class) {
                $this->validateClass($class, $namespacePrefixes, $isTrustedCore, $expectedType);
            }
        }
    }

    /** @param array<string, mixed> $data */
    private function validateContributionTraceability(array $data): void
    {
        if (! array_key_exists('contributionTraceability', $data)) {
            return;
        }

        $traceability = $data['contributionTraceability'];
        if ($traceability === []) {
            return;
        }

        if (! is_array($traceability)) {
            throw InvalidManifestException::invalidField('contributionTraceability', 'must be an object');
        }

        $allowedFields = ['deferredContributions', 'runtimeIntegrations', 'contributions'];
        if (array_diff(array_keys($traceability), $allowedFields) !== []) {
            throw InvalidManifestException::invalidField('contributionTraceability', 'contains unknown fields');
        }

        $this->rules->stringList($traceability, 'deferredContributions', required: false);

        if (isset($traceability['runtimeIntegrations']) && ! is_array($traceability['runtimeIntegrations'])) {
            throw InvalidManifestException::invalidField('contributionTraceability.runtimeIntegrations', 'must be an object');
        }

        foreach (($traceability['runtimeIntegrations'] ?? []) as $key => $values) {
            if (! is_array($values)) {
                throw InvalidManifestException::invalidField('contributionTraceability.runtimeIntegrations', 'must map each key to a string list or event listener list');
            }

            $validStringList = true;
            $validListenerList = $values !== [];

            foreach ($values as $value) {
                if (! is_string($value) || $value === '') {
                    $validStringList = false;
                }

                if (! is_array($value)
                    || array_diff(array_keys($value), ['event', 'listener']) !== []
                    || array_diff(['event', 'listener'], array_keys($value)) !== []
                    || ! is_string($value['event'] ?? null)
                    || $value['event'] === ''
                    || ! is_string($value['listener'] ?? null)
                    || $value['listener'] === '') {
                    $validListenerList = false;
                }
            }

            if (! is_string($key) || (! $validStringList && ! $validListenerList)) {
                throw InvalidManifestException::invalidField('contributionTraceability.runtimeIntegrations', 'must map each key to a string list or event listener list');
            }
        }

        $entries = $traceability['contributions'] ?? [];
        if (! is_array($entries) || ! array_is_list($entries)) {
            throw InvalidManifestException::invalidField('contributionTraceability.contributions', 'must be a list');
        }

        foreach ($entries as $index => $entry) {
            if (! is_array($entry)) {
                throw InvalidManifestException::invalidField('contributionTraceability.contributions.' . $index, 'must be an object');
            }

            $allowedEntryFields = ['type', 'key', 'class', 'providerBucket'];
            if (array_diff(array_keys($entry), $allowedEntryFields) !== []) {
                throw InvalidManifestException::invalidField('contributionTraceability.contributions.' . $index, 'contains unknown fields');
            }

            foreach (['type', 'key', 'providerBucket'] as $field) {
                if (! is_string($entry[$field] ?? null) || $entry[$field] === '') {
                    throw InvalidManifestException::missingField('contributionTraceability.contributions.' . $index . '.' . $field);
                }
            }

            if (array_key_exists('class', $entry)
                && (! is_string($entry['class']) || $entry['class'] === '')) {
                throw InvalidManifestException::invalidField('contributionTraceability.contributions.' . $index . '.class', 'must be a non-empty string');
            }

            if (! ExtensionContributionType::tryFrom($entry['type']) instanceof ExtensionContributionType
                || ! in_array($entry['providerBucket'], self::VALID_PROVIDER_BUCKETS, true)) {
                throw InvalidManifestException::invalidField('contributionTraceability.contributions.' . $index, 'contains an invalid type or provider bucket');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>|null  $namespacePrefixes
     */
    private function validateContributions(array $data, ?array $namespacePrefixes, bool $isTrustedCore): void
    {
        if (! is_array($data['contributes'] ?? null) || ! array_is_list($data['contributes'])) {
            throw InvalidManifestException::missingField('contributes');
        }

        $this->validateAgentTools($data);

        $contentWidgetKeys = [];

        foreach ($data['contributes'] as $index => $contribution) {
            if (! is_array($contribution)) {
                throw InvalidManifestException::invalidField('contributes.' . $index, 'must be an object');
            }

            $type = ExtensionContributionType::tryFrom((string) ($contribution['type'] ?? ''));

            if (! $type instanceof ExtensionContributionType) {
                throw InvalidManifestException::invalidField(sprintf('contributes.%d.type', $index), (string) ($contribution['type'] ?? 'missing'));
            }

            $class = $contribution['class'] ?? null;

            if (! is_string($class) || $class === '') {
                throw InvalidManifestException::missingField(sprintf('contributes.%d.class', $index));
            }

            $this->validateClass($class, $namespacePrefixes, $isTrustedCore, $this->expectedContributionContract($type));

            if ($type === ExtensionContributionType::AgentCapability
                && $this->isPublicAgentToolContribution($contribution)) {
                $this->validateClass($class, $namespacePrefixes, $isTrustedCore, DefinesAgentTool::class);
                $this->validateAgentToolDeclaration($contribution, $index);
            }

            if (array_key_exists('key', $contribution)
                && (! is_string($contribution['key']) || $contribution['key'] === '')) {
                throw InvalidManifestException::invalidField(sprintf('contributes.%d.key', $index), 'must be a non-empty string');
            }

            if (array_key_exists('providerBucket', $contribution)
                && (! is_string($contribution['providerBucket'])
                    || ! in_array($contribution['providerBucket'], self::VALID_PROVIDER_BUCKETS, true))) {
                throw InvalidManifestException::invalidField(sprintf('contributes.%d.providerBucket', $index), 'must be a valid provider bucket');
            }

            if ($type === ExtensionContributionType::ContentWidget) {
                $key = $contribution['key'] ?? null;
                $packageVendor = str((string) $data['name'])->before('/')->toString();

                if (! is_string($key) || $key === '') {
                    throw InvalidManifestException::missingField(sprintf('contributes.%d.key', $index));
                }

                if (! preg_match('/^[a-z0-9][a-z0-9-]*\.[a-z0-9][a-z0-9.-]*$/', $key)
                    || ! str_starts_with($key, $packageVendor . '.')) {
                    throw InvalidManifestException::invalidField(
                        sprintf('contributes.%d.key', $index),
                        sprintf('must be package-prefixed with "%s."', $packageVendor),
                    );
                }

                if (in_array($key, $contentWidgetKeys, true)) {
                    throw InvalidManifestException::invalidField(
                        sprintf('contributes.%d.key', $index),
                        sprintf('duplicates content widget key "%s"', $key),
                    );
                }

                $contentWidgetKeys[] = $key;
            }
        }
    }

    /** @param array<string, mixed> $data */
    private function validateAgentTools(array $data): void
    {
        if (! array_key_exists('agent_tools', $data)) {
            return;
        }

        $declaration = $data['agent_tools'];
        if ($declaration === 'none') {
            $this->requireAgentToolsWaiverReason($data['agent_tools_reason'] ?? null);

            return;
        }

        if (! is_array($declaration)) {
            throw InvalidManifestException::invalidField('agent_tools', 'must be a list of declarations or the value none');
        }

        if (! array_is_list($declaration) && ($declaration['none'] ?? false) === true) {
            $this->requireAgentToolsWaiverReason($declaration['reason'] ?? null);

            return;
        }

        $tools = array_is_list($declaration) ? $declaration : ($declaration['tools'] ?? null);
        if (! is_array($tools) || ! array_is_list($tools)) {
            throw InvalidManifestException::invalidField('agent_tools', 'must contain a list of declarations');
        }

        foreach ($tools as $index => $tool) {
            if (! is_array($tool)) {
                throw InvalidManifestException::invalidField('agent_tools.' . $index, 'must be an object');
            }

            try {
                (new AgentToolDefinitionNormalizer)->normalize($tool);
            } catch (InvalidArgumentException $exception) {
                throw InvalidManifestException::invalidField('agent_tools.' . $index, $exception->getMessage());
            }
        }
    }

    private function requireAgentToolsWaiverReason(mixed $reason): void
    {
        if (! is_string($reason) || trim($reason) === '') {
            throw InvalidManifestException::missingField('agent_tools waiver reason');
        }
    }

    /** @param array<string, mixed> $contribution */
    private function isPublicAgentToolContribution(array $contribution): bool
    {
        return ($contribution['context'] ?? null) === 'public'
            || ($contribution['surface'] ?? null) === 'public'
            || ($contribution['public'] ?? false) === true;
    }

    /** @param array<string, mixed> $contribution */
    private function validateAgentToolDeclaration(array $contribution, int $index): void
    {
        $fields = ['name', 'description', 'descriptionKey', 'inputSchema', 'outputSchema', 'effect', 'binding'];
        $declaration = array_intersect_key($contribution, array_flip($fields));

        if (! array_key_exists('name', $declaration) && is_string($contribution['key'] ?? null)) {
            $declaration['name'] = $contribution['key'];
        }

        if ($declaration === []) {
            return;
        }

        try {
            (new AgentToolDefinitionNormalizer)->normalize($declaration);
        } catch (InvalidArgumentException $invalidArgumentException) {
            throw InvalidManifestException::invalidField(
                'contributes.' . $index,
                $invalidArgumentException->getMessage(),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>|null  $namespacePrefixes
     */
    private function validateHealthChecks(array $data, ?array $namespacePrefixes, bool $isTrustedCore): void
    {
        if (! is_array($data['healthChecks'] ?? null) || ! array_is_list($data['healthChecks'])) {
            throw InvalidManifestException::missingField('healthChecks');
        }

        foreach ($data['healthChecks'] as $index => $healthCheck) {
            if (! is_array($healthCheck)) {
                throw InvalidManifestException::invalidField('healthChecks.' . $index, 'must be an object');
            }

            $this->rules->requiredStrings($healthCheck, ['key', 'label', 'class']);
            $this->validateClass((string) $healthCheck['class'], $namespacePrefixes, $isTrustedCore, ChecksExtensionHealth::class);
        }
    }

    /**
     * @param  array<string, mixed>|null  $composerJson
     * @return list<string>
     */
    private function composerNamespacePrefixes(?array $composerJson): array
    {
        $composerJson ??= [];

        $autoload = is_array($composerJson['autoload']['psr-4'] ?? null) ? $composerJson['autoload']['psr-4'] : [];
        $autoloadDev = is_array($composerJson['autoload-dev']['psr-4'] ?? null) ? $composerJson['autoload-dev']['psr-4'] : [];
        $prefixes = array_keys([...$autoload, ...$autoloadDev]);

        return array_values(array_unique(array_filter(
            array_map(static fn (string $prefix): string => rtrim($prefix, '\\') . '\\', $prefixes),
            static fn (string $prefix): bool => $prefix !== '\\',
        )));
    }

    /**
     * @param  list<string>|null  $namespacePrefixes  Null when no composer.json is available to judge ownership.
     */
    private function validateClass(string $class, ?array $namespacePrefixes, bool $isTrustedCore, string $expectedType): void
    {
        if ($namespacePrefixes !== null && ($namespacePrefixes === [] || ! $this->classIsInNamespace($class, $namespacePrefixes))) {
            throw InvalidManifestException::invalidField('class', $class . ' is outside the package Composer PSR-4 namespace');
        }

        if (! $isTrustedCore && $this->classIsInNamespace($class, self::TRUSTED_PLATFORM_NAMESPACE_PREFIXES)) {
            throw InvalidManifestException::invalidField('class', $class . ' spoofs a trusted Capell platform namespace');
        }

        if (! $this->loadClasses) {
            return;
        }

        if (! class_exists($class) && ! interface_exists($class)) {
            throw InvalidManifestException::invalidField('class', $class . ' cannot be resolved');
        }

        if (! is_a($class, $expectedType, true)) {
            throw InvalidManifestException::invalidField('class', sprintf('%s must implement or extend %s', $class, $expectedType));
        }
    }

    /**
     * @param  list<string>  $namespacePrefixes
     */
    private function classIsInNamespace(string $class, array $namespacePrefixes): bool
    {
        return array_any($namespacePrefixes, fn (string $namespacePrefix): bool => str_starts_with($class, $namespacePrefix));
    }

    private function expectedContributionContract(ExtensionContributionType $type): string
    {
        return match ($type) {
            ExtensionContributionType::AdminResource => RegistersExtensionAdminResource::class,
            ExtensionContributionType::Section => RegistersExtensionSection::class,
            ExtensionContributionType::PageType, ExtensionContributionType::PageVariation => RegistersExtensionPageType::class,
            ExtensionContributionType::DashboardFilamentWidget, ExtensionContributionType::OverviewStat => RegistersExtensionFilamentWidget::class,
            ExtensionContributionType::Permission => RegistersExtensionPermission::class,
            ExtensionContributionType::Route => RegistersExtensionRoute::class,
            ExtensionContributionType::Setting => RegistersExtensionSetting::class,
            ExtensionContributionType::FrontendComponent => RegistersExtensionFrontendComponent::class,
            ExtensionContributionType::ContentWidget => RegistersExtensionContentWidget::class,
            ExtensionContributionType::RenderHook => RegistersExtensionRenderHook::class,
            ExtensionContributionType::PublicRenderData => RegistersExtensionPublicRenderData::class,
            ExtensionContributionType::Asset => RegistersExtensionAsset::class,
            ExtensionContributionType::Migration => RunsExtensionMigration::class,
            ExtensionContributionType::ScheduledJob => RunsScheduledExtensionJob::class,
            ExtensionContributionType::HealthCheck => ChecksExtensionHealth::class,
            ExtensionContributionType::ContentGraph => ContentGraphExtractor::class,
            ExtensionContributionType::WorkflowAttention => ContributesWorkflowAttention::class,
            ExtensionContributionType::OutboundEvent => RegistersExtensionOutboundEvent::class,
            ExtensionContributionType::BlueprintSubject => RegistersExtensionBlueprintSubject::class,
            ExtensionContributionType::BuilderBlock => RegistersExtensionBuilderBlock::class,
            default => ExtensionContribution::class,
        };
    }
}
