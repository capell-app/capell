<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Components\Fixtures;

use Capell\Admin\Contracts\Extenders\PageSchemaExtender;
use Capell\Admin\Enums\PageTranslationSchemaHookEnum;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Override;

/** A repeater inside each translation, as a package's question-and-answer list would add. */
final class TranslationRepeaterFieldTestExtender implements PageSchemaExtender
{
    #[Override]
    public function extendRelationManagers(Model $record, array $relationManagers): array
    {
        return $relationManagers;
    }

    #[Override]
    public function extendTabs(Schema $configurator, array $tabs): array
    {
        return $tabs;
    }

    #[Override]
    public function extendTranslationComponentsForHook(Schema $configurator, PageTranslationSchemaHookEnum $hook): array
    {
        if ($hook !== PageTranslationSchemaHookEnum::AfterTitle) {
            return [];
        }

        return [Repeater::make('meta.questions')->schema([TextInput::make('question')])];
    }

    #[Override]
    public function extendSidebarComponents(Schema $configurator): array
    {
        return [];
    }
}
