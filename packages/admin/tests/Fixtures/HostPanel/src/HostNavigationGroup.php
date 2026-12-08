<?php

declare(strict_types=1);

namespace Acme\HostPanel;

use Filament\Support\Contracts\HasLabel;
use Override;

/** A host that names its navigation groups with an enum, as Filament v4 panels often do. */
enum HostNavigationGroup: string implements HasLabel
{
    case Website = 'website';

    #[Override]
    public function getLabel(): string
    {
        return 'Website (enum)';
    }
}
