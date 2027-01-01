<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures;

use Capell\Admin\Filament\Concerns\KeepsTypedWork;
use Capell\Admin\Filament\Resources\Sites\Pages\CreateSite;

final class KeepsTypedWorkCreateSite extends CreateSite
{
    use KeepsTypedWork;
}
