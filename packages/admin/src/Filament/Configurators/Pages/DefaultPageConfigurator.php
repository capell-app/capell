<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Configurators\Pages;

use Capell\Admin\Contracts\ConfiguratorInterface;
use Capell\Admin\Contracts\Configurators\ProvidesRelationManagers;
use Capell\Admin\Contracts\ConfiguratorTypeEnumInterface;
use Capell\Admin\Contracts\Extenders\PageSchemaExtender;
use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Enums\PageTranslationSchemaHookEnum;
use Capell\Admin\Filament\Components\Forms\CallToActionText;
use Capell\Admin\Filament\Components\Forms\FixedWidthSidebar;
use Capell\Admin\Filament\Components\Forms\ImageSourcePicker;
use Capell\Admin\Filament\Components\Forms\Page\ContentEditor;
use Capell\Admin\Filament\Components\Forms\Page\CreatePageSchema;
use Capell\Admin\Filament\Components\Forms\Page\LayoutSelect;
use Capell\Admin\Filament\Components\Forms\Page\SettingsSchema;
use Capell\Admin\Filament\Components\Forms\Page\TitleWithSlugInput;
use Capell\Admin\Filament\Components\Forms\Page\TranslationsRepeater;
use Capell\Admin\Filament\Components\Forms\PublishDatesGrid;
use Capell\Admin\Filament\Components\Forms\PublishSchema;
use Capell\Admin\Filament\Components\Forms\RepeaterTabs;
use Capell\Admin\Filament\Concerns\HasConfigurator;
use Capell\Admin\Filament\Concerns\HasDefaultRelationManagers;
use Capell\Admin\Filament\Livewire\PageScratchDraftPanel;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\RelationManagers\UrlsRelationManager;
use Capell\Admin\Support\Configurators\ConfiguratorResolver;
use Capell\Admin\Support\Schemas\AdminSchemaExtensionPipeline;
use Capell\Core\Enums\BlueprintGroupEnum;
use Capell\Core\Enums\PageTypeEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;
use ReflectionProperty;
use UnhandledMatchError;

class DefaultPageConfigurator implements ConfiguratorInterface, ProvidesRelationManagers
{
    use HasConfigurator;
    use HasDefaultRelationManagers {
        HasDefaultRelationManagers::relationManagers as protected baseRelationManagers;
    }

    /** Shared with extensions that add their own SEO settings tab. */
    public const string SEO_SETTINGS_TAB_KEY = 'seo-settings';

    protected static ConfiguratorTypeEnumInterface $configuratorType = ConfiguratorTypeEnum::Page;

    protected bool $hasCreatePageSchema = true;

    /** @return array<int, mixed> */
    #[Override]
    public static function relationManagers(Model $record): array
    {
        $relationManagers = $record instanceof Page ? static::baseRelationManagers($record) : [];

        return resolve(AdminSchemaExtensionPipeline::class)
            ->pageRelationManagers($record, $relationManagers);
    }

    /** @return iterable<int, PageSchemaExtender> */
    public static function getExtenders(): iterable
    {
        return app()->tagged(PageSchemaExtender::TAG);
    }

    /** @return array<int, mixed> */
    public function make(Schema $schema): array
    {
        return match ($this->operation($schema)) {
            'create', 'createOption', 'replicate' => $this->getCreateFormSchema($schema),
            'edit' => $this->getEditFormSchema($schema),
            'editOption' => $this->getEditOptionFormSchema($schema),
            default => throw new UnhandledMatchError('Unsupported page schema operation.'),
        };
    }

    protected function operation(Schema $schema): string
    {
        return $this->context->operation ?? $schema->getOperation();
    }

    /**
     * Tagged component replacers: callables (Schema,array)->array used to replace or modify component arrays.
     * Tag name: 'capell-admin:schema-component-replacers:page'
     *
     * @return iterable<int, mixed>
     */
    protected function getComponentReplacers(): iterable
    {
        return app()->tagged('capell-admin:schema-component-replacers:page');
    }

    /**
     * @param  array<int, mixed>  $components
     * @return array<int, mixed>
     */
    protected function applyReplacers(Schema $schema, array $components): array
    {
        foreach ($this->getComponentReplacers() as $replacer) {
            if (is_callable($replacer)) {
                $components = (array) $replacer($schema, $components);
            }
        }

        return $components;
    }

