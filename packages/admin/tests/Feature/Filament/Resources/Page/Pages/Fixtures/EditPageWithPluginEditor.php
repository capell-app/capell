<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Resources\Page\Pages\Fixtures;

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Filament\Forms\Components\RichEditor;
use Filament\Schemas\Schema;
use Override;

/** A page editor with a field a plugin added, using Filament's own text editor. */
final class EditPageWithPluginEditor extends EditPage
{
    #[Override]
    public function form(Schema $schema): Schema
    {
        $schema = parent::form($schema);

        return $schema->components([
            ...$schema->getComponents(withActions: false, withHidden: true),
            RichEditor::make('meta.plugin_text'),
        ]);
    }
}
