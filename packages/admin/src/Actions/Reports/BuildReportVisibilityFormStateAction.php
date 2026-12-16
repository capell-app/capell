<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Reports;

use Capell\Admin\Data\Reports\ReportDefinitionData;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Settings\AdminSettings;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\Models\Role;

/**
 * Builds the report-by-role matrix shown on the settings page: one row per
 * report, one ticked box per role. Role boxes are keyed by the role's position
 * in roles(), so role names never become form state paths.
 */
final class BuildReportVisibilityFormStateAction
{
    use AsFake;
    use AsObject;

    /**
     * @return list<array{name: string, label: string}>
     */
    public static function roles(): array
    {
        // An embedded install's roles are Capell's three templates, which UserAccess answers with;
        // the host's Spatie roles are not Capell's to list.
        $roleNames = InstallMode::isEmbedded()
            ? collect(RoleTemplate::cases())->map(fn (RoleTemplate $template): string => $template->value)->sort()
            : Role::query()->orderBy('name')->pluck('name');

        return array_values($roleNames
            ->filter(fn (mixed $roleName): bool => is_string($roleName) && $roleName !== '')
            ->map(fn (string $roleName): array => [
                'name' => $roleName,
                'label' => str($roleName)->replace('_', ' ')->headline()->toString(),
            ])
            ->values()
            ->all());
    }

    /**
     * @return list<array{report_key: string, report_label: string, report_description: string, roles: array<int, bool>}>
     */
    public function handle(?AdminSettings $settings = null): array
    {
        $settings ??= AdminSettings::instance();
        $roles = self::roles();

        return array_values(collect(CapellAdmin::getReports())
            ->map(fn (ReportDefinitionData $report): array => [
                'report_key' => $report->key,
                'report_label' => $report->resolvedLabel(),
                'report_description' => $report->resolvedDescription(),
                'roles' => array_map(
                    fn (array $role): bool => $settings->isReportEnabledForRole($role['name'], $report),
                    $roles,
                ),
            ])
            ->values()
            ->all());
    }
}
