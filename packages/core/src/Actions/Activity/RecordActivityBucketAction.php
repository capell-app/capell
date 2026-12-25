<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Activity;

use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Facades\CapellDatabase;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

final class RecordActivityBucketAction
{
    public function __construct(private readonly DatabaseManager $database) {}

    /** The start of the five-minute bucket a moment falls in, now when none is given. */
    public static function bucketStart(?CarbonImmutable $occurredAt = null): CarbonImmutable
    {
        // Floor after converting to UTC so the persisted identity is timezone-independent.
        $utcOccurredAt = ($occurredAt ?? CarbonImmutable::now('UTC'))->utc();

        return $utcOccurredAt
            ->startOfMinute()
            ->subMinutes($utcOccurredAt->minute % 5);
    }

    public function execute(
        Site $site,
        string $language,
        ActivityBucketSubjectEnum $subjectType,
        string $subjectKey,
        ?CarbonImmutable $occurredAt = null,
    ): void {
        $language = trim($language);
        $subjectKey = trim($subjectKey);

        throw_if($language === '' || mb_strlen($language) > 32, InvalidArgumentException::class, 'Activity language must be between 1 and 32 characters.');
        throw_if($subjectKey === '' || mb_strlen($subjectKey) > 191, InvalidArgumentException::class, 'Activity subject must be between 1 and 191 characters.');

        $bucketStartedAt = self::bucketStart($occurredAt);

        $connection = $this->database->connection();
        $table = $connection->getQueryGrammar()->wrapTable((new ActivityBucket)->getTable());
        $columns = collect([
            'site_id',
            'language',
            'subject_type',
            'subject_key',
            'bucket_started_at',
            'count',
            'created_at',
            'updated_at',
        ])->map(fn (string $column): string => $connection->getQueryGrammar()->wrap($column))->implode(', ');
        // The row's timestamps are the bucket start too, so it never records when within the
        // bucket a visit happened.
        $timestamp = $bucketStartedAt->toDateTimeString();
        $values = [$site->getKey(), $language, $subjectType->value, $subjectKey, $bucketStartedAt->toDateTimeString(), 1, $timestamp, $timestamp];

        $placeholders = implode(', ', array_fill(0, count($values), '?'));
        $identity = collect(['site_id', 'language', 'subject_type', 'subject_key', 'bucket_started_at'])
            ->map(fn (string $column): string => $connection->getQueryGrammar()->wrap($column))
            ->implode(', ');
        $countColumn = $connection->getQueryGrammar()->wrap('count');
        $updatedAtColumn = $connection->getQueryGrammar()->wrap('updated_at');
        $family = CapellDatabase::for($connection)->family();

        $sql = match ($family) {
            DatabaseFamily::MySql, DatabaseFamily::MariaDb => sprintf(
                'insert into %s (%s) values (%s) on duplicate key update %s = %s + 1, %s = values(%s)',
                $table,
                $columns,
                $placeholders,
                $countColumn,
                $countColumn,
                $updatedAtColumn,
                $updatedAtColumn,
            ),
            default => sprintf(
                'insert into %s (%s) values (%s) on conflict (%s) do update set %s = %s.%s + 1, %s = excluded.%s',
                $table,
                $columns,
                $placeholders,
                $identity,
                $countColumn,
                // PostgreSQL cannot tell the stored count from the offered one unless it is named with its table.
                $table,
                $countColumn,
                $updatedAtColumn,
                $updatedAtColumn,
            ),
        };

        $connection->statement($sql, $values);
    }
}
