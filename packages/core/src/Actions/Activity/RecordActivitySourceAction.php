<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Activity;

use Capell\Core\Enums\ActivitySourceTypeEnum;
use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Facades\CapellDatabase;
use Capell\Core\Models\ActivitySourceDay;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivitySource;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Adds one to a source's count for the UTC day. The caller passes a name already made safe
 * by {@see ActivitySource}; once the day holds its limit of names for the site, language and
 * type, a new name counts under {@see ActivitySource::OTHER}.
 */
final class RecordActivitySourceAction
{
    public function __construct(private readonly DatabaseManager $database) {}

    public function execute(
        Site $site,
        string $language,
        ActivitySourceTypeEnum $type,
        string $key,
        ?CarbonImmutable $occurredAt = null,
    ): void {
        $language = trim($language);

        throw_if($language === '' || mb_strlen($language) > 32, InvalidArgumentException::class, 'Activity language must be between 1 and 32 characters.');
        throw_if($key === '' || mb_strlen($key) > 191, InvalidArgumentException::class, 'Activity source must be between 1 and 191 characters.');

        $day = ($occurredAt ?? CarbonImmutable::now('UTC'))->utc()->toDateString();
        $key = $this->withinDayNameLimit($site, $language, $type, $day, $key);

        $connection = $this->database->connection();
        $grammar = $connection->getQueryGrammar();
        $table = $grammar->wrapTable((new ActivitySourceDay)->getTable());
        $wrap = static fn (array $columns): string => collect($columns)
            ->map(fn (string $column): string => $grammar->wrap($column))
            ->implode(', ');
        $values = [$site->getKey(), $language, $day, $type->value, $key, 1];
        $placeholders = implode(', ', array_fill(0, count($values), '?'));
        $countColumn = $grammar->wrap('count');

        $sql = match (CapellDatabase::for($connection)->family()) {
            DatabaseFamily::MySql, DatabaseFamily::MariaDb => sprintf(
                'insert into %s (%s) values (%s) on duplicate key update %s = %s + 1',
                $table,
                $wrap(['site_id', 'language', 'day', 'source_type', 'source_key', 'count']),
                $placeholders,
                $countColumn,
                $countColumn,
            ),
            default => sprintf(
                'insert into %s (%s) values (%s) on conflict (%s) do update set %s = %s.%s + 1',
                $table,
                $wrap(['site_id', 'language', 'day', 'source_type', 'source_key', 'count']),
                $placeholders,
                $wrap(['site_id', 'language', 'day', 'source_type', 'source_key']),
                $countColumn,
                // PostgreSQL cannot tell the stored count from the offered one unless it is named with its table.
                $table,
                $countColumn,
            ),
        };

        $connection->statement($sql, $values);
    }

    /**
     * A name the day already holds keeps counting. A new one counts under its own name only
     * while the day holds fewer than the limit. The check and the write are not one statement,
     * so requests racing at the limit can each add one name past it.
     */
    private function withinDayNameLimit(Site $site, string $language, ActivitySourceTypeEnum $type, string $day, string $key): string
    {
        $names = ActivitySourceDay::query()
            ->where('site_id', $site->getKey())
            ->where('language', $language)
            ->where('day', $day)
            ->where('source_type', $type->value);

        if ((clone $names)->where('source_key', $key)->exists()) {
            return $key;
        }

        return (clone $names)->count() < ActivitySource::MAX_NAMES_PER_DAY ? $key : ActivitySource::OTHER;
    }
}
