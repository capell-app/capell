<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Search;

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Override;

/** A package's own version of Pages, under the same name. */
class PackagePagesResource extends PageResource
{
    #[Override]
    public static function getNavigationUrl(): string
    {
        return '/admin/package-pages';
    }
}
