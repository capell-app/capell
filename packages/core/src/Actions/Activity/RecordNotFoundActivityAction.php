<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Activity;

use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivityNotFoundSubject;
use Capell\Core\Support\Activity\ActivitySource;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Counts one request the site answered with its not-found page, under
 * {@see ActivityBucketSubjectEnum::NotFound} with the requested path as the subject.
 *
 * The caller decides whether the request may be counted at all (collection setting, crawler,
 * consent, rate limit), as for a page view. This action decides what is stored: the path only
 * when {@see ActivityNotFoundSubject} keeps it, and a new path only while the site's current
 * bucket has room for it; anything else counts under {@see ActivitySource::OTHER}.
 *
 * A new path is admitted under a lock for the site, language and bucket, so overlapping
 * requests cannot each see room for the last slot and both take it. A request that cannot
 * get the lock in time counts under other rather than risk passing the cap.
 */
final readonly class RecordNotFoundActivityAction
{
    /** How long a request waits for another request's admission to finish. */
    public const int LOCK_WAIT_SECONDS = 2;

    public function __construct(private RecordActivityBucketAction $record) {}

    public static function admissionLockName(Site $site, string $language, ?CarbonImmutable $bucketStartedAt = null): string
    {
        return 'capell-activity-not-found-admission:' . hash('sha256', implode("\0", [
            (string) $site->getKey(),
            $language,
            ($bucketStartedAt ?? RecordActivityBucketAction::bucketStart())->toDateTimeString(),
        ]));
    }

    /** Returns the key the request was counted under. */
    public function execute(Site $site, string $language, string $path): string
    {
        $key = ActivityNotFoundSubject::storableKey($path);
        $bucketStartedAt = RecordActivityBucketAction::bucketStart();

        if ($key === ActivitySource::OTHER || $this->bucket($site, $language, $bucketStartedAt)->where('subject_key', $key)->exists()) {
            return $this->count($site, $language, $key, $bucketStartedAt);
        }

        try {
            return Cache::lock(self::admissionLockName($site, $language, $bucketStartedAt), 10)
                ->block(self::LOCK_WAIT_SECONDS, fn (): string => $this->count(
                    $site,
                    $language,
                    $this->bucket($site, $language, $bucketStartedAt)->count() < ActivityNotFoundSubject::MAX_PATHS_PER_BUCKET ? $key : ActivitySource::OTHER,
                    $bucketStartedAt,
                ));
        } catch (LockTimeoutException) {
            return $this->count($site, $language, ActivitySource::OTHER, $bucketStartedAt);
        }
    }

    private function count(Site $site, string $language, string $key, CarbonImmutable $bucketStartedAt): string
    {
        $this->record->execute($site, $language, ActivityBucketSubjectEnum::NotFound, $key, $bucketStartedAt);

        return $key;
    }

    /** @return Builder<ActivityBucket> the bucket's named paths */
    private function bucket(Site $site, string $language, CarbonImmutable $bucketStartedAt): Builder
    {
        return ActivityBucket::query()
            ->where('site_id', $site->getKey())
            ->where('language', $language)
            ->where('subject_type', ActivityBucketSubjectEnum::NotFound)
            ->where('bucket_started_at', $bucketStartedAt->toDateTimeString())
            ->where('subject_key', '!=', ActivitySource::OTHER);
    }
}
