<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Models\Site;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** Makes one site the default and lets the one before it go, in one step, so there is always exactly one. */
final class MoveDefaultSiteAction
{
    use AsFake;
    use AsObject;

    public function handle(Site $site): void
    {
        $site->getConnection()->transaction(static function () use ($site): void {
            $site->newQueryWithoutScopes()
                ->whereKeyNot($site->getKey())
                ->where('default', true)
                ->lockForUpdate()
                ->get()
                ->each(static fn (Site $previous): bool => $previous->forceFill(['default' => false])->save());

            $site->forceFill(['default' => true])->save();
        });
    }
}
