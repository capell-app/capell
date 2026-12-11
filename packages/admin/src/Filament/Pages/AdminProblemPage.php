<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages;

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Support\Users\RoleLabel;
use Capell\Admin\Support\Users\SiteUserVisibility;
use Capell\Core\Contracts\Permissions\UserAccess;
use Filament\Facades\Filament;
use Filament\Pages\Page as FilamentPage;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * Shown inside the admin, with its sidebar and search, when a signed-in person opens
 * a screen their role does not include or a record that no longer exists. It is never
 * routed or listed: RenderAdminProblemPage mounts it in place of the stock error page.
 */
final class AdminProblemPage extends FilamentPage
{
    public const string STATUS_ATTRIBUTE = 'capell.admin.problem_status';

    public int $status = 404;

    protected string $view = 'capell-admin::filament.pages.admin-problem';

    protected static bool $shouldRegisterNavigation = false;

    #[Override]
    public static function canAccess(): bool
    {
        return Filament::auth()->check();
    }

    public function mount(): void
    {
        $this->status = request()->attributes->get(self::STATUS_ATTRIBUTE) === 403 ? 403 : 404;
    }

    #[Override]
    public function getTitle(): string
    {
        return $this->status === 403
            ? __('capell-admin::problem.denied_title')
            : __('capell-admin::problem.missing_title');
    }

    public function getMessage(): string
    {
        if ($this->status !== 403) {
            return __('capell-admin::problem.missing_message');
        }

        $role = $this->roleLabel();

        return $role === null
            ? __('capell-admin::problem.denied_message_no_role')
            : __('capell-admin::problem.denied_message', ['role' => $role]);
    }

    public function getWhoToAsk(): ?string
    {
        if ($this->status !== 403) {
            return null;
        }

        $names = $this->administratorNames();

        return match (count($names)) {
            0 => __('capell-admin::problem.ask_an_administrator'),
            1 => __('capell-admin::problem.ask_one', ['name' => $names[0]]),
            default => __('capell-admin::problem.ask_two', ['first' => $names[0], 'second' => $names[1]]),
        };
    }

    public function getHomeUrl(): string
    {
        return Filament::getCurrentOrDefaultPanel()?->getUrl() ?? url('/');
    }

    private function roleLabel(): ?string
    {
        $user = Filament::auth()->user();

        if (! $user instanceof Authenticatable) {
            return null;
        }

        // The panel-user role only lets someone in; it says nothing about what they do.
        $roleName = collect(resolve(UserAccess::class)->roleNames($user))
            ->first(static fn (string $name): bool => $name !== Utils::getPanelUserRoleName());

        return is_string($roleName) && $roleName !== '' ? RoleLabel::label($roleName) : null;
    }

    /**
     * Up to two people who run this admin and can change what a role includes.
     *
     * @return list<string>
     */
    private function administratorNames(): array
    {
        $user = Filament::auth()->user();

        if (! $user instanceof Model || ! method_exists($user, 'roles')) {
            return [];
        }

        $roles = array_values(array_filter(
            [
                config('capell.roles.super_admin', config('filament-shield.super_admin.name', 'super_admin')),
                config('capell.roles.administrator', 'administrator'),
            ],
            static fn (mixed $role): bool => is_string($role) && $role !== '',
        ));

        $query = $user->newQuery();

        // With sites kept apart by permission teams, name only people this person could already
        // see in the Users list. Without teams there is no site boundary, and that rule would
        // hide every administrator from an editor.
        if (config('permission.teams') === true) {
            $query = SiteUserVisibility::scope($query, $user instanceof Authenticatable ? $user : null);
        }

        /** @var list<string> $names */
        $names = $query
            ->whereKeyNot($user->getKey())
            ->whereHas('roles', static fn (Builder $query): Builder => $query->whereIn('name', $roles))
            ->orderBy('name')
            ->limit(2)
            ->pluck('name')
            ->filter(static fn (mixed $name): bool => is_string($name) && trim($name) !== '')
            ->values()
            ->all();

        return $names;
    }
}
