<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Admin\Data\Pages\PublishVisibilityActionResultData;
use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PublishAbility;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\User;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class UnpublishPageAction
{
    use AsFake;
    use AsObject;

    public function handle(Page&Pageable $page, User $actor): PublishVisibilityActionResultData
    {
        if (! PublishAbility::allows($actor, $page)) {
            return PublishVisibilityActionResultData::skipped('unauthorized');
        }

        if ($page->isExpired() || $page->isPending()) {
            return PublishVisibilityActionResultData::skipped('not_live');
        }

        $page->visible_until = CarbonImmutable::now();
        $page->save();

        PageSavedAction::run($page, [
            'visible_until' => $page->visible_until->toDateTimeString(),
            'unpublished_by' => $actor->getKey(),
        ]);

        return PublishVisibilityActionResultData::changed();
    }
}
