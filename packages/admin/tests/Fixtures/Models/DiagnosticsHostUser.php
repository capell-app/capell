<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

/** The User model of a new Laravel application: it does not implement FilamentUser. */
final class DiagnosticsHostUser extends Authenticatable
{
    protected $table = 'users';

    protected $guarded = [];
}
