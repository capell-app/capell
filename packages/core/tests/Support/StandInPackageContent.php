<?php

declare(strict_types=1);

namespace Capell\Core\Tests\Support;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** The content of a package Core knows nothing about, on a connection of its own. */
final class StandInPackageContent extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $connection = 'stand_in';

    protected $table = 'noticeboards';

    protected $guarded = [];

    protected $casts = ['tiles' => 'array'];
}
