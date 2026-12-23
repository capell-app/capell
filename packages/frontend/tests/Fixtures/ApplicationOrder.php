<?php

declare(strict_types=1);

namespace Capell\Frontend\Tests\Fixtures;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A record of the application itself, which no page shows.
 *
 * @property int $id
 * @property string $words
 */
final class ApplicationOrder extends Model
{
    use HasFactory;
    use SoftDeletes;

    public const string TABLE = 'fixture_application_orders';

    protected $table = self::TABLE;

    protected $guarded = [];

    public static function createTable(): void
    {
        Schema::create(self::TABLE, static function (Blueprint $table): void {
            $table->id();
            $table->string('words');
            $table->timestamps();
            $table->softDeletes();
        });
    }
}
