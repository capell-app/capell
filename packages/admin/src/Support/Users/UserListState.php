<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\UserAccountStatus;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Listeners\RecordLastSignIn;
use Capell\Core\Models\Site;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/**
 * The account facts the Users list shows and filters by: invitation status,
 * admin access, whether two-factor sign-in is on, and the last sign-in. Each
 * fact has a query form for tiles and filters and a per-record form for the
 * columns, so a tile count always matches the rows its filter shows.
 */
final class UserListState
{
    public const string LAST_SIGNED_IN_COLUMN = RecordLastSignIn::COLUMN;

    /** Someone whose last recorded sign-in is older than this counts as inactive. */
    public const int INACTIVE_AFTER_DAYS = 90;

    /**
     * Columns that record two-factor sign-in: Filament's app authentication
     * secret and Laravel Fortify's confirmation time. Either one filled counts.
     */
    public const array TWO_FACTOR_COLUMNS = ['app_authentication_secret', 'two_factor_confirmed_at'];

    /** Filament's emailed-code two-factor: a true/false flag, not a filled-in secret. */
    public const string EMAIL_TWO_FACTOR_COLUMN = 'has_email_authentication';

    public static function superAdminRoleName(): string
    {
        return (string) config('capell.roles.super_admin', config('filament-shield.super_admin.name', 'super_admin'));
    }

    public static function editorRoleName(): string
    {
        return (string) config('capell.roles.editor', 'editor');
    }

