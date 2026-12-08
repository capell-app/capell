<?php

declare(strict_types=1);

namespace Acme\HostPanel\HostUserResource;

use Acme\HostPanel\HostUserResource;
use Filament\Resources\Pages\ListRecords;

final class ListHostUsers extends ListRecords
{
    protected static string $resource = HostUserResource::class;
}
