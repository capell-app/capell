<?php

declare(strict_types=1);

namespace Acme\HostPanel;

use Filament\Resources\Resource;

/** A host's Users screen as Filament generates it: it asks the model's policy, and has no rule of its own. */
final class HostAccountResource extends Resource
{
    protected static ?string $model = HostAccount::class;
}