    protected function getContentEditor(Schema $schema): Component
    {
        // Prefer the page's effective content structure (override-aware) over
        // the raw blueprint default — a per-page mode override needs to route
        // to the matching editor.
        $record = $schema->getRecord();
        if ($record instanceof Page) {
            return ContentEditor::make(structure: $record->content_structure);
        }

        $type = $this->resolveBlueprintForSchema($schema);

        return ContentEditor::make(structure: $type?->content_structure);
    }

    protected function resolveBlueprintForSchema(Schema $schema): ?Blueprint
    {
        $record = $schema->getRecord();

        if ($record instanceof Model && $record->relationLoaded('blueprint')) {
            $relation = $record->getRelation('blueprint');
            $type = $relation instanceof Blueprint ? $relation : null;
        } elseif (filled($this->context?->typeKey)) {
            $type = resolve(ConfiguratorResolver::class)->resolveTypeByKey(
                $this->context->typeKey,
                ConfiguratorTypeEnum::Page,
                $this->context->resourceName,
            );
        } else {
            $type = Page::getDefaultType($this->context?->resourceName);
        }

        return $type;
    }

    /**
     * @return list<string>|string|null
     */
    protected function blueprintImageSourcePolicy(Schema $schema, string $field): string|array|null
    {
        $policy = data_get($this->resolveBlueprintForSchema($schema)?->admin, 'image_source_policy.' . $field);

        if (is_string($policy)) {
            return $policy;
        }

        if (is_array($policy)) {
            return array_values(array_filter($policy, is_string(...)));
        }

        return null;
    }

    /** @return array<int, mixed> */
    protected function getCreateFormSchema(Schema $schema): array
    {
        return [
            ...($this->hasCreatePageSchema ? CreatePageSchema::make($schema, $this->context) : []),
            $this->getTranslationFormSchema($schema),
            Section::make()
                ->columns()
                ->columnSpanFull()
                ->heading(__('capell-admin::form.publish_setup'))
                ->description($this->operation($schema) === 'create'
                    ? __('capell-admin::generic.publish_setup_description')
                    : __('capell-admin::generic.publish_option_setup_description'))
                ->schema($this->getCreateExtraFor($schema))
                ->contained(in_array($this->operation($schema), ['create', 'edit'], true)),
        ];
    }

    /** @return array<int, mixed> */
    protected function getCreateExtraFor(Schema $schema): array
    {
        return [
            Group::make([
                LayoutSelect::make('layout_id')
                    ->helperText(__('capell-admin::generic.page_layout_select_info'))
                    ->reactive()
                    ->modifyQueryUsing(
                        fn (Builder $query, Get $get): Builder => $query->when(
                            $get('system_pages'),
                            fn (Builder $query): Builder => $query->where(
                                fn (Builder $query) => $query->where('group', '!=', BlueprintGroupEnum::System->value)
                                    ->orWhereNull('group'),
                            ),
                        ),
                    ),
            ]),
            PublishSchema::make($schema),
        ];
    }

    /** @return array<int, mixed> */
    protected function getEditFormSchema(Schema $schema): array
    {
        $isFocusedSystemPage = $this->isFocusedSystemPage($schema);
        $tabs = $this->applyReplacers($schema, $this->getTabs($schema));

        if ($isFocusedSystemPage) {
            return [
                FixedWidthSidebar::make()
                    ->mainSchema([
                        $this->getTranslationFormSchema($schema),
                        $this->webAddressSection($schema),
                    ])
                    ->sidebarSchema([
                        $this->publishPanel($schema),
                        Section::make(__('capell-admin::generic.settings'))
                            ->gridContainer()
                            ->columns(['@md' => 2])
                            ->schema([
                                ...SettingsSchema::make(
                                    $schema,
                                    withLayout: false,
                                    withParent: false,
                                    withType: false,
                                ),
                            ]),
                        $this->scratchDraftPanel($schema),
                    ]),
            ];
        }

        return [
            FixedWidthSidebar::make()
                ->mainSchema([
                    Tabs::make()
                        ->columnSpanFull()
                        ->tabs([
                            Tab::make(__('capell-admin::tab.content'))
                                ->schema([
                                    // The Content tab is already a card, so the
                                    // language tabs sit in it without a second frame.
                                    $this->getTranslationFormSchema($schema)->contained(false),
                                ]),
                            ...$this->mainColumnTabs($schema, $tabs),
                        ]),
                ])
                ->sidebarSchema([
                    $this->publishPanel($schema),
                    Section::make()
                        ->compact()
                        ->schema([
                            ...SettingsSchema::pageContext($schema),
                            SettingsSchema::templateField($schema),
                            $this->featuredImageField($schema),
                        ]),
                    $this->scratchDraftPanel($schema),
                ]),
        ];
    }

