<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Permissions;

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Override;

/**
 * What each role template may do, as permission names the admin policies check.
 * Editor writes and previews; Publisher also publishes and restores; Site admin
 * also runs the site's navigation, settings and redirects; Developer also changes
 * blueprints, layouts, themes and extensions. Each list is resolved in code, so
 * an embedded install needs no permission tables.
 */
final class AdminRoleTemplatePermissions implements RoleTemplatePermissions
{
    use ResolvesShieldPermission;

    #[Override]
    public function permissionsFor(RoleTemplate $template): array
    {
        return match ($template) {
            RoleTemplate::Editor => $this->editor(),
            RoleTemplate::Publisher => $this->publisher(),
            RoleTemplate::SiteAdmin => $this->siteAdmin(),
            RoleTemplate::Developer => $this->developer(),
        };
    }

    #[Override]
    public function declaredPermissions(): array
    {
        $names = CapellPermission::names();

        foreach (RoleTemplate::cases() as $template) {
            array_push($names, ...$this->permissionsFor($template));
        }

        return array_values(array_unique($names));
    }

    /** @return list<string> */
    private function editor(): array
    {
        return [
            ...$this->affixes('Page', ['view_any', 'view', 'create', 'update', 'edit_content', 'edit_layout']),
            ...$this->affixes('PageUrl', ['view_any', 'view', 'create', 'update']),
            ...$this->affixes('Media', ['view_any', 'view', 'create', 'update']),
            ...$this->affixes('Navigation', ['view_any', 'view']),
        ];
    }

    /** @return list<string> */
    private function publisher(): array
    {
        return array_values(array_unique([
            ...$this->editor(),
            CapellPermission::PublishPage->name(),
            CapellPermission::RollbackPage->name(),
            ...$this->affixes('Page', ['restore']),
        ]));
    }

    /** @return list<string> */
    private function siteAdmin(): array
    {
        return array_values(array_unique([
            ...$this->publisher(),
            ...$this->affixes('Page', ['delete']),
            ...$this->affixes('Media', ['delete']),
            ...$this->affixes('Navigation', ['create', 'update', 'delete', 'reorder']),
            ...$this->affixes('Site', ['view_any', 'view', 'update']),
            ...$this->affixes('Theme', ['view_any', 'view', 'update']),
            ...$this->affixes('Redirect', ['view_any', 'view', 'create', 'update', 'delete']),
            CapellPermission::UpdateOwnSite->name(),
            CapellPermission::ManagePageRestrictions->name(),
        ]));
    }

    /** @return list<string> */
    private function developer(): array
    {
        $everything = ['view_any', 'view', 'create', 'update', 'delete', 'delete_any', 'restore', 'restore_any', 'replicate', 'reorder'];

        return array_values(array_unique([
            ...$this->siteAdmin(),
            ...$this->affixes('Blueprint', $everything),
            ...$this->affixes('Layout', $everything),
            ...$this->affixes('Theme', $everything),
            ...$this->affixes('BlockTemplate', $everything),
            ...$this->affixes('Language', ['view_any', 'view', 'create', 'update']),
            CapellPermission::ManageExtensions->name(),
            CapellPermission::ManageAdvancedPresentationSettings->name(),
        ]));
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
