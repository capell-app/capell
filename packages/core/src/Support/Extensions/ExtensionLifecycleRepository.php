<?php

declare(strict_types=1);

namespace Capell\Core\Support\Extensions;

use Capell\Core\Actions\ResolveExtensionRuntimeGateAction;
use Capell\Core\Data\ExtensionRuntimeGateData;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\ExtensionProviderRecoveryStateEnum;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Exceptions\SchemaProbeFailedException;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\Marketplace\ExtensionCommercialPolicy;
use Capell\Core\Support\TableName;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Throwable;

final class ExtensionLifecycleRepository
{
    public const string ACTIVATION_PENDING_KEY = 'activation_pending';

    public const string SETUP_PENDING_KEY = 'setup_pending';

    /** On Core's own record: the extensions that were in use here and have been removed. */
    private const string REMOVED_KEY = 'removed_extensions';

    /** On Core's own record: the extensions that are off and whose data was deleted. */
    private const string DATA_DELETED_KEY = 'extensions_without_data';

    private const string CORE = 'capell-app/core';

    /** @var array<string, ExtensionStatusEnum|null> */
    private array $statusCache = [];

    /** @var array<string, ExtensionRuntimeGateData|null> */
    private array $runtimeGateCache = [];

    /** @var array<string, CapellExtension|null> */
    private array $recordCache = [];

    private bool $recordsPreloaded = false;

    /** The first failed lifecycle read since the caches were last cleared. */
    private ?Throwable $readFailure = null;

    /**
     * The resolved lifecycle table name. Every installed-package check probes
     * this table, and a bootstrap performs thousands of those checks, so the
     * alias and prefix configuration is read once per repository rather than
     * on every probe.
     */
    private ?string $tableName = null;

    public function __construct(private readonly RuntimeSchemaState $schemaState) {}

    /** @param Collection<string, PackageData> $packages */
    public function status(string $name, Collection $packages): ?ExtensionStatusEnum
    {
        if (array_key_exists($name, $this->statusCache)) {
            return $this->statusCache[$name];
        }

        $extension = $this->record($name, $packages);

        return $extension instanceof CapellExtension
            ? $this->statusCache[$name] = $extension->status
            : null;
    }

    /** @param Collection<string, PackageData> $packages */
    public function runtimeGateAllows(string $name, Collection $packages): ?bool
    {
        if (array_key_exists($name, $this->runtimeGateCache)) {
            return $this->runtimeGateCache[$name]?->allowed;
        }

        $extension = $this->record($name, $packages);

        if (! $extension instanceof CapellExtension) {
            $this->runtimeGateCache[$name] = null;

            return null;
        }

        $this->runtimeGateCache[$name] = ResolveExtensionRuntimeGateAction::run($extension);

        return $this->runtimeGateCache[$name]?->allowed;
    }

    /** @param Collection<string, PackageData> $packages */
    public function commerciallyAuthorised(string $name, Collection $packages): bool
    {
        $extension = $this->record($name, $packages);
        $policy = resolve(ExtensionCommercialPolicy::class);
        if (! $policy->requiresAuthorisation($name, $extension)) {
            return true;
        }

        if (! $extension instanceof CapellExtension) {
            return $policy->isLocalDevelopment($name);
        }

        return $this->runtimeGateAllows($name, $packages) === true;
    }

    public function recordInstalled(string $name, ?PackageData $package, ?string $actor = null): void
    {
        if (! $this->writableTableExists()) {
            return;
        }

        // From here on the extension can have data again.
        $this->rememberDataDeleted($name, false);

        $existing = CapellExtension::query()->where('composer_name', $name)->first();
        $existingEnabledAt = $existing instanceof CapellExtension ? $existing->enabled_at : null;
        $existingInstalledAt = $existing instanceof CapellExtension ? $existing->installed_at : null;
        $wasRecovery = $existing instanceof CapellExtension
            && ($existing->provider_recovery_state === ExtensionProviderRecoveryStateEnum::Quarantined
                || in_array($existing->status, [ExtensionStatusEnum::Disabled, ExtensionStatusEnum::Failed], true));
        $recoveryEvents = $this->recoveryEvents($existing);

        if ($wasRecovery) {
            $recoveryEvents[] = [
                'event' => 'reenabled',
                'actor' => $actor,
                'provider' => $existing?->provider_recovery_provider,
                'occurred_at' => now()->toIso8601String(),
            ];
        }

        CapellExtension::query()->updateOrCreate(
            ['composer_name' => $name],
            [
                'name' => $package?->getShortName(),
                'description' => $package?->getDescription(),
                'version' => $package?->version,
                'source' => $package?->path !== null ? 'local' : 'composer',
                'status' => ExtensionStatusEnum::Enabled,
                'enabled_at' => $existingEnabledAt ?? now(),
                'disabled_at' => null,
                'failed_at' => null,
                'installed_at' => $existingInstalledAt ?? now(),
                'metadata' => [
                    ...array_intersect_key(is_array($existing?->metadata) ? $existing->metadata : [], [self::REMOVED_KEY => true, self::DATA_DELETED_KEY => true]),
                    ...$this->packageMetadata($package),
                ],
                'provider_recovery_state' => ExtensionProviderRecoveryStateEnum::Healthy,
                'provider_recovery_provider' => null,
                'provider_recovery_reason' => null,
                'provider_recovery_at' => null,
                'provider_recovery_events' => $this->limitRecoveryEvents($recoveryEvents),
            ],
        );
    }

