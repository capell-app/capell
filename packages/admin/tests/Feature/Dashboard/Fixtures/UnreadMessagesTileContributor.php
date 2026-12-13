<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Dashboard\Fixtures;

use Capell\Admin\Contracts\Dashboard\DashboardContentCountContributor;
use Capell\Admin\Data\Dashboard\DashboardContentCountData;
use Illuminate\Contracts\Auth\Authenticatable;

/** Stands in for a package that adds an unread messages tile. */
final class UnreadMessagesTileContributor implements DashboardContentCountContributor
{
    public function counts(Authenticatable $actor, ?int $siteId): array
    {
        return [new DashboardContentCountData('unread-messages', 'Unread messages', 4, 'https://example.org/messages', 40)];
    }
}