    /**
     * Layout and Advanced tabs, merged with tabs that extensions add. An
     * extension's own Layout tab keeps its content and gains the layout select.
     *
     * @param  array<int, mixed>  $extensionTabs
     * @return array<int, mixed>
     */
    protected function mainColumnTabs(Schema $schema, array $extensionTabs): array
    {
        $layoutLabel = __('capell-admin::tab.layout');
        $layoutSelect = LayoutSelect::make('layout_id')->reactive();
        $hasLayoutTab = false;

        foreach ($extensionTabs as $tab) {
            if (! $tab instanceof Tab) {
                continue;
            }

            if ($tab->getLabel() !== $layoutLabel) {
                continue;
            }

            $children = $tab->getDefaultChildComponents();

            if (is_array($children)) {
                // The select must stay reachable while no layout is chosen, but the
                // extension's editor needs a layout, so only its content waits for one.
                $tab->visible(true)->schema([
                    $layoutSelect,
                    Group::make($children)
                        ->columnSpanFull()
                        ->visible(static fn (Get $get): bool => filled($get('layout_id'))),
                ]);
                $hasLayoutTab = true;
            }

            break;
        }

        // The tab row keeps Content, Layout, SEO settings and Advanced. Any
        // other tab an extension adds (navigation, campaign, critical CSS)
        // becomes a collapsible section in Advanced, below the page's own settings.
        $mainTabs = [];
        $advancedTabs = [];

        foreach ($this->withWebAddressTab($schema, $extensionTabs) as $tab) {
            if ($tab instanceof Tab && $tab->getLabel() !== $layoutLabel && ! $this->hasOwnKey($tab, self::SEO_SETTINGS_TAB_KEY)) {
                $advancedTabs[] = $tab;

                continue;
            }

            $mainTabs[] = $tab;
        }

        $advancedSettings = [
            ...SettingsSchema::pageConfiguration($schema, withLayout: false, withType: false),
            ...$this->resolvePageSidebarComponents($schema),
        ];

        return [
            ...($hasLayoutTab ? [] : [
                Tab::make($layoutLabel)
                    ->schema([$layoutSelect]),
            ]),
            ...$mainTabs,
            Tab::make(__('capell-admin::tab.advanced'))
                ->columns(['default' => 1, '@lg' => 2])
                ->schema([
                    ...$advancedSettings,
                    ...array_map($this->advancedSection(...), $advancedTabs),
                ]),
        ];
    }

    /**
     * The page's web addresses, one per language, with the same create, edit and
     * delete actions and authorisation the URLs tab had.
     */
    protected function webAddressSection(Schema $schema): Section
    {
        // The schema is built before it is bound to the editor in some callers,
        // so the editor class is read when the section is evaluated.
        $pageClass = static fn (mixed $livewire): string => $livewire instanceof EditPage ? $livewire::class : EditPage::class;

        return Section::make(__('capell-admin::form.web_address'))
            ->description(__('capell-admin::form.web_address_description'))
            ->key('web-address')
            ->compact()
            ->columnSpanFull()
            ->visible(fn (?Model $record, mixed $livewire): bool => $record instanceof Page
                && UrlsRelationManager::canViewForRecord($record, $pageClass($livewire)))
            ->schema([
                Livewire::make(UrlsRelationManager::class, fn (?Model $record, mixed $livewire): array => [
                    'ownerRecord' => $record,
                    'pageClass' => $pageClass($livewire),
                ])
                    ->key('web-address-urls')
                    ->columnSpanFull(),
            ]);
    }

    /**
     * The WordPress-style publish panel, pinned to the top of the editor
     * sidebar. Replaces the old collapsible PublishSection form card; the panel
     * owns the publish lifecycle as a standalone Livewire component.
     */
    protected function publishPanel(Schema $schema): Livewire
    {
        $record = $schema->getRecord();

        return Livewire::make(PublishStatusPanel::class, [
            'recordClass' => Page::class,
            'recordId' => (int) ($record instanceof Model ? $record->getKey() : 0),
        ]);
    }

    protected function scratchDraftPanel(Schema $schema): Livewire
    {
        $record = $schema->getRecord();

        return Livewire::make(PageScratchDraftPanel::class, [
            'pageId' => (int) ($record instanceof Model ? $record->getKey() : 0),
            'currentContext' => $schema->getLivewire() instanceof EditPage
                ? $schema->getLivewire()->scratchDraftContext
                : null,
        ]);
    }

