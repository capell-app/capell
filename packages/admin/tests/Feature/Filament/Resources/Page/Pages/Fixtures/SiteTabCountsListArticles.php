<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Resources\Page\Pages\Fixtures;

use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Override;

final class SiteTabCountsListArticles extends ListPages
{
    #[Override]
    public static function getResource(): string
    {
        return SiteTabCountsArticleResource::class;
    }
}
