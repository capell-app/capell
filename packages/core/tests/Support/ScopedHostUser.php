<?php

declare(strict_types=1);

namespace Capell\Core\Tests\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

/** A host whose User model has a query scope of its own by one of these names, and answers another itself. */
final class ScopedHostUser extends Authenticatable
{
    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    protected $table = 'users';

    protected $guarded = [];

    public function checkPermissionTo(string $permission): string
    {
        return 'the host answered ' . $permission;
    }

    /** @param  Builder<self>  $query */
    protected function scopeHasRole(Builder $query, string $role): void
    {
        $query->where('name', $role);
    }
}
