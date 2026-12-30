<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Configurators\Pages;

use Capell\Admin\Enums\PageTranslationSchemaHookEnum;
use Capell\Admin\Filament\Components\Forms\KeepsUnshownValues;
use Capell\Admin\Filament\Components\Forms\MediaLibraryFileUpload;
use Capell\Admin\Filament\Components\Forms\Page\CreatePageSchema;
use Capell\Admin\Filament\Components\Forms\Page\LayoutSelect;
use Capell\Admin\Filament\Components\Forms\Page\SettingsSchema;
use Capell\Admin\Filament\Components\Forms\Page\TitleWithSlugInput;
use Capell\Admin\Filament\Components\Forms\PublishDatesGrid;
use Capell\Admin\Filament\Components\Forms\PublishSchema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Override;
use UnhandledMatchError;

class LandingPageConfigurator extends DefaultPageConfigurator
{
    #[Override]
    public function make(Schema $schema): array
    {
        return match ($this->operation($schema)) {
            'create', 'createOption', 'replicate' => $this->getCreateFormSchema($schema),
            'edit' => $this->getEditFormSchema($schema),
            'editOption' => $this->getEditOptionFormSchema($schema),
            default => throw new UnhandledMatchError('Unsupported landing page schema operation.'),
        };
    }

    #[Override]
    protected function getCreateFormSchema(Schema $schema): array
    {
        return [
            ...($this->hasCreatePageSchema ? CreatePageSchema::make($schema, $this->context) : []),
            $this->getTranslationFormSchema($schema),
            Section::make()
                ->columnSpanFull()
                ->columns()
                ->schema([
                    LayoutSelect::make('layout_id')
                        ->reactive(),
                    PublishSchema::make($schema),
                ])
                ->contained(in_array($this->operation($schema), ['create', 'edit'], true)),
        ];
    }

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
                    ...SettingsSchema::make(
                        $schema,
                        [
                            MediaLibraryFileUpload::makeOnRecord('image'),
                        ],
                        pageGroup: $this->context->resourceName ?? 'page',
                    ),
                    PublishDatesGrid::getVisibleFromField(),
                ]),
            // Saving replaces the page's whole `meta`, and this form shows only a part of it.
            KeepsUnshownValues::make(),
        ];
    }

    /**
     * A landing page has no summary, label or link text; its search fields
     * open the SEO settings tab, as on any page.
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
        ];

        return $this->splitTranslationComponents($schema, $content, [
            ...$this->resolveTranslationHookComponents($schema, PageTranslationSchemaHookEnum::BeforeSearchMeta),
            ...$this->getSearchMetaComponents(),
            ...$this->resolveTranslationHookComponents($schema, PageTranslationSchemaHookEnum::AfterSearchMeta),
        ]);
    }
}