    public function recordProviderQuarantined(
        string $name,
        string $provider,
        string $reason,
        ?PackageData $package,
    ): void {
        // Quarantine runs while providers register, so an unreachable database must
        // not turn a contained provider failure into a failed boot. The caller keeps
        // the in-memory quarantine; the record is written only when the table can be
        // probed, and is not retried until the next boot that can reach the database.
        if (! $this->tableExists(refresh: true)) {
            return;
        }

        $existing = CapellExtension::query()->where('composer_name', $name)->first();
        $occurredAt = now();
        $recoveryEvents = $this->recoveryEvents($existing);
        $recoveryEvents[] = [
            'event' => 'quarantined',
            'actor' => 'system',
            'provider' => $provider,
            'reason' => $reason,
            'occurred_at' => $occurredAt->toIso8601String(),
        ];

        CapellExtension::query()->updateOrCreate(
            ['composer_name' => $name],
            [
                'name' => $package?->getShortName(),
                'description' => $package?->getDescription(),
                'version' => $package?->version,
                'source' => $package?->path !== null ? 'local' : 'composer',
                'status' => ExtensionStatusEnum::Failed,
                'enabled_at' => null,
                'failed_at' => $occurredAt,
                'installed_at' => $existing?->installed_at,
                'metadata' => array_merge(
                    is_array($existing?->metadata) ? $existing->metadata : [],
                    $this->packageMetadata($package),
                ),
                'provider_recovery_state' => ExtensionProviderRecoveryStateEnum::Quarantined,
                'provider_recovery_provider' => $provider,
                'provider_recovery_reason' => $reason,
                'provider_recovery_at' => $occurredAt,
                'provider_recovery_events' => $this->limitRecoveryEvents($recoveryEvents),
            ],
        );
    }

    /** @param array<string, mixed> $metadata */
    public function recordLifecycle(
        string $name,
        ExtensionStatusEnum $status,
        ?PackageData $package,
        array $metadata = [],
    ): void {
        if (! $this->writableTableExists()) {
            return;
        }

        if ($status === ExtensionStatusEnum::Installing) {
            $this->rememberDataDeleted($name, false);
        }

        $existing = CapellExtension::query()->where('composer_name', $name)->first();
        $existingMetadata = is_array($existing?->metadata) ? $existing->metadata : [];

        CapellExtension::query()->updateOrCreate(
            ['composer_name' => $name],
            [
                'name' => $package?->getShortName(),
                'description' => $package?->getDescription(),
                'version' => $package?->version,
                'source' => $package?->path !== null ? 'local' : 'composer',
                'status' => $status,
                'enabled_at' => null,
                'disabled_at' => $status === ExtensionStatusEnum::Disabled ? now() : null,
                'failed_at' => $status === ExtensionStatusEnum::Failed ? now() : null,
                'installed_at' => $existing?->installed_at,
                'metadata' => array_merge($existingMetadata, $this->packageMetadata($package), $metadata),
            ],
        );
    }

    /**
     * Records that an installed extension has not finished activating: its
     * lifecycle work is done, but the component cache refresh, installed
     * notifications or event have not all completed. A retried install runs
     * only that activation, never the lifecycle work again.
     */
    public function markActivationPending(string $name, bool $pending): void
    {
        $this->mark($name, self::ACTIVATION_PENDING_KEY, $pending);
    }

    /** Records that an installed extension still has to run the setup it declares. */
    public function markSetupPending(string $name, bool $pending): void
    {
        $this->mark($name, self::SETUP_PENDING_KEY, $pending);
    }

    /**
     * When an earlier try to install this extension began, if that try never finished. One that stopped before its
     * last step counts from when the extension was recorded as installed; one that failed sooner counts from when its
     * record was made. Removing the extension removes the record, so adding it again starts afresh.
     */
    public function stoppedInstallBegan(string $name): ?DateTimeInterface
    {
        if (! $this->tableExists()) {
            return null;
        }

        $extension = CapellExtension::query()->where('composer_name', $name)->first();

        if ($extension?->installed_at !== null) {
            return $this->isActivationPending($name) ? $extension->installed_at : null;
        }

        return in_array($extension?->status, [ExtensionStatusEnum::Installing, ExtensionStatusEnum::Failed], true)
            ? $extension->created_at
            : null;
    }

