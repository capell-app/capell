<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Upgrade;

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

        $author = $gained === null ? null : $this->authorRole();

        if ($author instanceof Role && $this->onlyChangesPageAddresses($author)) {
            $context->addNote(__('capell-admin::message.author_only_changes_page_addresses'));
        }

        if ($author instanceof Role && $author->permissions()->where('name', CapellPermission::PublishPage->name())->exists()) {
            $context->addNote(__('capell-admin::message.author_can_publish'));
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

    private function authorRole(): ?Role
    {
        $registrar = resolve(PermissionRegistrar::class);
        $role = Role::query()->where('name', RolePreset::Author->roleName())->where('guard_name', (string) config('auth.defaults.guard', 'web'))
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
