<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Search;

use BackedEnum;
use Illuminate\Contracts\Support\Htmlable;
use Override;
use RuntimeException;

/** A package screen whose icon cannot be worked out. */
class FailingIconScreen extends PackageScreen
{
    #[Override]
    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        throw new RuntimeException('Icon failed');
    }
}
