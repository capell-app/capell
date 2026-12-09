<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\SiteScoping;

use Capell\Core\Models\Page;
use Filament\Resources\Resource;

/** A resource on a site-owned model that forgot the site scope. */
final class UnscopedPageResource extends Resource
{
    protected static ?string $model = Page::class;
}
