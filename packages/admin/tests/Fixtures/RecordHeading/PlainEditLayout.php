<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\RecordHeading;

use Filament\Resources\Pages\EditRecord;

final class PlainEditLayout extends EditRecord
{
    protected static string $resource = PlainLayoutResource::class;
}
