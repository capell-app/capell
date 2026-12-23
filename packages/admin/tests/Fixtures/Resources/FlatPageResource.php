<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Resources;

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Tests\Fixtures\Models\FlatPage;
use Override;

/** A package's list of pages without a parent or children, built on the Pages list as the events list is. */
final class FlatPageResource extends PageResource
{
    /** @return class-string<FlatPage> */
    #[Override]
    public static function getModel(): string
    {
        return FlatPage::class;
    }
}
