<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures;

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Tests\Fixtures\Resources\ListWithoutDeletedFilterResource;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Override;

/** The editor of a package's record that is not a page. */
final class EditFlatPage extends EditPage
{
    #[Override]
    public static function getResource(): string
    {
        return ListWithoutDeletedFilterResource::class;
    }

    /** @return array<string, string> */
    #[Override]
    public function getBreadcrumbs(): array
    {
        return [];
    }

    #[Override]
    public function form(Schema $schema): Schema
    {
        return $schema->components([TextInput::make('name')]);
    }

    /** Such a record has no content to convert; the events editor leaves this out in the same way. */
    #[Override]
    protected function convertContentToHtmlAction(): Action
    {
        return parent::convertContentToHtmlAction()->visible(false);
    }
}
