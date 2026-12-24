<?php

declare(strict_types=1);

namespace Capell\Admin\Policies;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Core\Contracts\Permissions\UserAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;

/** Permissions for site-neutral resources use the same subjects and affixes as Shield. */
abstract class GlobalResourcePolicy
{
    use ResolvesShieldPermission;

    protected const string SUBJECT = '';

    public function viewAny(User $user): bool
    {
        if ($this->holds($user, 'view_any')) {
            return true;
        }

        return $this->holds($user, 'view');
    }

    public function view(User $user, Model $record): bool
    {
        return $this->holds($user, 'view');
    }

    public function create(User $user): bool
    {
        return $this->holds($user, 'create');
    }

    public function update(User $user, Model $record): bool
    {
        return $this->holds($user, 'update');
    }

    public function delete(User $user, Model $record): bool
    {
        return $this->holds($user, 'delete');
    }

    public function deleteAny(User $user): bool
    {
        return $this->holds($user, 'delete_any');
    }

    public function restore(User $user, Model $record): bool
    {
        return $this->holds($user, 'restore');
    }

    public function restoreAny(User $user): bool
    {
        return $this->holds($user, 'restore_any');
    }

    public function forceDelete(User $user, Model $record): bool
    {
        return $this->holds($user, 'force_delete');
    }

    public function forceDeleteAny(User $user): bool
    {
        return $this->holds($user, 'force_delete_any');
    }

    public function replicate(User $user, Model $record): bool
    {
        return $this->holds($user, 'replicate');
    }

    public function reorder(User $user): bool
    {
        return $this->holds($user, 'reorder');
    }

    protected function holds(User $user, string $affix): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission($affix, static::SUBJECT));
    }
}
