<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Users\Widgets;

use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\UserAccountStatus;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Users\UserListState;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * Super admin, editor, pending invitation and two-factor-off counts above the
 * Users list. Each tile opens the list filtered to the people it counts, and
 * counts only the accounts the viewer may see there.
 *
 * Adopt the shared admin list kit's tiles once it lands in Core.
 */
final class UserStatsWidget extends StatsOverviewWidget
{
    protected static bool $isLazy = true;

    protected ?string $pollingInterval = null;

    /** @return array<int, Stat> */
    #[Override]
    protected function getStats(): array
    {
        $resource = $this->userResource();
        $query = $resource::getEloquentQuery();
        $model = $query->getModel();

        $stats = [
            $this->roleStat(UserListState::superAdminRoleName(), __('capell-admin::users_list.tiles.super_admins'), 'heroicon-o-shield-check', 'primary', $query),
            $this->roleStat(UserListState::editorRoleName(), __('capell-admin::users_list.tiles.editors'), 'heroicon-o-pencil-square', 'info', $query),
            $this->stat(
                __('capell-admin::users_list.tiles.pending_invites'),
                UserListState::whereStatus(clone $query, UserAccountStatus::Invited)->count(),
                'heroicon-o-envelope',
                'warning',
                ['status' => ['value' => UserAccountStatus::Invited->value]],
            ),
        ];

        if (UserListState::twoFactorColumn($model) !== null) {
            $stats[] = $this->stat(
                __('capell-admin::users_list.tiles.two_factor_off'),
                UserListState::whereTwoFactor(clone $query, enabled: false)->count(),
                'heroicon-o-lock-open',
                'danger',
                ['two_factor' => ['value' => '0']],
            );
        }

        return $stats;
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function roleStat(string $roleName, string $label, string $icon, string $color, Builder $query): Stat
    {
        $roleId = UserListState::globalRoleId($roleName);

        if ($roleId === null) {
            return $this->stat($label, 0, $icon, $color, null);
        }

        return $this->stat(
            $label,
            UserListState::whereHasRole(clone $query, $roleId)->count(),
            $icon,
            $color,
            ['roles' => ['value' => (string) $roleId]],
        );
    }

    /**
     * @param  array<string, array<string, string>>|null  $filters
     */
    private function stat(string $label, int $count, string $icon, string $color, ?array $filters): Stat
    {
        $stat = Stat::make($label, number_format($count))
            ->icon($icon)
            ->color($count > 0 ? $color : 'gray');

        if ($filters !== null) {
            $stat->url($this->userResource()::getUrl('index') . '?' . http_build_query(['filters' => $filters]));
        }

        return $stat;
    }

    /** @return class-string<UserResource> */
    private function userResource(): string
    {
        /** @var class-string<UserResource> */
        return AdminSurfaceLookup::resource(ResourceEnum::User);
    }
}