    public function isActivationPending(string $name): bool
    {
        return $this->isMarked($name, self::ACTIVATION_PENDING_KEY);
    }

    public function isSetupPending(string $name): bool
    {
        return $this->isMarked($name, self::SETUP_PENDING_KEY);
    }

    /** @return list<string> */
    public function enabledWithSetupPending(): array
    {
        if (! $this->tableExists()) {
            return [];
        }

        return array_values(CapellExtension::query()
            ->where('status', ExtensionStatusEnum::Enabled)
            ->orderBy('composer_name')
            ->get(['composer_name', 'metadata'])
            ->filter(static fn (CapellExtension $extension): bool => ($extension->metadata[self::SETUP_PENDING_KEY] ?? false) === true)
            ->map(static fn (CapellExtension $extension): string => $extension->composer_name)
            ->all());
    }

    public function delete(string $name): void
    {
        if (! $this->writableTableExists()) {
            return;
        }

        $extension = CapellExtension::query()->where('composer_name', $name)->first();

        if ($extension instanceof CapellExtension && in_array($extension->status, [ExtensionStatusEnum::Enabled, ExtensionStatusEnum::Disabled], true)) {
            $this->rememberRemoved($name);
        }

        $extension?->delete();
    }

    /** Whether the extension was in use on this site and has been removed. Its content can still be there. */
    public function wasRemoved(string $name): bool
    {
        return $this->tableExists() && in_array($name, $this->namesOnCoreRecord($this->coreRecord(), self::REMOVED_KEY), true);
    }

    /** Whether the extension's data was deleted and it has not been installed since, however that was done. */
    public function isDataDeleted(string $name): bool
    {
        return $this->tableExists() && in_array($name, $this->namesOnCoreRecord($this->coreRecord(), self::DATA_DELETED_KEY), true);
    }

    public function rememberDataDeleted(string $name, bool $deleted = true): void
    {
        if (! $this->writableTableExists()) {
            return;
        }

        $core = $this->coreRecord();
        $names = $this->namesOnCoreRecord($core, self::DATA_DELETED_KEY);

        if (! $core instanceof CapellExtension || $name === self::CORE || in_array($name, $names, true) === $deleted) {
            return;
        }

        $this->writeNamesOnCoreRecord($core, self::DATA_DELETED_KEY, $deleted ? [...$names, $name] : array_diff($names, [$name]));
    }

    /**
     * Reads the durable lifecycle record, bypassing this repository's caches, with a
     * shared lock for package admission. A disable, quarantine or uninstall updates
     * or deletes the same row and so needs an exclusive lock: it waits for admitted
     * work to commit, and admission waits for it.
     */
    public function freshRecordForAdmission(string $name): ?CapellExtension
    {
        if (! $this->tableExists()) {
            return null;
        }

        return CapellExtension::query()->where('composer_name', $name)->sharedLock()->first();
    }

    /**
     * Whether answers now come from the lifecycle table itself. Before the database is bound, while
     * the table is missing or after a failed read, answers rest on the absence of records and must be
     * asked again rather than kept.
     */
    public function recordsLoaded(): bool
    {
        return $this->recordsPreloaded && ! $this->readFailure instanceof Throwable;
    }

    /**
     * Read through the lifecycle cache if boot has not done so yet. Recovery must not
     * hide a failure that affected this runtime's package decisions; clear() starts a new snapshot.
     *
     * @param  Collection<string, PackageData>  $packages
     */
    public function readFailure(Collection $packages): ?Throwable
    {
        if (! $this->readFailure instanceof Throwable) {
            $this->preloadRecords($packages);

            // Packages registered after preload still need their first lifecycle read.
            foreach ($packages as $package) {
                if ($this->readFailure instanceof Throwable) {
                    break;
                }

                if (! $package->isCore()) {
                    $this->record($package->name, $packages);
                }
            }
        }

        return $this->readFailure;
    }

    public function connectionName(): string
    {
        return (string) (new CapellExtension)->getConnection()->getName();
    }

    public function clear(): void
    {
        $this->statusCache = [];
        $this->runtimeGateCache = [];
        $this->recordCache = [];
        $this->recordsPreloaded = false;
        $this->readFailure = null;

        // Forget only a name this repository resolved: resolving here would
        // make a clear throw on invalid table configuration.
        if ($this->tableName !== null) {
            $this->schemaState->forgetTable($this->tableName);
            $this->tableName = null;
        }
    }

