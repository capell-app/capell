<?php

declare(strict_types=1);

namespace Acme\HostPanel\Models\Shop;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** A model the host keeps in a folder, with its policy in the folder of the same name. */
final class Product extends Model
{
    /** @use HasFactory<Factory<self>> */
    use HasFactory;
}
