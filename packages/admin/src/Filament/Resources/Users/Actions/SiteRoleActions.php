<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Users\Actions;

use Capell\Admin\Actions\Users\ChangeUserSiteAccessAction;
use Capell\Admin\Data\Users\PersonSiteRolesData;
use Capell\Admin\Support\Users\PersonSiteRoles;
use Capell\Admin\Support\Users\RoleLabel;
use Capell\Admin\Support\Users\SiteAccessFields;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The buttons beside "What they can do" on a person's own page: change their role on every
 * site at once or on one site, or take them off. Only a super admin sees them, and
 * ChangeUserSiteAccessAction refuses anyone else whatever the request says.
 */
final class SiteRoleActions
{
    public const string CHANGE_ON_ALL = 'changeRoleOnAllSites';

    public const string CHANGE_ON_ONE = 'changeRoleOnSite';

    public const string REMOVE_FROM_ALL = 'removeFromAllSites';

    public const string REMOVE_FROM_ONE = 'removeFromSite';

    public static function changeOnAll(Model $person): Action
    {
        return self::changing(self::CHANGE_ON_ALL, $person)
            ->label(__('capell-admin::site_permissions.person.change_all'))
            ->visible(fn (): bool => self::offersAll($person))
            ->modalHeading((string) __('capell-admin::site_permissions.person.change_all_heading', self::name($person)))
            ->modalDescription(fn (): string => (string) __('capell-admin::site_permissions.person.change_all_description', [
                'now' => self::roles($person)->summary(),
                'sites' => self::siteNames(self::roles($person)->sites),
            ]))
            ->fillForm(fn (): array => ['role_id' => self::sharedRoleId(self::roles($person)->sites)])
            ->schema([self::roleField(fn (): ?int => null)])
            ->action(fn (array $data) => self::apply($person, self::roles($person)->siteIds(), (int) $data['role_id']));
    }

    public static function changeOnOne(Model $person): Action
    {
        return self::changing(self::CHANGE_ON_ONE, $person)
            ->label(__('capell-admin::site_permissions.person.change_one'))
            ->link()
            ->modalHeading(fn (array $arguments): string => (string) __('capell-admin::site_permissions.person.change_one_heading', [
                ...self::name($person),
                'site' => (string) self::site($person, $arguments)?->siteName,
            ]))
            ->modalDescription(fn (array $arguments): string => self::changeOneDescription($person, $arguments))
            ->fillForm(fn (array $arguments): array => ['role_id' => self::sharedRoleId(array_filter([self::site($person, $arguments)]))])
            ->schema(fn (array $arguments): array => [self::roleField(fn (): ?int => self::site($person, $arguments)?->siteId)])
            ->action(fn (array $data, array $arguments) => self::apply($person, self::requestedSite($arguments), (int) $data['role_id']));
    }

    public static function removeFromAll(Model $person): Action
    {
        return self::removing(self::REMOVE_FROM_ALL, $person)
            ->label(__('capell-admin::site_permissions.person.remove_all'))
            ->visible(fn (): bool => self::offersAll($person))
            ->modalHeading((string) __('capell-admin::site_permissions.person.remove_all_heading', self::name($person)))
            ->modalDescription(fn (): string => (string) __('capell-admin::site_permissions.person.remove_all_description', [
                ...self::name($person),
                'sites' => self::siteNames(self::roles($person)->sites),
            ]))
            ->action(fn () => self::apply($person, self::roles($person)->siteIds(), null));
    }

    public static function removeFromOne(Model $person): Action
    {
        return self::removing(self::REMOVE_FROM_ONE, $person)
            ->label(__('capell-admin::site_permissions.person.remove_one'))
            ->link()
            ->modalHeading(fn (array $arguments): string => (string) __('capell-admin::site_permissions.person.remove_one_heading', [
                ...self::name($person),
                'site' => (string) self::site($person, $arguments)?->siteName,
            ]))
            ->modalDescription(fn (array $arguments): string => (string) __('capell-admin::site_permissions.person.remove_one_description', [
                ...self::name($person),
                'site' => (string) self::site($person, $arguments)?->siteName,
            ]))
            ->action(fn (array $arguments) => self::apply($person, self::requestedSite($arguments), null));
    }

    private static function changing(string $name, Model $person): Action
    {
        return self::base($name, $person)
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->modalSubmitActionLabel(__('capell-admin::site_permissions.person.change_submit'));
    }

