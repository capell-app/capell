<?php

declare(strict_types=1);

namespace Capell\Core\Tests\Feature\Commands\Fixtures;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User;

/** A User model the install does not recognise, so it cannot add what the admin needs. */
class ApplicationUserWithOwnCode extends User implements MustVerifyEmail
{
    use HasFactory;

    protected $table = 'users';
}
