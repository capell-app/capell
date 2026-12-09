<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Capell\Admin\Data\Reports\ReportDefinitionData;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Settings\AdminSettings;
use Capell\Core\Contracts\Permissions\UserAccess;
use Override;
use Throwable;
use UnitEnum;

trait HasCapellReportPage
{
    #[Override]
    public static function getReportDefinition(): ?ReportDefinitionData
    {
        return CapellAdmin::getReport(static::reportKey());
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return static::getReportDefinition()?->resolvedLabel()
            ?? str(static::reportKey())->afterLast('.')->replace('_', ' ')->headline()->toString();
    }

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroupEnum::Reports;
    }

    #[Override]
    public static function getNavigationSort(): ?int
    {
        return static::getReportDefinition()?->navigationSort;
    }

    public static function isHiddenFromNavigationForCurrentUserRole(): bool
    {
        $report = static::getReportDefinition();

        if (! $report instanceof ReportDefinitionData) {
            return true;
        }

        try {
            $settings = resolve(AdminSettings::class);
        } catch (Throwable) {
            return ! $report->defaultEnabled;
        }

        $roleNames = self::currentUserRoleNames();

        if ($roleNames === []) {
            return ! $settings->isReportEnabledForRole('', $report);
        }

        return array_all($roleNames, fn (string $roleName): bool => ! $settings->isReportEnabledForRole($roleName, $report));
    }

    /** Whether the Reports page lists this report for the signed-in person. */
    public static function isListedForCurrentUser(): bool
    {
        return static::shouldRegisterCapellReportNavigation() && static::canAccess();
    }

    protected static function shouldRegisterCapellReportNavigation(): bool
    {
        $report = static::getReportDefinition();

        if (! $report instanceof ReportDefinitionData) {
            return false;
        }

        if (! $report->defaultEnabled) {
            return false;
        }

        return ! static::isHiddenFromNavigationForCurrentUserRole();
    }

    /** @return list<string> */
    private static function currentUserRoleNames(): array
    {
        return resolve(UserAccess::class)->roleNames(auth()->user());
    }
}
