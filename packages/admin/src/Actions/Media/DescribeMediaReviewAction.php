<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Media;

use Capell\Admin\Actions\Publishing\NamePagePublishersAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Media;
use Capell\Core\Support\Publishing\MediaReviewGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * One sentence saying who can change a file that visitors see, or null when this person can change it.
 *
 * @method static string|null run(Media $media, ?Authenticatable $actor, bool $includingPastedLinks = false)
 */
final class DescribeMediaReviewAction
{
    use AsFake;
    use AsObject;

    public function handle(Media $media, ?Authenticatable $actor, bool $includingPastedLinks = false): ?string
    {
        $record = MediaReviewGuard::recordNeedingReview($actor, $media, $includingPastedLinks);

        if (! $record instanceof Model) {
            return null;
        }

        $publishedRecord = $record instanceof Pageable ? $record : MediaReviewGuard::pageOnItsSite($record);
        $people = $publishedRecord instanceof Model ? NamePagePublishersAction::run($publishedRecord) : null;

        return $people === null
            ? (string) __('capell-admin::media.review_body')
            : (string) __('capell-admin::media.review_ask', ['people' => $people]);
    }
}
