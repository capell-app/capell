<?php

declare(strict_types=1);

namespace Capell\Core\Models;

use Capell\Core\Concerns\HasCapellTable;
use Capell\Core\Enums\ActivitySourceTypeEnum;
use Capell\Core\Support\Activity\ActivitySource;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;

/**
 * A day's count of visits that arrived from one source. See
 * {@see ActivitySource} for what a source name may hold.
 *
 * @property int $id
 * @property int $site_id
 * @property string $language
 * @property CarbonImmutable $day
 * @property ActivitySourceTypeEnum $source_type
 * @property string $source_key
 * @property int $count
 * @property-read Site $site
 *
 * @method static Builder<static>|ActivitySourceDay newModelQuery()
 * @method static Builder<static>|ActivitySourceDay newQuery()
 * @method static Builder<static>|ActivitySourceDay query()
 */
final class ActivitySourceDay extends Model
{
    use HasCapellTable;

    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    /** A row records no moment beyond its day. */
    public $timestamps = false;

    protected $table = 'activity_source_days';

    /**
     * The day is stored as a bare date on every engine, as the recorder writes it, so plain
     * comparisons against `Y-m-d` strings match and can use the day indexes.
     */
    protected $dateFormat = 'Y-m-d';

    protected $fillable = [
        'site_id',
        'language',
        'day',
        'source_type',
        'source_key',
        'count',
    ];

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'source_type' => ActivitySourceTypeEnum::class,
            'day' => 'immutable_date',
            'count' => 'integer',
        ];
    }
}
