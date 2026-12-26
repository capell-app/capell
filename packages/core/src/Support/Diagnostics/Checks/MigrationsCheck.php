<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Actions\Diagnostics\ResolvePendingMigrationsAction;
use Capell\Core\Actions\Upgrade\ResolvePendingSettingsMigrationsAction;
use Capell\Core\Actions\Upgrade\ResolvePendingUpgradeMigrationsAction;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Diagnostics\CapellRuntimeSchemaContract;
use Illuminate\Database\Migrations\Migrator;

final class MigrationsCheck extends AbstractDoctorCheck
{
    private const int EXAMPLE_LIMIT = 3;

    public function __construct(private readonly CapellRuntimeSchemaContract $runtimeSchema) {}

    protected function id(): string
    {
        return 'core.migrations';
    }

    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Critical;
    }

    protected function run(bool $installSummary): DoctorCheckResultData
    {
        $pending = ResolvePendingMigrationsAction::run();
        $missingTables = $this->runtimeSchema->missingTables();
        $label = __('capell-core::health.migrations.label');
        $evidence = ['pending_migrations' => $pending, 'missing_tables' => $missingTables, 'required_tables' => $this->runtimeSchema->requiredTables()];

        // A plain migrate would run these on tables that belong to the host, so they must be deleted, not run.
        $leftovers = array_values(array_diff($pending, InstallMode::withoutHostPermissionMigrations($pending)));

        if ($leftovers !== []) {
            $files = implode(', ', array_map(static fn (string $migration): string => 'database/migrations/' . $migration . '.php', $leftovers));

            return new DoctorCheckResultData(
                label: $label,
                passed: false,
                message: trans_choice('capell-core::health.migrations.embedded_leftovers', count($leftovers)),
                remediation: count($leftovers) === count($pending)
                    ? __('capell-core::health.migrations.embedded_leftovers_remediation', ['files' => $files])
                    : __('capell-core::health.migrations.embedded_leftovers_then_migrate_remediation', ['files' => $files]),
                evidence: [...$evidence, 'host_permission_migrations' => $leftovers],
            );
        }

        if ($pending !== []) {
            return new DoctorCheckResultData(
                label: $label,
                passed: false,
                message: trans_choice('capell-core::health.migrations.pending', count($pending), ['examples' => implode(', ', array_slice($pending, 0, self::EXAMPLE_LIMIT))]),
                remediation: __('capell-core::health.migrations.pending_remediation'),
                evidence: $evidence,
            );
        }

        if ($missingTables !== []) {
            return new DoctorCheckResultData(
                label: $label,
                passed: false,
                message: __('capell-core::health.migrations.missing_tables', ['tables' => implode(', ', $missingTables)]),
                remediation: __('capell-core::health.migrations.missing_tables_remediation'),
                evidence: $evidence,
            );
        }

        $waiting = $this->waitingForUpgrade();

        if ($waiting !== []) {
            return new DoctorCheckResultData(
                label: $label,
                passed: false,
                message: trans_choice('capell-core::health.migrations.waiting_for_upgrade', count($waiting), ['examples' => implode(', ', array_slice($waiting, 0, self::EXAMPLE_LIMIT))]),
                remediation: __('capell-core::health.migrations.waiting_for_upgrade_remediation'),
                evidence: [...$evidence, 'waiting_for_upgrade' => $waiting],
            );
        }

        return new DoctorCheckResultData(label: $label, passed: true, message: __('capell-core::health.migrations.passed'), evidence: $evidence);
    }

    /**
     * A package added with Composer keeps its migrations to itself until the upgrade publishes them, so a plain
     * migrate does not know them.
     *
     * @return list<string>
     */
    private function waitingForUpgrade(): array
    {
        $repository = resolve(Migrator::class)->getRepository();

        if (! $repository->repositoryExists()) {
            return [];
        }

        $schema = ResolvePendingUpgradeMigrationsAction::run();

        return array_keys([...$schema->core, ...$schema->published, ...ResolvePendingSettingsMigrationsAction::run($repository->getRan())]);
    }
}
