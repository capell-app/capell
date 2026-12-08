<?php

declare(strict_types=1);

namespace Capell\Core\Models;

use Capell\Core\Concerns\HasCapellTable;
use Capell\Core\Support\Redirects\PageUrlRedirectHitRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;

/**
 * How many times one redirect was followed on one UTC day. Written by
 * {@see PageUrlRedirectHitRecorder}; rows older than the retention window are pruned daily.
 *
 * @property int $page_url_id
 * @property CarbonImmutable $day
 * @property int $hits
 * @property-read PageUrl $pageUrl
 *
 * @method static Builder<static>|RedirectHitDay newModelQuery()
 * @method static Builder<static>|RedirectHitDay newQuery()
 * @method static Builder<static>|RedirectHitDay query()
 */
final class RedirectHitDay extends Model
{
    use HasCapellTable;

    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    use MassPrunable;

    /** Days of history kept; the admin chart reads the last 30. */
    public const int RETENTION_DAYS = 90;

    /** A row records no moment beyond its day. */
    public $timestamps = false;

    /**
     * The table's key is the pair (page_url_id, day), which Eloquent cannot express. Rows are
     * only written by the recorder's upsert and read in aggregate, never found or saved by key.
     */
    public $incrementing = false;

    protected $primaryKey = 'page_url_id';

    protected $table = 'redirect_hit_days';

    /** Stored as a bare date on every engine, so plain `Y-m-d` comparisons match and use the day index. */
    protected $dateFormat = 'Y-m-d';

    protected $fillable = [
        'page_url_id',
        'day',
        'hits',
    ];

    /** @return BelongsTo<PageUrl, $this> */
    public function pageUrl(): BelongsTo
    {
        return $this->belongsTo(PageUrl::class);
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return self::query()->where('day', '<', CarbonImmutable::now('UTC')->subDays(self::RETENTION_DAYS)->toDateString());
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'day' => 'immutable_date',
            'hits' => 'integer',
        ];
    }
}
