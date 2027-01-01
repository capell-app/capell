<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Upgrade;

use Capell\Admin\Actions\GrantCapellDefaultRolePermissionsAction;
use Capell\Admin\Actions\Shield\ResolveDefaultRolePermissionsAction;
use Capell\Admin\Actions\SyncCapellPermissionsAction;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Support\AdminRuntimeActivator;
use Capell\Admin\Support\Permissions\HostAccountPolicies;
use Capell\Admin\Support\Permissions\RowsUnderEarlierUserName;
use Capell\Core\Contracts\UpgradeTaskContract;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Enums\Install\InstallMode;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Artisan;
use Override;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * An upgrade can add resources, pages, widgets and permissions, so every upgrade regenerates the
 * Shield permissions, adds new Capell permissions to existing roles without removing custom ones,
 * and rebuilds Filament's cached components and published assets.
 */
final readonly class RefreshAdminPanelUpgradeTask implements UpgradeTaskContract
{
    public function __construct(private AdminRuntimeActivator $runtime) {}

    #[Override]
    public function label(): string
    {
        return __('capell-admin::message.upgrade_refresh_admin_panel');
    }

    #[Override]
    public function run(UpgradeContext $context): bool
    {
        $this->runtime->activate();

        // Never let Shield scaffold policy stubs into app/Policies on upgrade; see SetupCommand::setupAuthentication().
        config()->set('filament-shield.policies.generate', false);

        // An embedded install leaves the host's permission tables alone: Shield would write to them.
        if (! InstallMode::isEmbedded()) {
            // Shield makes some of Capell's own permissions, so this looks at what the site has before that.
            resolve(GrantCapellDefaultRolePermissionsAction::class)->forgetLostPermissions();
            $this->call('shield:generate', [
                '--all' => true,
                '--ignore-existing-policies' => true,
                '--exclude' => [],
                '--option' => 'permissions',
                '--panel' => Filament::getCurrentOrDefaultPanel()?->getId(),
            ]);
        }

        $gained = SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade);

        if (is_array($gained) && $gained !== []) {
            $context->addNote(__('capell-admin::message.administrator_permissions_gained', ['permissions' => implode(', ', $gained)]));
        }

        $author = $gained === null ? null : $this->defaultRole(RolePreset::Author);

        if ($author instanceof Role && $this->onlyChangesPageAddresses($author)) {
            $context->addNote(__('capell-admin::message.author_only_changes_page_addresses'));
        }

        if ($author instanceof Role && $author->permissions()->where('name', CapellPermission::PublishPage->name())->exists()) {
            $context->addNote(__('capell-admin::message.author_can_publish'));
        }

        if ($author instanceof Role && $this->administratorWasMadeWithFullList($author)) {
            $context->addNote(__('capell-admin::message.administrator_holds_full_list'));
        }

        $accounts = HostAccountPolicies::notice();

        if ($accounts !== null) {
            $context->addNote($accounts);
        }

        $earlierName = RowsUnderEarlierUserName::notice();

        if ($earlierName !== null) {
            $context->addNote($earlierName);
        }

        $this->call('filament:clear-cached-components');
        $this->call('filament:cache-components');
        $this->call('filament:assets');

        return true;
    }

    private function defaultRole(RolePreset $preset): ?Role
    {
        $registrar = resolve(PermissionRegistrar::class);
        $role = Role::query()->where('name', $preset->roleName())->where('guard_name', (string) config('auth.defaults.guard', 'web'))
            // With roles kept per site, one site's own role of this name is not the default role.
            ->when($registrar->teams, fn (Builder $query): Builder => $query->whereNull($registrar->teamsKey))
            ->first();

        return $role instanceof Role ? $role : null;
    }

    /**
     * An earlier upgrade could create the Author role with page addresses only. An owner could also have
     * unticked everything else, and nothing stored tells the two apart, so this only says what to do.
     */
    private function onlyChangesPageAddresses(Role $role): bool
    {
        $addresses = array_map(ResourceEnum::PageUrl->permission(...), ['view_any', 'view', 'create', 'update']);
        $defaults = ResolveDefaultRolePermissionsAction::run($role->name, $role->guard_name);
        $held = array_intersect($role->permissions()->pluck('name')->all(), $defaults);

        return $held !== [] && array_diff($held, $addresses) === [];
    }

    /**
     * An Administrator role that the upgrade renamed is as old as Editor. One made together with Author, later than
     * Editor, was created with the whole default list, and the site's earlier administrator role was joined to it.
     * Nothing stored says what an owner had taken from the earlier role, so this only says where to look, and only
     * while the role still holds everything.
     */
    private function administratorWasMadeWithFullList(Role $author): bool
    {
        $administrator = $this->defaultRole(RolePreset::Administrator);
        $madeAt = $administrator?->created_at;
        $authorMadeAt = $author->created_at;
        $editorMadeAt = $this->defaultRole(RolePreset::Editor)?->created_at;

        if (! $administrator instanceof Role || $madeAt === null || $authorMadeAt === null || $editorMadeAt === null) {
            return false;
        }

        if ($madeAt->diffInSeconds($authorMadeAt, absolute: true) > 5 || $editorMadeAt->diffInSeconds($madeAt) < 60) {
            return false;
        }

        $defaults = ResolveDefaultRolePermissionsAction::run($administrator->name, $administrator->guard_name);

        // Copying pages joined the default roles later, and an upgrade gives it to nobody.
        $defaults = array_diff($defaults, [ResourceEnum::Page->permission('replicate')]);

        return $defaults !== [] && array_diff($defaults, $administrator->permissions()->pluck('name')->all()) === [];
    }

    /** @param array<string, mixed> $arguments */
    private function call(string $command, array $arguments = []): void
    {
        $exitCode = Artisan::call($command, $arguments);

        throw_if($exitCode !== 0, RuntimeException::class, trim(Artisan::output()) . ' ' . __('capell-core::message.required_command_failed', [
            'command' => $command,
            'exit_code' => $exitCode,
        ]));
    }
}
