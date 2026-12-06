<?php

declare(strict_types=1);

namespace Capell\Admin\Contracts\Extenders;

use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Optional companion to {@see EditRecordHeadingExtender} for edit pages whose heading Capell does not build, such as
 * an application's own Filament resources. Capell renders the returned content directly under the page title, so a
 * heading extension reaches every edit page in the panel without changes to the resource.
 *
 * Tag the implementation with {@see EditRecordHeadingExtender::TAG}; `supports()` still decides each page.
 */
interface EditRecordAfterHeadingExtender extends EditRecordHeadingExtender
{
    public function afterHeading(EditRecord $page): ?Htmlable;
}