    /**
     * @internal Read the lifecycle record used by the runtime gate.
     *
     * @param  Collection<string, PackageData>  $packages
     */
    public function record(string $name, Collection $packages): ?CapellExtension
    {
        if (array_key_exists($name, $this->recordCache)) {
            return $this->recordCache[$name];
        }

        $this->preloadRecords($packages);

        if (array_key_exists($name, $this->recordCache)) {
            return $this->recordCache[$name];
        }

        if (! $this->tableExists()) {
            return null;
        }

        try {
            return $this->recordCache[$name] = CapellExtension::query()
                ->where('composer_name', $name)
                ->first();
        } catch (Throwable $throwable) {
            $this->readFailure ??= $throwable;

            return null;
        }
    }

    /** @param Collection<string, PackageData> $packages */
    private function preloadRecords(Collection $packages): void
    {
        if ($this->recordsPreloaded || ! $this->tableExists()) {
            return;
        }

        $packageNames = $packages
            ->reject(fn (PackageData $package): bool => $package->isCore())
            ->map(fn (PackageData $package): string => $package->name)
            ->values()
            ->all();

        if ($packageNames === []) {
            return;
        }

        try {
            $extensions = CapellExtension::query()
                ->whereIn('composer_name', $packageNames)
                ->get()
                ->keyBy('composer_name');

            foreach ($packageNames as $packageName) {
                $extension = $extensions->get($packageName);
                $this->recordCache[$packageName] = $extension instanceof CapellExtension ? $extension : null;
            }

            $this->recordsPreloaded = true;
        } catch (Throwable $throwable) {
            $this->readFailure ??= $throwable;
            $this->recordCache = [];
        }
    }

    private function tableExists(bool $refresh = false): bool
    {
        try {
            return app()->bound('db')
                && $this->schemaState->hasTableOrFail($this->tableName(), refresh: $refresh);
        } catch (SchemaProbeFailedException $schemaProbeFailedException) {
            $this->readFailure ??= $schemaProbeFailedException->getPrevious() ?? $schemaProbeFailedException;

            return false;
        }
    }

    private function tableName(): string
    {
        return $this->tableName ??= TableName::resolve('capell_extensions');
    }

    private function writableTableExists(): bool
    {
        return app()->bound('db')
            && $this->schemaState->hasTableOrFail($this->tableName(), refresh: true);
    }

    /** @return array<string, string|null> */
    private function packageMetadata(?PackageData $package): array
    {
        return [
            'product_group' => $package?->getProductGroup(),
            'tier' => $package?->getTier(),
            'kind' => $package?->getKind(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function recoveryEvents(?CapellExtension $extension): array
    {
        if (! $extension instanceof CapellExtension || ! is_array($extension->provider_recovery_events)) {
            return [];
        }

        return array_values(array_filter(
            $extension->provider_recovery_events,
            is_array(...),
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @return list<array<string, mixed>>
     */
    private function limitRecoveryEvents(array $events): array
    {
        return array_slice($events, -20);
    }

    private function rememberRemoved(string $name): void
    {
        $core = $this->coreRecord();

        if (! $core instanceof CapellExtension || $name === self::CORE) {
            return;
        }

        $this->writeNamesOnCoreRecord($core, self::REMOVED_KEY, [...$this->namesOnCoreRecord($core, self::REMOVED_KEY), $name]);
    }

    /** @param array<array-key, string> $names */
    private function writeNamesOnCoreRecord(CapellExtension $core, string $key, array $names): void
    {
        $core->forceFill(['metadata' => [
            ...(is_array($core->metadata) ? $core->metadata : []),
            $key => array_values(array_unique($names)),
        ]])->save();
        unset($this->recordCache[self::CORE]);
    }

    private function coreRecord(): ?CapellExtension
    {
        return CapellExtension::query()->where('composer_name', self::CORE)->first();
    }

    /** @return list<string> */
    private function namesOnCoreRecord(?CapellExtension $core, string $key): array
    {
        $names = is_array($core?->metadata) ? ($core->metadata[$key] ?? []) : [];

        return is_array($names) ? array_values(array_filter($names, is_string(...))) : [];
    }

    private function mark(string $name, string $key, bool $pending): void
    {
        if (! $this->writableTableExists()) {
            return;
        }

        $extension = CapellExtension::query()->where('composer_name', $name)->first();

        if (! $extension instanceof CapellExtension) {
            return;
        }

        $metadata = is_array($extension->metadata) ? $extension->metadata : [];

        if ($pending) {
            $metadata[$key] = true;
        } else {
            unset($metadata[$key]);
        }

        $extension->forceFill(['metadata' => $metadata])->save();
        unset($this->recordCache[$name]);
    }

    private function isMarked(string $name, string $key): bool
    {
        if (! $this->tableExists()) {
            return false;
        }

        $metadata = CapellExtension::query()->where('composer_name', $name)->value('metadata');

        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true);
        }

        return is_array($metadata) && ($metadata[$key] ?? false) === true;
    }
}
