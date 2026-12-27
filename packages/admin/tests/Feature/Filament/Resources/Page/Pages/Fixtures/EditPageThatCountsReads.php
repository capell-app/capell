<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Resources\Page\Pages\Fixtures;

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Override;

/** Counts how often a request reads the whole form to compare it. */
class EditPageThatCountsReads extends EditPage
{
    public static int $reads = 0;

    /** @param  array<string, mixed>|null  $form */
    #[Override]
    protected function readForm(?array $form): string
    {
        self::$reads++;

        return parent::readForm($form);
    }
}
