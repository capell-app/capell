<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Components\Fixtures;

use Capell\Admin\Contracts\Extenders\PageSchemaExtender;
use Capell\Admin\Enums\PageTranslationSchemaHookEnum;
use Capell\Admin\Filament\Components\Forms\TranslatedFields;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Override;

/** A page tab outside the language tabs holding a per-language field, as the SEO tab does. */
final class TranslatedFieldsTestExtender implements PageSchemaExtender
{
    #[Override]
    public function extendRelationManagers(Model $record, array $relationManagers): array
    {
        return $relationManagers;
    }

    #[Override]
    public function extendTabs(Schema $configurator, array $tabs): array
    {
        $tabs[] = Tab::make('Sharing')->schema([
            TranslatedFields::for('meta')->fields([TextInput::make('share_text')->maxLength(40)]),
        ]);

        return $tabs;
    }

    #[Override]
    public function extendTranslationComponentsForHook(Schema $configurator, PageTranslationSchemaHookEnum $hook): array
    {
        return [];
    }

    #[Override]
    public function extendSidebarComponents(Schema $configurator): array
    {
        return [];
    }
}
