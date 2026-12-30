<?php

declare(strict_types=1);

namespace Capell\Core\Models;

use Capell\Core\Concerns\HasCapellTable;
use Capell\Core\Support\SlowPages\SlowPageSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * The slow requests of one page or screen on one UTC day. It holds nothing about who asked.
 *
 * @property int $id
 * @property CarbonImmutable $day
 * @property string $subject_key
 * @property string $kind
 * @property string $name
 * @property string|null $label
 * @property string|null $link
 * @property int|null $site_id
 * @property bool $is_update
 * @property int $hits
 * @property int $total_ms
 * @property int $worst_ms
 * @property int $database_ms
 * @property int $queries
 * @property int $repeats How often the most repeated statement of each request ran, added up.
 * @property string|null $repeated_query
 * @property int $peak_memory
 * @property string|null $not_stored
 * @property int|null $reported_ms How long it usually took when it was last in the weekly message.
 * @property int|null $reported_at
 */
final class SlowPageDay extends Model
{
    use HasCapellTable;

    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    use MassPrunable;

    public $timestamps = false;

    protected $table = 'capell_slow_page_days';

    protected $dateFormat = 'Y-m-d';

    /** @var list<string> */
    protected $fillable = [
        'day', 'subject_key', 'kind', 'name', 'label', 'link', 'site_id', 'is_update', 'hits', 'total_ms', 'worst_ms',
        'database_ms', 'queries', 'repeats', 'repeated_query', 'peak_memory', 'not_stored', 'reported_ms', 'reported_at',
    ];

    /** The first day Site health still looks at. */
    public static function windowStart(): string
    {
        return CarbonImmutable::now('UTC')->subDays(SlowPageSettings::WINDOW_DAYS - 1)->toDateString();
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return self::query()->where('day', '<', CarbonImmutable::now('UTC')->subDays(SlowPageSettings::RETENTION_DAYS)->toDateString());
    }

    /** @return array<string, string> */
    #[Override]
    protected function casts(): array
    {
        return [
            'day' => 'immutable_date',
            'site_id' => 'integer',
            'is_update' => 'boolean',
            'hits' => 'integer',
            'total_ms' => 'integer',
            'worst_ms' => 'integer',
            'database_ms' => 'integer',
            'queries' => 'integer',
            'repeats' => 'integer',
            'peak_memory' => 'integer',
            'reported_ms' => 'integer',
            'reported_at' => 'integer',
        ];
    }
}
