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
use Livewire\Attributes\Locked;
use Override;

/**
 * Shown inside the admin, with its sidebar and search, when a signed-in person opens
 * a screen their role does not include, a record that no longer exists or a screen that broke. It is never
 * routed or listed: RenderAdminProblemPage mounts it in place of the stock error page.
 */
final class AdminProblemPage extends FilamentPage
{
    public const string STATUS_ATTRIBUTE = 'capell.admin.problem_status';

    /** Set on the request by the guided setup page, when it is closed because it is done and not because of anybody's role. */
    public const string SETUP_DONE_ATTRIBUTE = 'capell.admin.setup_done';

    public int $status = 404;

    #[Locked]
    public bool $isSetupDone = false;

    protected string $view = 'capell-admin::filament.pages.admin-problem';

    protected static bool $shouldRegisterNavigation = false;

    #[Override]
    public static function canAccess(): bool
    {
        return Filament::auth()->check();
    }

    public function mount(): void
    {
        $status = request()->attributes->get(self::STATUS_ATTRIBUTE);
        $this->status = in_array($status, [403, 500], true) ? $status : 404;

        $this->isSetupDone = $this->status === 403 && request()->attributes->get(self::SETUP_DONE_ATTRIBUTE) === true;
    }

    #[Override]
    public function getTitle(): string
    {
        if ($this->isSetupDone) {
            return __('capell-admin::problem.setup_done_title');
        }

        return match ($this->status) {
            403 => __('capell-admin::problem.denied_title'),
            500 => __('capell-admin::problem.broken_title'),
            default => __('capell-admin::problem.missing_title'),
        };
    }

    public function getMessage(): string
    {
        if ($this->status === 500) {
            // The time is what the person who reads the log looks for.
            return __('capell-admin::problem.broken_message', ['time' => now()->format('H:i')]);
        }

        if ($this->status !== 403) {
            return __('capell-admin::problem.missing_message');
        }

        if ($this->isSetupDone) {
            return __('capell-admin::problem.setup_done_message');
        }

        $role = $this->roleLabel();

        return $role === null
            ? __('capell-admin::problem.denied_message_no_role')
            : __('capell-admin::problem.denied_message', ['role' => $role]);
    }

    public function getWhoToAsk(): ?string
    {
        if ($this->status !== 403 || $this->isSetupDone) {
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
