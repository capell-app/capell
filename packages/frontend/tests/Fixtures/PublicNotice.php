<?php

declare(strict_types=1);

namespace Capell\Frontend\Tests\Fixtures;

use Capell\Core\Models\Concerns\HasPublishDates;
use Capell\Core\Models\Contracts\Publishable;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Override;

/**
 * A record of a package Core knows nothing about: it has publish dates, and
 * registers no model, cache dependency, morph alias or observer.
 *
 * @property int $id
 * @property int|null $site_id
 * @property int|null $language_id
 * @property int $workspace_id
 * @property string $words
 * @property CarbonImmutable|null $visible_from
 * @property CarbonImmutable|null $visible_until
 */
final class PublicNotice extends Model implements Publishable
{
    use HasFactory;
    use HasPublishDates;
    use SoftDeletes;

    public const string TABLE = 'fixture_public_notices';

    protected $table = self::TABLE;

    protected $guarded = [];

    public static function createTable(): void
    {
        Schema::create(self::TABLE, static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id')->nullable();
            $table->unsignedBigInteger('language_id')->nullable();
            $table->unsignedBigInteger('workspace_id')->default(0);
            $table->string('words');
            $table->timestamp('visible_from')->nullable();
            $table->timestamp('visible_until')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'visible_from' => 'immutable_datetime',
            'visible_until' => 'immutable_datetime',
        ];
    }
}
