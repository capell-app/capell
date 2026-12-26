<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use Capell\Admin\Enums\ResourceEnum;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Permission\Models\Role;

/**
 * Roles whose holders do their work in the admin: those that may open the Pages list. Every default role does.
 * An application can keep other roles beside them, such as one for reading private pages, that open nothing there.
 */
final class RolesThatOpenAdmin
{
    /** @return list<int> */
    public static function ids(): array
    {
        return array_values(Role::query()
            ->whereHas('permissions', static fn (Builder $query): Builder => $query->where('name', ResourceEnum::Page->permission('view_any')))
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all());
    }
}
