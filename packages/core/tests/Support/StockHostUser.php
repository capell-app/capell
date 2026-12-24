<?php

declare(strict_types=1);

namespace Capell\Core\Tests\Support;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

/** The User model of a new Laravel application, with none of Capell's or Spatie's traits. */
final class StockHostUser extends Authenticatable
{
    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    protected $table = 'users';

    protected $guarded = [];
}
