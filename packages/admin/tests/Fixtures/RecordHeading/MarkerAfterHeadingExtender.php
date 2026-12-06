<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\RecordHeading;

use Capell\Admin\Contracts\Extenders\EditRecordAfterHeadingExtender;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Override;

/** Marks where heading extensions render, naming the record so each page's own record is proven. */
final class MarkerAfterHeadingExtender implements EditRecordAfterHeadingExtender
{
    #[Override]
    public function supports(EditRecord $page): bool
    {
        return true;
    }

    #[Override]
    public function heading(EditRecord $page, string|Htmlable $default): Htmlable
    {
        return new HtmlString('<span data-heading-marker="title">' . e($page->getRecord()->getKey()) . '</span>');
    }

    #[Override]
    public function afterHeading(EditRecord $page): Htmlable
    {
        return new HtmlString('<span data-heading-marker="after">' . e($page->getRecord()->getKey()) . '</span>');
    }

    #[Override]
    public function saved(EditRecord $page): void {}
}
