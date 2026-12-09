<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\SiteScoping;

use Capell\Admin\Filament\Resources\SiteScopedResource;
use Capell\Core\Models\Page;

final class ScopedPageResource extends SiteScopedResource
{
    protected static ?string $model = Page::class;
}
