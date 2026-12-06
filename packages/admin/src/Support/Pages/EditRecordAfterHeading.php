<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

use Capell\Admin\Filament\Concerns\HasExtensibleRecordHeading;
use Capell\Admin\Support\Schemas\AdminSchemaExtensionPipeline;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Livewire;

/**
 * Renders heading extensions, such as the record switcher, under the title of every edit page in the panel that
 * does not build its heading through Capell, so an application's own resources get them without extra code.
 */
final class EditRecordAfterHeading
{
    public static function render(): ?Htmlable
    {
        if (! (bool) config('capell-admin.edit_record_heading.every_edit_page', true)) {
            return null;
        }

        $page = Livewire::current();

        if (! $page instanceof EditRecord) {
            return null;
        }

        // These pages already place heading extensions in their title.
        if (in_array(HasExtensibleRecordHeading::class, class_uses_recursive($page), true)) {
            return null;
        }

        return resolve(AdminSchemaExtensionPipeline::class)->editRecordAfterHeading($page);
    }
}