    protected function featuredImageField(?Schema $schema = null): Component
    {
        $field = ImageSourcePicker::make('image')
            ->sourceStatePath('meta.image_source');

        if ($schema instanceof Schema) {
            $field->imageSourcePolicy(blueprintSources: $this->blueprintImageSourcePolicy($schema, 'image'));
        }

        return $field;
    }

    /** @return array<int, mixed> */
    protected function getEditOptionFormSchema(Schema $schema): array
    {
        return [
            $this->getTranslationFormSchema($schema),
            Section::make(__('capell-admin::generic.settings'))
                ->compact()
                ->icon(Heroicon::OutlinedCog6Tooth)
                ->schema([
                    ...SettingsSchema::make(
                        $schema,
                        [
                            ImageSourcePicker::make('image')
                                ->sourceStatePath('meta.image_source')
                                ->imageSourcePolicy(blueprintSources: $this->blueprintImageSourcePolicy($schema, 'image')),
                        ],
                        pageGroup: $this->context->resourceName ?? 'page',
                    ),
                    // The editOption quick-edit modal can't host the full Livewire
                    // panel cleanly, so keep a slim inline publish-date field here.
                    PublishDatesGrid::getVisibleFromField(),
                ]),
        ];
    }

    protected function getTranslationFormSchema(Schema $schema): RepeaterTabs
    {
        if ($this->isFocusedSystemPage($schema)) {
            return TranslationsRepeater::make('translations')
                ->columnSpanFull()
                ->schema([
                    // Focused system forms still need the selected language when inserting a translation.
                    Hidden::make('language_id')->required(),
                    TextInput::make('title')
                        ->label(__('capell-admin::form.page_title'))
                        ->required()
                        ->maxLength(255),
                    $this->getContentEditor($schema),
                ])
                ->contained(fn (string $operation): bool => in_array($operation, ['create', 'edit'], true));
        }

        $components = [
            ...$this->resolveTranslationHookComponents($schema, PageTranslationSchemaHookEnum::BeforeTitle),
            TitleWithSlugInput::makeForContext($schema, $this->context),
            ...$this->resolveTranslationHookComponents($schema, PageTranslationSchemaHookEnum::AfterTitle),
            $this->getContentEditor($schema),
            ...$this->resolveTranslationHookComponents($schema, PageTranslationSchemaHookEnum::AfterContentEditor),
            Group::make()
                ->key('extra-content')
                ->statePath('meta')
                ->columns()
                ->columnSpanFull()
                ->schema([
                    Textarea::make('summary')
                        ->label(__('capell-admin::form.summary'))
                        ->rows(2)
                        ->maxLength(160)
                        ->columnSpanFull(),
                    TextInput::make('label')
                        ->label(__('capell-admin::form.label')),
                    CallToActionText::make('link_text'),
                ]),
            ...$this->resolveTranslationHookComponents($schema, PageTranslationSchemaHookEnum::AfterExtraContent),
            ...$this->resolveTranslationHookComponents($schema, PageTranslationSchemaHookEnum::BeforeSearchMeta),
            ...$this->getSearchMetaComponents(),
            ...$this->resolveTranslationHookComponents($schema, PageTranslationSchemaHookEnum::AfterSearchMeta),
        ];

        $components = $this->applyReplacers($schema, $components);

        return TranslationsRepeater::make('translations')
            ->columnSpanFull()
            ->schema($this->translationTabs($components))
            ->contained(fn (string $operation): bool => in_array($operation, ['create', 'edit'], true));
    }

    /**
     * Splits one language's fields into Content and SEO tabs. Search and
     * listing fields go to SEO; everything else, extension fields included,
     * stays in Content.
     *
     * @param  array<int, mixed>  $components
     * @return array<int, mixed>
     */
    protected function translationTabs(array $components): array
    {
        $seo = [];
        $content = [];

        foreach ($components as $component) {
            if ($component instanceof Component && in_array($component->getKey(isAbsolute: false), ['extra-content', 'search-meta'], true)) {
                $seo[] = $component;

                continue;
            }

            $content[] = $component;
        }

        return [
            Tabs::make()
                ->contained(false)
                ->columnSpanFull()
                ->tabs([
                    Tab::make(__('capell-admin::tab.content'))
                        ->schema($content),
                    Tab::make(__('capell-admin::tab.seo'))
                        ->schema($seo),
                ]),
        ];
    }

