<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Activity;

use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivityNotFoundSubject;
use Capell\Core\Support\Activity\ActivitySource;

/**
 * Counts one request the site answered with its not-found page, under
 * {@see ActivityBucketSubjectEnum::NotFound}.
 *
 * The caller decides whether the request may be counted at all (collection setting, crawler,
 * consent, rate limit), as for a page view. This action decides the key: the site's own
 * published address when the path is one ({@see ActivityNotFoundSubject}), otherwise
 * {@see ActivitySource::OTHER}. The count is one atomic upsert on the bucket's unique key, and
 * the keys are bounded by the site's own addresses, so no admission check or lock is needed.
 */
final readonly class RecordNotFoundActivityAction
{
    public function __construct(private RecordActivityBucketAction $record) {}

    /** Returns the key the request was counted under. */
    public function execute(Site $site, string $language, string $path): string
    {
        $key = ActivityNotFoundSubject::storableKey($site, $path);

        $this->record->execute($site, $language, ActivityBucketSubjectEnum::NotFound, $key);

        return $key;
    }
}
