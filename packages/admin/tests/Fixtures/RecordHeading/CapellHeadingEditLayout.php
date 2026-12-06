<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\RecordHeading;

use Capell\Admin\Filament\Concerns\HasExtensibleRecordHeading;
use Filament\Resources\Pages\EditRecord;

/** An edit page that already builds its heading through Capell, as Capell's own edit pages do. */
final class CapellHeadingEditLayout extends EditRecord
{
    use HasExtensibleRecordHeading;

    protected static string $resource = PlainLayoutResource::class;
}
