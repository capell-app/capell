<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

use Capell\Core\Models\Page;
use Illuminate\Support\Facades\Gate;

/**
 * A page type can be kept for the holders of chosen roles. Nobody else is offered it for a new page, also when the
 * request names it anyway: they could not open the page they made.
 */
final class PageTypeAccess
{
    /** Whether this person may have a page of this type on this site. */
    public static function allows(int $blueprintId, int $siteId): bool
    {
        // Asked of the page that would be made, so the policy's own rules for sites and roles answer.
        return Gate::allows('view', (new Page)->forceFill(['blueprint_id' => $blueprintId, 'site_id' => $siteId]));
    }
}
