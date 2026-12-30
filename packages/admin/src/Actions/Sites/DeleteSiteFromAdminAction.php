<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Sites;

use Capell\Core\Actions\DeleteSiteAction;
use Capell\Core\Exceptions\RefusedWithReasonException;
use Capell\Core\Models\Site;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** Deletes a site for a person. The default site answers for every address no other site has, so it is not deleted while others remain. */
final class DeleteSiteFromAdminAction
{
    use AsFake;
    use AsObject;

    public function handle(Site $site): bool
    {
        throw_if(
            ! $site->trashed() && $site->isDefault()
                && Site::query()->whereKeyNot($site->getKey())->exists()
                && ! Site::query()->whereKeyNot($site->getKey())->default()->exists(),
            RefusedWithReasonException::class,
            (string) __('capell-admin::message.default_site_not_deleted', ['field' => __('capell-admin::form.default_site')]),
        );

        return DeleteSiteAction::run($site);
    }
}
