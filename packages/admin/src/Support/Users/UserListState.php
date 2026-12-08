<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\UserAccountStatus;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Listeners\RecordLastSignIn;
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

    /**
     * Columns that hold a confirmed two-factor secret, in the order they are
     * checked: Filament's app authentication, then Laravel Fortify.
     */
    public const array TWO_FACTOR_COLUMNS = ['app_authentication_secret', 'two_factor_confirmed_at'];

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

        if (self::columnExists($role->getConnectionName(), $role->getTable(), self::teamColumn())) {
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
    public static function whereHasRole(Builder $query, int|string $roleId): Builder
    {
        $roles = (string) config('permission.table_names.roles', 'roles');

        return $query->whereHas('roles', fn (Builder $role): Builder => $role->where($roles . '.id', $roleId));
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
        $invitations = self::invitationTable();
        $email = $model->qualifyColumn('email');

        if ($status === UserAccountStatus::Invited) {
            return $invitations === null
                ? $query->whereRaw('1 = 0')
                : $query->whereIn($email, DB::table($invitations)->select('email'));
        }

        if ($invitations !== null) {
            // NOT IN never matches a NULL email, so name that case or those accounts drop out.
            $query->where(fn (Builder $users): Builder => $users
                ->whereNull($email)
                ->orWhereNotIn($email, DB::table($invitations)->select('email')));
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
        $table = self::invitationTable();

        if ($table === null) {
            return [];
        }

        $emails = [];

        foreach (DB::table($table)->pluck('email') as $email) {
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

    /** The users column holding the two-factor secret, or null when the host stores none. */
    public static function twoFactorColumn(Model $user): ?string
    {
        foreach (self::TWO_FACTOR_COLUMNS as $column) {
            if (self::hasColumn($user, $column)) {
                return $column;
            }
        }

        return null;
    }

    public static function hasTwoFactor(Model $user): bool
    {
        $column = self::twoFactorColumn($user);

        return $column !== null && ($user->getAttributes()[$column] ?? null) !== null;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereTwoFactor(Builder $query, bool $enabled): Builder
    {
        $column = self::twoFactorColumn($query->getModel());

        if ($column === null) {
            return $enabled ? $query->whereRaw('1 = 0') : $query;
        }

        $column = $query->getModel()->qualifyColumn($column);

        return $enabled ? $query->whereNotNull($column) : $query->whereNull($column);
    }

    public static function tracksLastSignIn(Model $user): bool
    {
        return self::hasColumn($user, self::LAST_SIGNED_IN_COLUMN);
    }

    public static function hasColumn(Model $user, string $column): bool
    {
        return self::columnExists($user->getConnectionName(), $user->getTable(), $column);
    }

    /**
     * Answered once per request: the list and the bulk action ask for every
     * row, and Laravel does not cache schema lookups.
     */
    private static function columnExists(?string $connection, string $table, string $column): bool
    {
        return once(static fn (): bool => Schema::connection($connection)->hasColumn($table, $column));
    }

    /**
     * Account keys holding the panel user or super admin role installation-wide.
     * Read from the role pivot directly, because Spatie's roles relation only
     * shows the selected site's roles when site roles are on, and both of these
     * roles are always held account-wide.
     */
    private static function adminAccessUserIdsQuery(Model $model): ?QueryBuilder
    {
        // An embedded install leaves admin access to the host.
        if (InstallMode::isEmbedded() || ! method_exists($model, 'roles')) {
            return null;
        }

        $pivot = (string) config('permission.table_names.model_has_roles', 'model_has_roles');
        $roles = (string) config('permission.table_names.roles', 'roles');
        $connection = $model->getConnectionName();

        if (! once(static fn (): bool => Schema::connection($connection)->hasTable($pivot))) {
            return null;
        }

        $query = DB::connection($connection)->table($pivot)
            ->join($roles, $roles . '.id', '=', $pivot . '.role_id')
            ->whereIn($pivot . '.model_type', array_values(array_unique([$model::class, $model->getMorphClass()])))
            ->whereIn($roles . '.name', array_values(array_unique([Utils::getPanelUserRoleName(), self::superAdminRoleName()])))
            ->select($pivot . '.model_id');

        if (self::columnExists($connection, $pivot, self::teamColumn())) {
            $query->whereNull($pivot . '.' . self::teamColumn());
        }

        return $query;
    }

    private static function teamColumn(): string
    {
        return (string) config('permission.column_names.team_foreign_key', 'team_id');
    }

    private static function invitationTable(): ?string
    {
        $table = InvitationPasswordBroker::table();

        return once(static fn (): bool => Schema::hasTable($table)) ? $table : null;
    }
}
