<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Actions\PageTree\CheckPageTreeAction;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Whether the page tree puts any page somewhere other than under its own parent, or a page names a parent
 * it cannot have. {@see CheckPageTreeAction} says which.
 *
 * @method static bool run()
 */
final class ValidatePageHierarchyAction
{
    use AsFake;
    use AsObject;

    public function handle(): bool
    {
        $health = CheckPageTreeAction::run();
        if (! $health->isSound()) {
            return true;
        }

        return ! $health->hasSoundParents();
    }
}
