<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Users\Actions;

use Capell\Admin\Actions\Users\ChangeUserSiteAccessAction;
use Capell\Admin\Data\Users\PersonSiteRolesData;
use Capell\Admin\Support\Users\HiddenRoles;
use Capell\Admin\Support\Users\PersonSiteRoles;
use Capell\Admin\Support\Users\RoleLabel;
use Capell\Admin\Support\Users\SiteAccessFields;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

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
            ->visible(fn (): bool => self::offersChangeOnAll($person))
            ->modalHeading((string) __('capell-admin::site_permissions.person.change_all_heading', self::name($person)))
            ->modalDescription(fn (): string => (string) __('capell-admin::site_permissions.person.change_all_description', [
                'now' => self::roles($person)->summary(),
                'sites' => self::siteNames(self::roles($person)->sites),
            ]))
            ->fillForm(fn (): array => ['role_id' => self::sharedRoleId(self::roles($person)->sites), 'confirmed' => self::roles($person)->fingerprint()])
            ->schema([Hidden::make('confirmed'), self::takesAwayNotice($person), self::letsInNotice($person), self::roleField(fn (): ?int => null)])
            ->action(fn (array $data) => self::applyToAll($person, (int) $data['role_id'], (string) $data['confirmed']));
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
            ->modalDescription(fn (array $arguments): string => implode(' ', array_filter([
                (string) __('capell-admin::site_permissions.person.change_one_description', [
                    'roles' => (string) self::site($person, $arguments)?->rolesInWords(),
                    'site' => (string) self::site($person, $arguments)?->siteName,
                ]),
                self::otherSitesStay($person),
            ])))
            ->fillForm(fn (array $arguments): array => ['role_id' => self::sharedRoleId(array_filter([self::site($person, $arguments)]))])
            ->schema(fn (array $arguments): array => [
                self::warning(fn (): ?string => self::roles($person)->stillCountsNotice((int) ($arguments['site'] ?? 0))),
                self::letsInNotice($person),
                self::roleField(fn (): ?int => self::site($person, $arguments)?->siteId),
            ])
            ->action(fn (array $data, array $arguments) => self::apply($person, self::requestedSite($arguments), (int) $data['role_id']));
    }

    public static function removeFromAll(Model $person): Action
    {
        return self::removing(self::REMOVE_FROM_ALL, $person)
            ->label(__('capell-admin::site_permissions.person.remove_all'))
            ->visible(fn (): bool => self::offersRemoveFromAll($person))
            ->modalHeading((string) __('capell-admin::site_permissions.person.remove_all_heading', self::name($person)))
            ->modalDescription(fn (): string => self::removeAllDescription($person))
            ->fillForm(fn (): array => ['confirmed' => self::roles($person)->fingerprint()])
            ->schema([Hidden::make('confirmed'), self::takesAwayNotice($person)])
            ->action(fn (array $data) => self::applyToAll($person, null, (string) $data['confirmed']));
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
            ->modalDescription(fn (array $arguments): string => self::removeOneDescription($person, $arguments))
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
            ->required();
    }

    /** What else a change to all sites takes away or leaves, named before anyone confirms it. */
    private static function takesAwayNotice(Model $person): Callout
    {
        return self::warning(function () use ($person): string {
            $roles = self::roles($person);
            $elsewhere = $roles->elsewhere;
            $goes = $roles->applicationRolesTakenAway();
            $kept = $roles->applicationRolesKept();

            return implode(' ', array_filter([
                $elsewhere->accountWide === [] ? null : (string) __('capell-admin::site_permissions.person.takes_away_account_wide', ['roles' => RoleLabel::sentence(array_values($elsewhere->accountWide))]),
                $elsewhere->onGoneSites === [] ? null : (string) __('capell-admin::site_permissions.person.takes_away_gone_sites'),
                $goes === [] ? null : (string) __('capell-admin::site_permissions.person.takes_away_other_roles', ['roles' => RoleLabel::sentence(array_values($goes))]),
                $kept === [] ? null : (string) __('capell-admin::site_permissions.person.keeps_other_roles', ['roles' => RoleLabel::sentence(array_values($kept))]),
            ]));
        });
    }

    /** A role that works in the admin lets its holder sign in, so the box says when that is new. */
    private static function letsInNotice(Model $person): Callout
    {
        return self::warning(fn (): ?string => self::roles($person)->superAdmin || HiddenRoles::letIn($person)
            ? null
            : (string) __('capell-admin::site_permissions.person.lets_in'));
    }

    /** @param  Closure(): ?string  $text */
    private static function warning(Closure $text): Callout
    {
        return Callout::make()
            ->description($text)
            ->warning()
            ->visible(fn (): bool => filled($text()));
    }

    private static function removeAllDescription(Model $person): string
    {
        $sites = self::roles($person)->sites;

        return implode(' ', array_filter([
            $sites === [] ? null : (string) __('capell-admin::site_permissions.person.remove_all_description', [...self::name($person), 'sites' => self::siteNames($sites)]),
            HiddenRoles::letIn($person) ? (string) __('capell-admin::site_permissions.person.can_still_sign_in') : null,
            (string) __('capell-admin::site_permissions.person.nothing_deleted'),
        ]));
    }

    /** @param  array<string, mixed>  $arguments */
    private static function removeOneDescription(Model $person, array $arguments): string
    {
        $others = self::otherSitesStay($person);
        $signsIn = $others !== null
            ? 'capell-admin::site_permissions.person.can_still_sign_in_for_others'
            : 'capell-admin::site_permissions.person.can_still_sign_in';

        return implode(' ', array_filter([
            (string) __('capell-admin::site_permissions.person.remove_one_description', [...self::name($person), 'site' => (string) self::site($person, $arguments)?->siteName]),
            $others,
            (string) __('capell-admin::site_permissions.person.nothing_deleted'),
            HiddenRoles::letIn($person) ? (string) __($signsIn) : null,
        ]));
    }

    /** Said only of somebody who works on more than this one site. */
    private static function otherSitesStay(Model $person): ?string
    {
        return count(self::roles($person)->sites) > 1 ? (string) __('capell-admin::site_permissions.person.other_sites_stay') : null;
    }

    private static function applyToAll(Model $person, ?int $roleId, string $confirmed): void
    {
        self::attempt($person, fn (User $actor, User $user) => resolve(ChangeUserSiteAccessAction::class)->onAllSites($actor, $user, $roleId, $confirmed));
    }

    /** @param  list<int>  $siteIds */
    private static function apply(Model $person, array $siteIds, ?int $roleId): void
    {
        self::attempt($person, fn (User $actor, User $user) => ChangeUserSiteAccessAction::run($actor, $user, $siteIds, $roleId));
    }

    /** @param  Closure(User, User): mixed  $change */
    private static function attempt(Model $person, Closure $change): void
    {
        $actor = auth()->user();

        abort_unless($actor instanceof User && $person instanceof User, 403);

        try {
            $change($actor, $person);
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

    /** With one site and nothing held elsewhere, the buttons beside that site do the same. */
    private static function offersChangeOnAll(Model $person): bool
    {
        $roles = self::roles($person);

        return ChangeUserSiteAccessAction::allows(auth()->user(), $person)
            && $roles->sites !== []
            && (count($roles->sites) > 1 || ! $roles->elsewhere->none());
    }

    private static function offersRemoveFromAll(Model $person): bool
    {
        if (self::offersChangeOnAll($person)) {
            return true;
        }

        $roles = self::roles($person);

        return ChangeUserSiteAccessAction::allows(auth()->user(), $person) && ! $roles->superAdmin && $roles->elsewhere->onGoneSites !== [];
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