    /** The installation-wide role with this name, used by the role filter. */
    public static function globalRoleId(string $name): int|string|null
    {
        $role = new Role;
        $query = Role::query()->where('name', $name);

        if (self::tableHasColumn($role->getConnectionName(), $role->getTable(), self::teamColumn())) {
            $query->whereNull(self::teamColumn());
        }

        $id = $query->value('id');

        return is_int($id) || is_string($id) ? $id : null;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereStatus(Builder $query, UserAccountStatus $status): Builder
    {
        $model = $query->getModel();
        $email = $model->qualifyColumn('email');
        // Invitation addresses are compared lowercased on both sides, like the status column. The users
        // query has no joins, so the bare column is the user's own email.
        $lowerEmail = DB::raw('lower(email)');

        if ($status === UserAccountStatus::Invited) {
            $invitations = InvitationPasswordBroker::pendingEmailsQuery();

            return $invitations instanceof QueryBuilder
                ? $query->whereIn($lowerEmail, $invitations)
                : $query->whereRaw('1 = 0');
        }

        $invitations = InvitationPasswordBroker::pendingEmailsQuery();

        if ($invitations instanceof QueryBuilder) {
            // NOT IN never matches a NULL email, so name that case or those accounts drop out.
            $query->where(fn (Builder $users): Builder => $users
                ->whereNull($email)
                ->orWhereNotIn($lowerEmail, $invitations));
        }

        $adminAccess = self::adminAccessUserIdsQuery($model);

        if (! $adminAccess instanceof QueryBuilder) {
            return $status === UserAccountStatus::Active ? $query : $query->whereRaw('1 = 0');
        }

        return $status === UserAccountStatus::Active
            ? $query->whereIn($model->getQualifiedKeyName(), $adminAccess)
            : $query->whereNotIn($model->getQualifiedKeyName(), $adminAccess);
    }

    /**
     * @param  array<string, true>  $pendingEmails  from pendingInvitationEmails()
     * @param  array<string, true>|null  $adminAccessIds  from adminAccessUserIds(); null when admin access is not tracked
     */
    public static function statusFor(Model $user, array $pendingEmails, ?array $adminAccessIds): UserAccountStatus
    {
        if (isset($pendingEmails[mb_strtolower((string) $user->getAttribute('email'))])) {
            return UserAccountStatus::Invited;
        }

        if ($adminAccessIds === null) {
            return UserAccountStatus::Active;
        }

        return isset($adminAccessIds[(string) $user->getKey()])
            ? UserAccountStatus::Active
            : UserAccountStatus::NoAdminAccess;
    }

    /**
     * Every address holding an unaccepted invitation, read once per list render.
     *
     * @return array<string, true>
     */
    public static function pendingInvitationEmails(): array
    {
        $invitations = InvitationPasswordBroker::pendingEmailsQuery();

        if (! $invitations instanceof QueryBuilder) {
            return [];
        }

        $emails = [];

        foreach ($invitations->pluck('email') as $email) {
            if (is_string($email)) {
                $emails[mb_strtolower($email)] = true;
            }
        }

        return $emails;
    }

    /**
     * Keys of every account holding an installation-wide role that opens the
     * admin, read once per list render or bulk action. Null when Capell cannot
     * tell admin access from roles.
     *
     * @return array<string, true>|null
     */
    public static function adminAccessUserIds(Model $model): ?array
    {
        $query = self::adminAccessUserIdsQuery($model);

        if (! $query instanceof QueryBuilder) {
            return null;
        }

        $ids = [];

        foreach ($query->pluck('model_id') as $id) {
            if (is_int($id) || is_string($id)) {
                $ids[(string) $id] = true;
            }
        }

        return $ids;
    }

    /**
     * Keys of the people who hold a role but can open no site: no role on a site that still
     * exists, and not a super admin, who has every site. Read once per list render.
     *
     * @return array<string, true>
     */
    public static function noSiteUserIds(Model $model): array
    {
        $ids = [];

        foreach (self::noSiteUserIdsQuery($model)?->pluck('model_id') ?? [] as $id) {
            if (is_int($id) || is_string($id)) {
                $ids[(string) $id] = true;
            }
        }

        return $ids;
    }

    /**
     * People who hold a role that works in the admin but have no site, or have a site but no sign-in role.
     * An application can let people in by a rule of its own, which no query can ask: see PeopleWhoCannotWork.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereCannotWork(Builder $query): Builder
    {
        $adminAccess = self::adminAccessUserIdsQuery($query->getModel());

        return self::whereHoldsWorkingRole($query)->where(static fn (Builder $people): Builder => self::whereNoSite($people)
            ->when($adminAccess instanceof QueryBuilder, static fn (Builder $either): Builder => $either->orWhereNotIn($either->getModel()->getQualifiedKeyName(), $adminAccess)));
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereNoSite(Builder $query): Builder
    {
        $noSite = self::noSiteUserIdsQuery($query->getModel());

        return $noSite instanceof QueryBuilder
            ? $query->whereIn($query->getModel()->getQualifiedKeyName(), $noSite)
            : $query->whereRaw('1 = 0');
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereHoldsWorkingRole(Builder $query): Builder
    {
        $model = $query->getModel();

        return $query->whereIn($model->getQualifiedKeyName(), self::assignmentsOf($model)->whereIn('role_id', RolesThatOpenAdmin::ids()));
    }

    /** The same answer as noSiteUserIds() for one person, for the top of their own page. */
    public static function cannotOpenAnySite(Model $user): bool
    {
        return self::noSiteUserIdsQuery($user)?->where('model_id', $user->getKey())->exists() ?? false;
    }

    /**
     * The users columns that record two-factor sign-in, empty when the host stores none.
     *
     * @return list<string>
     */
    public static function twoFactorColumns(Model $user): array
    {
        return array_values(array_filter([...self::TWO_FACTOR_COLUMNS, self::EMAIL_TWO_FACTOR_COLUMN], static fn (string $column): bool => self::hasColumn($user, $column)));
    }

    public static function tracksTwoFactor(Model $user): bool
    {
        return self::twoFactorColumns($user) !== [];
    }

    /** On when a two-factor secret is filled or emailed codes are switched on. */
    public static function hasTwoFactor(Model $user): bool
    {
        $attributes = $user->getAttributes();

        return array_any(self::twoFactorColumns($user), fn (string $column): bool => $column === self::EMAIL_TWO_FACTOR_COLUMN
            ? (bool) ($attributes[$column] ?? false)
            : ($attributes[$column] ?? null) !== null);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereTwoFactor(Builder $query, bool $enabled): Builder
    {
        $model = $query->getModel();
        $tracked = self::twoFactorColumns($model);

        if ($tracked === []) {
            return $enabled ? $query->whereRaw('1 = 0') : $query;
        }

        $secrets = array_map($model->qualifyColumn(...), array_values(array_diff($tracked, [self::EMAIL_TWO_FACTOR_COLUMN])));
        $emailFlag = in_array(self::EMAIL_TWO_FACTOR_COLUMN, $tracked, true) ? $model->qualifyColumn(self::EMAIL_TWO_FACTOR_COLUMN) : null;

        if (! $enabled) {
            if ($secrets !== []) {
                $query->whereNull($secrets);
            }

            return $emailFlag === null
                ? $query
                : $query->where(fn (Builder $users): Builder => $users->whereNull($emailFlag)->orWhere($emailFlag, false));
        }

        return $query->where(function (Builder $users) use ($secrets, $emailFlag): void {
            foreach ($secrets as $column) {
                $users->orWhereNotNull($column);
            }

            if ($emailFlag !== null) {
                $users->orWhere($emailFlag, true);
            }
        });
    }

    public static function tracksLastSignIn(Model $user): bool
    {
        return self::hasColumn($user, self::LAST_SIGNED_IN_COLUMN);
    }

    /**
     * People whose last recorded sign-in is more than INACTIVE_AFTER_DAYS ago.
     * Nobody without a recorded sign-in counts: the column is empty for
     * accounts until their first sign-in after it was added.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereInactive(Builder $query): Builder
    {
        return $query->where(
            $query->getModel()->qualifyColumn(self::LAST_SIGNED_IN_COLUMN),
            '<',
            now()->subDays(self::INACTIVE_AFTER_DAYS),
        );
    }

    public static function hasColumn(Model $user, string $column): bool
    {
        return self::tableHasColumn($user->getConnectionName(), $user->getTable(), $column);
    }

    /**
     * Answered once per request: the list and the bulk action ask for every
     * row, and Laravel does not cache schema lookups.
     */
    public static function tableHasColumn(?string $connection, string $table, string $column): bool
    {
        return once(static fn (): bool => Schema::connection($connection)->hasColumn($table, $column));
    }

    /** Account keys holding the panel user or super admin role account-wide. */
    private static function adminAccessUserIdsQuery(Model $model): ?QueryBuilder
    {
        // An embedded install leaves admin access to the host.
        if (InstallMode::isEmbedded() || ! method_exists($model, 'roles')) {
            return null;
        }

        return AccountWideRoles::holdersQuery($model, array_values(array_unique([Utils::getPanelUserRoleName(), self::superAdminRoleName()])));
    }

    /** Mirrors SiteAccess: a role opens a site only when it is held on that site, or is super admin. */
    private static function noSiteUserIdsQuery(Model $model): ?QueryBuilder
    {
        // An embedded install keeps its own role assignments, which name a site or the whole install.
        if (InstallMode::isEmbedded() || ! method_exists($model, 'roles')) {
            return null;
        }

        $pivot = (string) config('permission.table_names.model_has_roles', 'model_has_roles');
        $superAdmins = AccountWideRoles::holdersQuery($model, [self::superAdminRoleName()]);

        if (! $superAdmins instanceof QueryBuilder || ! self::tableHasColumn($model->getConnectionName(), $pivot, self::teamColumn())) {
            return null;
        }

        $assignments = static fn (): QueryBuilder => self::assignmentsOf($model);

        return $assignments()
            ->distinct()
            // The sign-in role says nothing about what someone does, so it does not count as a role here.
            ->whereNotIn('role_id', Role::query()->whereIn('name', HiddenRoles::names())->select('id'))
            ->whereNotIn('model_id', $superAdmins)
            ->whereNotIn('model_id', $assignments()->whereIn(self::teamColumn(), Site::query()->select('id')));
    }

    /** Roles held by accounts of this model, stored under its short or its full name, as `model_id`. */
    private static function assignmentsOf(Model $model): QueryBuilder
    {
        return DB::connection($model->getConnectionName())->table((string) config('permission.table_names.model_has_roles', 'model_has_roles'))
            ->whereIn('model_type', array_values(array_unique([$model::class, $model->getMorphClass()])))
            ->select('model_id');
    }

    private static function teamColumn(): string
    {
        return (string) config('permission.column_names.team_foreign_key', 'team_id');
    }
}
