<?php

declare(strict_types=1);

namespace Acme\HostPanel\Models\Shop;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Stands for a model of a package, for which the owner of the application wrote a policy. */
final class Voucher extends Model
{
    /** @use HasFactory<Factory<self>> */
    use HasFactory;
}
