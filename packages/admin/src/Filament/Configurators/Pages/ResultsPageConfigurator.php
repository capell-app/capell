<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Configurators\Pages;

use Capell\Admin\Enums\PageTranslationSchemaHookEnum;
use Capell\Admin\Filament\Components\Forms\ContentEditor;
use Capell\Admin\Filament\Components\Forms\ExtraContentSection;
use Capell\Admin\Filament\Components\Forms\Page\SettingsSchema;
use Capell\Admin\Filament\Components\Forms\Page\TitleWithSlugInput;
use Capell\Admin\Filament\Components\Forms\PublishDatesGrid;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Override;

class ResultsPageConfigurator extends DefaultPageConfigurator
{
    #[Override]
    protected function getEditOptionFormSchema(Schema $schema): array
    {
        return [
            $this->getTranslationFormSchema($schema),
            Section::make(__('capell-admin::generic.settings'))
                ->columns()
                ->compact()
                ->icon(Heroicon::OutlinedCog6Tooth)
                ->collapsed()
                ->schema([
                    ...SettingsSchema::make($schema, pageGroup: $this->context->resourceName ?? 'page'),
                    PublishDatesGrid::getVisibleFromField(),
                ]),
        ];
    }

    /**
     * The results label and no-results message are shown on the page, so they
     * stay with the content; the search fields open the SEO settings tab.
     */
    #[Override]
    protected function translationComponentGroups(Schema $schema): array
    {
        $content = [
            ...$this->resolveTranslationHookComponents($schema, PageTranslationSchemaHookEnum::BeforeTitle),
            TitleWithSlugInput::makeForContext($schema, $this->context),
            ...$this->resolveTranslationHookComponents($schema, PageTranslationSchemaHookEnum::AfterTitle),
            $this->getContentEditor($schema),
            ...$this->resolveTranslationHookComponents($schema, PageTranslationSchemaHookEnum::AfterContentEditor),
            ExtraContentSection::make()
                ->statePath('meta')
                ->schema([
                    TextInput::make('label')
                        ->label(__('capell-admin::form.label'))
                        ->hintIcon(Heroicon::QuestionMarkCircle, tooltip: __('capell-admin::generic.label_info')),
                    ContentEditor::make('no_results')
                        ->label(__('capell-admin::form.no_results'))
                        ->hint(__('capell-admin::generic.no_results_info')),
                ]),
            ...$this->resolveTranslationHookComponents($schema, PageTranslationSchemaHookEnum::AfterExtraContent),
        ];

        return $this->splitTranslationComponents($schema, $content, [
            ...$this->resolveTranslationHookComponents($schema, PageTranslationSchemaHookEnum::BeforeSearchMeta),
            ...$this->getSearchMetaComponents(),
            ...$this->resolveTranslationHookComponents($schema, PageTranslationSchemaHookEnum::AfterSearchMeta),
        ]);
    }
}