    private static function removing(string $name, Model $person): Action
    {
        return self::base($name, $person)
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->requiresConfirmation()
            ->modalSubmitActionLabel(__('capell-admin::site_permissions.person.remove_submit'));
    }

    private static function base(string $name, Model $person): Action
    {
        return Action::make($name)
            ->visible(fn (): bool => ChangeUserSiteAccessAction::allows(auth()->user(), $person));
    }

    /** @param  Closure(): ?int  $siteId  The one site the role is for, which may have roles of its own. */
    private static function roleField(Closure $siteId): Radio
    {
        $roles = fn (): array => SiteAccessFields::roles($siteId())->all();

        return Radio::make('role_id')
            ->label(__('capell-admin::site_permissions.person.role'))
            ->options(fn (): array => array_column(array_map(static fn (Role $role): array => ['id' => (int) $role->getKey(), 'label' => RoleLabel::label($role->name)], $roles()), 'label', 'id'))
            ->descriptions(fn (): array => array_filter(array_column(array_map(static fn (Role $role): array => ['id' => (int) $role->getKey(), 'label' => RoleLabel::description($role->name)], $roles()), 'label', 'id')))
            ->in(fn (): array => array_map(static fn (Role $role): int => (int) $role->getKey(), $roles()))
            ->required();
    }

    /** @param  list<int>  $siteIds */
    private static function apply(Model $person, array $siteIds, ?int $roleId): void
    {
        $actor = auth()->user();

        abort_unless($actor instanceof User && $person instanceof User, 403);

        try {
            ChangeUserSiteAccessAction::run($actor, $person, $siteIds, $roleId);
        } catch (AuthorizationException|ValidationException $exception) {
            Notification::make()
                ->danger()
                ->title((string) __('capell-admin::site_permissions.access_refused'))
                ->body($exception instanceof ValidationException ? Arr::join(Arr::flatten($exception->errors()), ' ') : (string) __('capell-admin::site_permissions.person.super_admin_only'))
                ->send();

            return;
        }

        Notification::make()
            ->success()
            ->title((string) __('capell-admin::site_permissions.person.changed'))
            ->body((string) __('capell-admin::site_permissions.person.changed_body', [...self::name($person), 'now' => self::roles($person)->summary()]))
            ->send();
    }

    /** @param  array<string, mixed>  $arguments */
    private static function changeOneDescription(Model $person, array $arguments): string
    {
        $site = self::site($person, $arguments);
        $description = (string) __('capell-admin::site_permissions.person.change_one_description', [
            'roles' => (string) $site?->rolesInWords(),
            'site' => (string) $site?->siteName,
        ]);

        return resolve(PermissionRegistrar::class)->teams || count(self::roles($person)->sites) < 2
            ? $description
            : $description . ' ' . __('capell-admin::site_permissions.person.change_one_adds_up');
    }

    private static function offersAll(Model $person): bool
    {
        return ChangeUserSiteAccessAction::allows(auth()->user(), $person) && count(self::roles($person)->sites) > 1;
    }

    private static function roles(Model $person): PersonSiteRoles
    {
        return PersonSiteRoles::seenBy(auth()->user(), $person);
    }

    /** @param  array<string, mixed>  $arguments */
    private static function site(Model $person, array $arguments): ?PersonSiteRolesData
    {
        return self::roles($person)->onSite((int) ($arguments['site'] ?? 0));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return list<int>
     */
    private static function requestedSite(array $arguments): array
    {
        return [(int) ($arguments['site'] ?? 0)];
    }

    /**
     * The one role held on every one of these sites, chosen already when the box opens.
     *
     * @param  array<PersonSiteRolesData>  $sites
     */
    private static function sharedRoleId(array $sites): ?int
    {
        $held = array_unique(array_merge(...array_map(static fn (PersonSiteRolesData $site): array => $site->roleIds, array_values($sites))));

        return count($held) === 1 ? Arr::first($held) : null;
    }

    /** @param  list<PersonSiteRolesData>  $sites */
    private static function siteNames(array $sites): string
    {
        return Arr::join(array_map(static fn (PersonSiteRolesData $site): string => $site->siteName, $sites), ', ', (string) __('capell-admin::site_permissions.and'));
    }

    /** @return array{name: string} */
    private static function name(Model $person): array
    {
        return ['name' => (string) $person->getAttribute('name')];
    }
}
