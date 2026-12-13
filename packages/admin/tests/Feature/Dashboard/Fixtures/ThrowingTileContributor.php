<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Dashboard\Fixtures;

use Capell\Admin\Contracts\Dashboard\DashboardContentCountContributor;
use Illuminate\Contracts\Auth\Authenticatable;
use RuntimeException;

/** A contributor that fails, to show the other tiles still render. */
final class ThrowingTileContributor implements DashboardContentCountContributor
{
    public function counts(Authenticatable $actor, ?int $siteId): array
    {
        throw new RuntimeException('broken');
    }
}
