<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\UserAccountStatus;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Listeners\RecordLastSignIn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/**
 * The account facts the Users list shows and filters by: invitation status,
 * whether two-factor sign-in is on, and the last sign-in. Each fact has a
 * query form for tiles and filters and a per-record form for the columns, so
 * a tile count always matches the rows its filter shows.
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
        $team = (string) config('permission.column_names.team_foreign_key', 'team_id');
        $query = Role::query()->where('name', $name);

        if (Schema::hasColumn((new Role)->getTable(), $team)) {
            $query->whereNull($team);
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
        $invitations = self::invitationTable();
        $email = $query->getModel()->qualifyColumn('email');

        if ($status === UserAccountStatus::Invited) {
            return $invitations === null
                ? $query->whereRaw('1 = 0')
                : $query->whereIn($email, DB::table($invitations)->select('email'));
        }

        if ($invitations !== null) {
            $query->whereNotIn($email, DB::table($invitations)->select('email'));
        }

        if (! self::tracksAdminAccess($query->getModel())) {
            return $status === UserAccountStatus::Active ? $query : $query->whereRaw('1 = 0');
        }

        $roles = (string) config('permission.table_names.roles', 'roles');
        $constraint = fn (Builder $role): Builder => $role->whereIn($roles . '.name', self::adminAccessRoleNames());

        return $status === UserAccountStatus::Active
            ? $query->whereHas('roles', $constraint)
            : $query->whereDoesntHave('roles', $constraint);
    }

    /**
     * @param  array<string, true>  $pendingEmails  from pendingInvitationEmails()
     */
    public static function statusFor(Model $user, array $pendingEmails): UserAccountStatus
    {
        if (isset($pendingEmails[mb_strtolower((string) $user->getAttribute('email'))])) {
            return UserAccountStatus::Invited;
        }

        if (! self::tracksAdminAccess($user)) {
            return UserAccountStatus::Active;
        }

        $user->loadMissing('roles');
        $roles = $user->getRelation('roles');
        $names = $roles instanceof Collection ? $roles->pluck('name')->all() : [];

        return array_intersect($names, self::adminAccessRoleNames()) === []
            ? UserAccountStatus::NoAdminAccess
            : UserAccountStatus::Active;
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
        return Schema::connection($user->getConnectionName())->hasColumn($user->getTable(), $column);
    }

    /**
     * An embedded install leaves admin access to the host, so Capell cannot
     * tell from roles who may sign in; every accepted account counts as active.
     */
    private static function tracksAdminAccess(Model $user): bool
    {
        return ! InstallMode::isEmbedded() && method_exists($user, 'roles');
    }

    /** @return list<string> */
    private static function adminAccessRoleNames(): array
    {
        return array_values(array_unique([Utils::getPanelUserRoleName(), self::superAdminRoleName()]));
    }

    private static function invitationTable(): ?string
    {
        $table = InvitationPasswordBroker::table();

        return Schema::hasTable($table) ? $table : null;
    }
}
