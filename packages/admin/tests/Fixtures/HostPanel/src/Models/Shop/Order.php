<?php

declare(strict_types=1);

namespace Acme\HostPanel\Models\Shop;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** One of the host's own models, in a folder of its own. Capell knows nothing about it. */
final class Order extends Model
{
    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    protected $guarded = [];
}
