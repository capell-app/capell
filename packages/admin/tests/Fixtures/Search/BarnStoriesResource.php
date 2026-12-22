<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Search;

use Override;

/** A different screen, built on Pages and named for what it does. */
final class BarnStoriesResource extends PackagePagesResource
{
    #[Override]
    public static function getNavigationLabel(): string
    {
        return 'Barn stories';
    }

    #[Override]
    public static function getNavigationUrl(): string
    {
        return '/admin/barn-stories';
    }
}