    /** @return array<int, mixed> */
    protected function resolveTranslationHookComponents(Schema $schema, PageTranslationSchemaHookEnum $hook): array
    {
        return resolve(AdminSchemaExtensionPipeline::class)->pageTranslationComponentsForHook($schema, $hook);
    }

    /**
     * @return array<int, Component>
     */
    protected function getSearchMetaComponents(): array
    {
        return [
            // The heading stays: extensions that replace inline SEO find this section by it.
            Section::make(__('capell-admin::tab.seo_settings'))
                ->key('search-meta')
                ->statePath('meta')
                ->compact()
                ->columns()
                ->columnSpanFull()
                ->schema([
                    TextInput::make('title')
                        ->label(__('capell-admin::form.meta_title.label'))
                        ->placeholder(':site')
                        ->maxLength(255),
                    TextInput::make('keywords')
                        ->label(__('capell-admin::form.meta_keywords.label'))
                        ->maxLength(255),
                    Textarea::make('description')
                        ->label(__('capell-admin::form.meta_description.label'))
                        ->rows(3)
                        ->maxLength(320)
                        ->columnSpanFull(),
                ]),
        ];
    }

    /** @return array<int, mixed> */
    protected function getTabs(Schema $schema): array
    {
        return $this->resolvePageTabs($schema, []);
    }

    /**
     * @param  array<int, mixed>  $tabs
     * @return array<int, mixed>
     */
    protected function resolvePageTabs(Schema $schema, array $tabs): array
    {
        return resolve(AdminSchemaExtensionPipeline::class)->pageTabs($schema, $tabs);
    }

    /**
     * @return array<int, Component>
     */
    protected function resolvePageSidebarComponents(Schema $schema): array
    {
        return resolve(AdminSchemaExtensionPipeline::class)->pageSidebarComponents($schema);
    }

    protected function isFocusedSystemPage(Schema $schema): bool
    {
        $record = $schema->getRecord();

        if (! $record instanceof Page) {
            return false;
        }

        $type = $record->getRelationValue('blueprint');

        if (! $type instanceof Blueprint) {
            return false;
        }

        return in_array($type->key, [
            PageTypeEnum::Maintenance->value,
            PageTypeEnum::NotFound->value,
        ], true);
    }

    /**
     * Web addresses are managed in the SEO settings tab. An extension's own SEO
     * settings tab (same key) keeps its content and gains the Web address
     * section; otherwise Core adds the tab. Every page configurator's tabs go
     * through this, so no page type loses its web addresses.
     *
     * @param  array<int, mixed>  $tabs
     * @return array<int, mixed>
     */
    protected function withWebAddressTab(Schema $schema, array $tabs): array
    {
        $webAddress = $this->webAddressSection($schema);

        foreach ($tabs as $tab) {
            if (! $tab instanceof Tab) {
                continue;
            }

            if (! $this->hasOwnKey($tab, self::SEO_SETTINGS_TAB_KEY)) {
                continue;
            }

            $children = $tab->getDefaultChildComponents();

            if (is_array($children)) {
                $tab->schema([...$children, $webAddress]);

                return $tabs;
            }
        }

        return [
            ...$tabs,
            Tab::make(__('capell-admin::tab.seo_settings'))
                ->key(self::SEO_SETTINGS_TAB_KEY)
                ->schema([$webAddress]),
        ];
    }

    /**
     * Reads the key a tab was given. getKey() falls back to the state path, which
     * needs the tab's container, and extension tabs are not in one yet.
     */
    private function hasOwnKey(Tab $tab, string $key): bool
    {
        return new ReflectionProperty($tab, 'key')->getValue($tab) === $key;
    }

    /**
     * An extension tab as a section with the same fields, state path, columns,
     * icon and visibility. A tab's generated key is not carried over: it is
     * not inherited by the tab's fields, so their keys stay the same.
     */
    private function advancedSection(Tab $tab): Section
    {
        $children = $tab->getDefaultChildComponents();

        $section = Section::make($tab->getLabel())
            ->collapsible()
            ->collapsed()
            ->compact()
            ->columnSpanFull()
            ->schema(is_array($children) ? $children : []);

        foreach (['statePath', 'columns', 'icon', 'isHidden', 'isVisible'] as $property) {
            new ReflectionProperty($section, $property)->setValue($section, new ReflectionProperty($tab, $property)->getValue($tab));
        }

        $key = new ReflectionProperty($tab, 'key')->getValue($tab);

        if (is_string($key)) {
            $section->key($key, isInheritable: new ReflectionProperty($tab, 'isKeyInheritable')->getValue($tab));
        }

        return $section;
    }
}
