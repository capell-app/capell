<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Permissions;

use Capell\Admin\Data\Reports\ReportDefinitionData;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Override;

/**
 * What each default role may do, as permission names the admin policies check.
 * Author writes and previews; Editor also publishes and restores; Administrator
 * also runs the site's navigation, settings, redirects and people. Each is given
 * on one site at a time and holds nothing on another site.
 *
 * Blueprints, layouts, themes, extensions, security, upgrades and reports are
 * shared by every site, so no default role holds them: the super admin does, and
 * in an embedded install so does anyone with "Show developer tools" switched on.
 * Each list is resolved in code, so an embedded install needs no permission tables.
 */
final class AdminRoleTemplatePermissions implements RoleTemplatePermissions
{
    use ResolvesShieldPermission;

    /**
     * In an embedded install no role record holds what an extension gives the default roles, so it is added here.
     */
    #[Override]
    public function permissionsFor(RoleTemplate $template): array
    {
        $own = $this->ownPermissionsFor($template);

        return InstallMode::isEmbedded()
            ? array_values(array_unique([...$own, ...resolve(EmbeddedExtensionPermissions::class)->for($template)]))
            : $own;
    }

    /**
     * What Capell itself gives the role, without the extensions.
     *
     * @return list<string>
     */
    public function ownPermissionsFor(RoleTemplate $template): array
    {
        return match ($template) {
            RoleTemplate::Author => $this->author(),
            RoleTemplate::Editor => $this->editor(),
            RoleTemplate::Administrator => $this->administrator(),
        };
    }

    #[Override]
    public function developerToolPermissions(): array
    {
        $everything = ['view_any', 'view', 'create', 'update', 'delete', 'delete_any', 'restore', 'restore_any', 'replicate', 'reorder'];

        return array_values(array_unique([
            ...$this->affixes('Blueprint', $everything),
            ...$this->affixes('Layout', $everything),
            ...$this->affixes('Theme', $everything),
            ...$this->affixes('BlockTemplate', $everything),
            ...$this->affixes('Language', ['view_any', 'view', 'create', 'update']),
            CapellPermission::ManageExtensions->name(),
            self::permission('view', 'SettingsPage'),
            self::permission('view', 'SiteHealthPage'),
            self::permission('view', 'ExtensionsPage'),
            CapellPermission::ManageAdvancedPresentationSettings->name(),
            self::permission('view', 'SecurityPage'),
            CapellPermission::ManageSecurity->name(),
            self::permission('view', 'UpgradePage'),
            CapellPermission::RunUpgrades->name(),
            ...$this->reportPages(),
        ]));
    }

    /**
     * Only Capell's own permission names. Resource names such as "Update:Page"
     * follow the host's Shield pattern and may name the host's own resources, so
     * the Gate leaves them to the host; Capell's policies ask UserAccess directly.
     */
    #[Override]
    public function declaredPermissions(): array
    {
        return array_values(array_unique(CapellPermission::names()));
    }

    /** @return list<string> */
    private function author(): array
    {
        return [
            ...$this->affixes('Page', ['view_any', 'view', 'create', 'update', 'edit_content', 'edit_layout']),
            ...$this->affixes('PageUrl', ['view_any', 'view', 'create', 'update']),
            ...$this->affixes('Media', ['view_any', 'view', 'create', 'update']),
            // Menus are site structure, so they start at Administrator. Authors and Editors see only
            // the dashboard, pages and media; the translation board is for a custom role.
        ];
    }

    /** @return list<string> */
    private function editor(): array
    {
        return array_values(array_unique([
            ...$this->author(),
            CapellPermission::PublishPage->name(),
            CapellPermission::RollbackPage->name(),
            ...$this->affixes('Page', ['restore']),
            self::permission('view', 'RecentlyDeletedPage'),
        ]));
    }

    /** @return list<string> */
    private function administrator(): array
    {
        return array_values(array_unique([
            ...$this->editor(),
            ...$this->affixes('Page', ['delete']),
            ...$this->affixes('Media', ['delete']),
            ...$this->affixes('Navigation', ['view_any', 'view', 'create', 'update', 'delete', 'reorder']),
            ...$this->affixes('Site', ['view_any', 'view', 'update']),
            // Redirects are page URL records and the redirect policy and sidebar entry ask for the page URL
            // permissions. An Administrator needs the delete one, which Authors and Editors do not hold.
            ...$this->affixes('PageUrl', ['delete']),
            // The people on this site: the user policy keeps these to people who share one of the administrator's sites.
            ...$this->affixes('User', ['view_any', 'view', 'create', 'update']),
            CapellPermission::UpdateOwnSite->name(),
            CapellPermission::ManageSitePermissions->name(),
            CapellPermission::ManagePageRestrictions->name(),
            self::permission('view', 'SitemapPage'),
            self::permission('view', 'SiteAdminMetricsPage'),
            self::permission('view', 'DashboardToolsPage'),
        ]));
    }

    /**
     * Every registered report, packages' included. Reports read the whole install rather
     * than one site, so they are developer tools.
     *
     * @return list<string>
     */
    private function reportPages(): array
    {
        return array_values(array_map(
            static fn (ReportDefinitionData $report): string => self::permission('view', class_basename($report->pageClass)),
            CapellAdmin::getReports(),
        ));
    }

    /**
     * @param  list<string>  $affixes
     * @return list<string>
     */
    private function affixes(string $subject, array $affixes): array
    {
        return array_map(static fn (string $affix): string => self::permission($affix, $subject), $affixes);
    }
}
