<?php

declare(strict_types=1);

namespace Capell\Core\Models;

use Capell\Core\Actions\Activity\RollupActivitySubjectDaysAction;
use Capell\Core\Concerns\HasCapellTable;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;

/**
 * A day's page views of one page, or clicks of one click name, for a site and language. Written
 * only by {@see RollupActivitySubjectDaysAction} from the raw buckets, so long-range reports can
 * outlive the buckets' short retention.
 *
 * @property int $id
 * @property int $site_id
 * @property string $language
 * @property CarbonImmutable $day
 * @property ActivityBucketSubjectEnum $subject_type
 * @property string $subject_key
 * @property int $count
 * @property-read Site $site
 *
 * @method static Builder<static>|ActivitySubjectDay newModelQuery()
 * @method static Builder<static>|ActivitySubjectDay newQuery()
 * @method static Builder<static>|ActivitySubjectDay query()
 */
final class ActivitySubjectDay extends Model
{
    use HasCapellTable;

    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    /** A row records no moment beyond its day. */
    public $timestamps = false;

    protected $table = 'activity_subject_days';

    /**
     * The day is stored as a bare date on every engine, so plain comparisons against `Y-m-d`
     * strings match and can use the indexes.
     */
    protected $dateFormat = 'Y-m-d';

    protected $fillable = [
        'site_id',
        'language',
        'day',
        'subject_type',
        'subject_key',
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
            'subject_type' => ActivityBucketSubjectEnum::class,
            'day' => 'immutable_date',
            'count' => 'integer',
        ];
    }
}
