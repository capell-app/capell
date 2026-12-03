<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Resources\Page\Pages\Fixtures;

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Override;

/**
 * A listing resource that narrows Pages to one blueprint group, as the Blog
 * package's Articles resource does.
 */
final class SiteTabCountsArticleResource extends PageResource
{
    #[Override]
    public static function applyTypeAdminResourceConstraint(BuilderContract $query, ?bool $systemPages = null): void
    {
        $query->where('group', 'site-tab-counts-article');
    }
}
