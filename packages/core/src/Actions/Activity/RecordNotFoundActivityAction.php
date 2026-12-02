<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Activity;

use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivityNotFoundSubject;
use Capell\Core\Support\Activity\ActivitySource;

/**
 * Counts one request the site answered with its not-found page, under
 * {@see ActivityBucketSubjectEnum::NotFound} with the requested path as the subject.
 *
 * The caller decides whether the request may be counted at all (collection setting, crawler,
 * consent, rate limit), as for a page view. This action decides what is stored: the path only
 * when {@see ActivityNotFoundSubject} keeps it, and a new path only while the site's current
 * bucket has room for it; anything else counts under {@see ActivitySource::OTHER}.
 */
final readonly class RecordNotFoundActivityAction
{
    public function __construct(private RecordActivityBucketAction $record) {}

    /** Returns the key the request was counted under. */
    public function execute(Site $site, string $language, string $path): string
    {
        $key = ActivityNotFoundSubject::storableKey($path);

        if ($key !== ActivitySource::OTHER && ! $this->hasRoomFor($site, $language, $key)) {
            $key = ActivitySource::OTHER;
        }

        $this->record->execute($site, $language, ActivityBucketSubjectEnum::NotFound, $key);

        return $key;
    }

    private function hasRoomFor(Site $site, string $language, string $key): bool
    {
        $bucket = ActivityBucket::query()
            ->where('site_id', $site->getKey())
            ->where('language', $language)
            ->where('subject_type', ActivityBucketSubjectEnum::NotFound)
            ->where('bucket_started_at', RecordActivityBucketAction::bucketStart()->toDateTimeString())
            ->where('subject_key', '!=', ActivitySource::OTHER);

        if ((clone $bucket)->where('subject_key', $key)->exists()) {
            return true;
        }

        return $bucket->count() < ActivityNotFoundSubject::MAX_PATHS_PER_BUCKET;
    }
}
