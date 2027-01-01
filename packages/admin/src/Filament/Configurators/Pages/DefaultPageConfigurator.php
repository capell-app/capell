<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Configurators\Pages;

use Capell\Admin\Contracts\ConfiguratorInterface;
use Capell\Admin\Contracts\Configurators\ProvidesRelationManagers;
use Capell\Admin\Contracts\ConfiguratorTypeEnumInterface;
use Capell\Admin\Contracts\Extenders\PageSchemaExtender;
use Capell\Admin\Contracts\Pages\PageWordsEditor;
use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Enums\PageTranslationSchemaHookEnum;
use Capell\Admin\Filament\Components\Forms\CallToActionText;
use Capell\Admin\Filament\Components\Forms\FixedWidthSidebar;
use Capell\Admin\Filament\Components\Forms\ImageSourcePicker;
use Capell\Admin\Filament\Components\Forms\KeepsUnshownValues;
use Capell\Admin\Filament\Components\Forms\Page\ContentEditor;
use Capell\Admin\Filament\Components\Forms\Page\CreatePageSchema;
use Capell\Admin\Filament\Components\Forms\Page\LayoutSelect;
use Capell\Admin\Filament\Components\Forms\Page\SettingsSchema;
use Capell\Admin\Filament\Components\Forms\Page\SiteSelect;
use Capell\Admin\Filament\Components\Forms\Page\TextBoxesFold;
use Capell\Admin\Filament\Components\Forms\Page\TitleWithSlugInput;
use Capell\Admin\Filament\Components\Forms\Page\TranslationsRepeater;
use Capell\Admin\Filament\Components\Forms\PublishDatesGrid;
use Capell\Admin\Filament\Components\Forms\PublishSchema;
use Capell\Admin\Filament\Components\Forms\RepeaterTabs;
use Capell\Admin\Filament\Components\Forms\TranslatedFields;
use Capell\Admin\Filament\Concerns\HasConfigurator;
use Capell\Admin\Filament\Concerns\HasDefaultRelationManagers;
use Capell\Admin\Filament\Livewire\PageScratchDraftPanel;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\RelationManagers\UrlsRelationManager;
use Capell\Admin\Support\Configurators\ConfiguratorResolver;
use Capell\Admin\Support\Schemas\AdminSchemaExtensionPipeline;
use Capell\Core\Enums\BlueprintGroupEnum;
use Capell\Core\Enums\PageEditingMode;
use Capell\Core\Enums\PageTypeEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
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

    /** The tab row below the page's content. */
    public const string SECTIONS_TABS_KEY = 'page-sections';

    /** The word in a page form's address that names the tab to open below the content. */
    public const string SECTION_QUERY_KEY = 'part';

    /** Shared with extensions that add their own SEO settings tab. */
    public const string SEO_SETTINGS_TAB_KEY = 'seo-settings';

    /**
     * An extension tab whose key starts with this shows as a section of the Layout tab, for
     * settings about how the page looks (the hero, for example).
     */
    public const string LAYOUT_SECTION_KEY_PREFIX = 'layout-section-';

    /** An extension tab with this key, for the menus a page is in, stays a tab of its own. */
    public const string MENUS_TAB_KEY = 'page-menus';

    /** The order, other extension tabs and Sub-pages show in this tab. */
    public const string ADVANCED_TAB_KEY = 'page-advanced';

    protected static ConfiguratorTypeEnumInterface $configuratorType = ConfiguratorTypeEnum::Page;

    protected bool $hasCreatePageSchema = true;

    /** @return array<int, mixed> */
    #[Override]
    public static function relationManagers(Model $record): array
    {
        // Sub-pages renders as a section below the page's content (see
        // relationSections()), so only managers extensions add are listed here.
        return resolve(AdminSchemaExtensionPipeline::class)
            ->pageRelationManagers($record, []);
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
            // Read when the form renders, so a saved change to the stored value shows at once.
            return ContentEditor::make(structure: $record->content_structure)
                ->hidden(static fn (): bool => ! PageEditingMode::forPage($record)->showsBody());
        }

        $type = $this->resolveBlueprintForSchema($schema);

        return ContentEditor::make(structure: $type?->content_structure)
            ->hidden(! PageEditingMode::forBlueprint($type)->showsBody());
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
                                    withOrder: false,
                                ),
                            ]),
                        $this->scratchDraftPanel($schema),
                    ]),
            ];
        }

        [$content, $searchAndSharing] = $this->translationComponentGroups($schema);

        return [
            FixedWidthSidebar::make()
                ->mainSchema([
                    // The page's content comes first, with nothing above it.
                    $this->translationsRepeater($content),
                    // The rest of the page sits below the content, out of the way.
                    Tabs::make()
                        // Not inherited, so field keys and hint action paths stay the same.
                        ->key(self::SECTIONS_TABS_KEY, isInheritable: false)
                        // An address can open one of them: ?part=seo-settings#page-sections.
                        ->id(self::SECTIONS_TABS_KEY)
                        ->persistTabInQueryString(self::SECTION_QUERY_KEY)
                        // What stands above grows while it loads, so the place is held until the person does something.
                        ->extraAttributes([
                            'style' => 'scroll-margin-top: 5rem',
                            'x-init' => <<<'JS'
                                if (window.location.hash === '#' + $el.id) {
                                    const held = new ResizeObserver(() => $el.scrollIntoView({ block: 'start' }))
                                    const letGo = () => held.disconnect()
                                    held.observe(document.body);
                                    ['wheel', 'touchstart', 'pointerdown', 'keydown'].forEach((name) => window.addEventListener(name, letGo, { once: true, passive: true }))
                                    setTimeout(letGo, 5000)
                                }
                                JS,
                        ])
                        ->columnSpanFull()
                        ->tabs($this->sectionTabs($schema, $tabs, $searchAndSharing)),
                ])
                ->sidebarSchema([
                    $this->publishPanel($schema),
                    Section::make()
                        ->compact()
                        ->schema([
                            SettingsSchema::nameField(),
                            ...SettingsSchema::pageContext($schema),
                            SettingsSchema::templateField($schema),
                            SiteSelect::make(),
                            $this->featuredImageField($schema),
                            ...$this->resolvePageSidebarComponents($schema),
                        ]),
                    $this->scratchDraftPanel($schema),
                ]),
        ];
    }

    /**
     * The tabs below the page's content: Layout, SEO settings, Menus when an
     * extension fills it (MENUS_TAB_KEY), and Advanced. An extension's own Layout
     * tab keeps its content and gains the layout select; an extension tab keyed
     * with LAYOUT_SECTION_KEY_PREFIX becomes a section of Layout. Advanced starts
     * with the page's order; every other extension tab, then Sub-pages, becomes a
     * section of it, so the row never grows past these four.
     *
     * Each language's search and sharing fields open the SEO settings tab, and
     * follow the language chosen in the content above.
     *
     * @param  array<int, mixed>  $extensionTabs
     * @param  array<int, Component>  $searchAndSharing
     * @return array<int, mixed>
     */
    protected function sectionTabs(Schema $schema, array $extensionTabs, array $searchAndSharing = []): array
    {
        $layoutLabel = __('capell-admin::tab.layout');
        $layoutSelect = LayoutSelect::make('layout_id')->reactive();
        $layoutFields = [$layoutSelect];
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
                    ...$layoutFields,
                    Group::make($children)
                        ->columnSpanFull()
                        // With nothing in it to show, it would leave an empty row in the form.
                        ->visible(static fn (Get $get, Group $component): bool => filled($get('layout_id'))
                            && ($component->getChildSchema()?->getComponents() ?? []) !== []),
                ]);
                $hasLayoutTab = true;
            }

            break;
        }

        $layoutTab = null;
        $seoTabs = [];
        $menusTabs = [];
        $layoutSections = [];
        $advancedSections = [];

        foreach ($this->withWebAddressTab($schema, $extensionTabs) as $tab) {
            // A component an extension adds that is not a tab still shows, in Advanced.
            if (! $tab instanceof Tab) {
                if ($tab instanceof Component) {
                    $advancedSections[] = $tab;
                }

                continue;
            }

            match (true) {
                $hasLayoutTab && ! $layoutTab instanceof Tab && $tab->getLabel() === $layoutLabel => $layoutTab = $tab,
                $this->hasOwnKey($tab, self::SEO_SETTINGS_TAB_KEY) => $seoTabs[] = $this->withSearchAndSharing($tab, $searchAndSharing),
                $this->hasOwnKey($tab, self::MENUS_TAB_KEY) => $menusTabs[] = $tab,
                str_starts_with($this->ownKey($tab) ?? '', self::LAYOUT_SECTION_KEY_PREFIX) => $layoutSections[] = $this->tabAsSection($schema, $tab),
                default => $advancedSections[] = $this->tabAsSection($schema, $tab),
            };
        }

        $layoutTab ??= Tab::make($layoutLabel)->schema($layoutFields);

        if ($layoutSections !== []) {
            $children = $layoutTab->getDefaultChildComponents();
            $layoutTab->schema([...(is_array($children) ? $children : []), ...$layoutSections]);
        }

        return [
            $layoutTab,
            ...$seoTabs,
            ...$menusTabs,
            Tab::make(__('capell-admin::tab.advanced'))
                // Not inherited, as a Tab's default key is not, so the fields moved in keep their keys.
                ->key(self::ADVANCED_TAB_KEY, isInheritable: false)
                ->schema([
                    SettingsSchema::orderField()
                        ->label(__('capell-admin::page_order.label'))
                        ->helperText(__('capell-admin::page_order.helper')),
                    ...$advancedSections,
                    ...$this->relationSections($schema),
                ]),
        ];
    }

    /**
     * Shows an extension's tab as a section with the same heading, key, state path, columns and
     * visibility, so its fields keep their paths and conditions. The tab decides its own
     * visibility, evaluated in the section's place in the form.
     */
    protected function tabAsSection(Schema $schema, Tab $tab): Section
    {
        // Its columns are read through the form, until the section's own place takes over below.
        $tab->container($schema);
        $children = $tab->getDefaultChildComponents();

        return Section::make($tab->getLabel())
            // Only a key the extension set: a tab's default key is a closure typed for Tab.
            ->key($this->ownKey($tab), $tab->isKeyInheritable())
            ->statePath($tab->getStatePath(isAbsolute: false))
            ->columns($tab->getColumns())
            ->hidden(static fn (Section $component): bool => $tab->container($component->getContainer())->isHidden())
            ->compact()
            ->columnSpanFull()
            ->schema(is_array($children) ? $children : []);
    }

    /**
     * Sub-pages, as the last section of the Advanced tab. It shows on every page,
     * with Add sub-page when it has none.
     *
     * @return array<int, Section>
     */
    protected function relationSections(Schema $schema): array
    {
        $record = $schema->getRecord();
        $livewire = $schema->getLivewire();

        if (! $record instanceof Page || ! $livewire instanceof EditPage) {
            return [];
        }

        $tabs = [];

        foreach (static::baseRelationManagers($record) as $relationManager) {
            if (! is_string($relationManager)) {
                continue;
            }

            if (! is_subclass_of($relationManager, RelationManager::class)) {
                continue;
            }

            if (! $relationManager::canViewForRecord($record, $livewire::class)) {
                continue;
            }

            $tabs[] = Section::make($relationManager::getTitle($record, $livewire::class))
                ->key('page-relation-' . $relationManager::getRelationshipName())
                ->compact()
                ->columnSpanFull()
                ->schema([
                    Livewire::make($relationManager, [
                        'ownerRecord' => $record,
                        'pageClass' => $livewire::class,
                    ])
                        ->key('page-relation-manager-' . $relationManager::getRelationshipName())
                        ->columnSpanFull(),
                ]);
        }

        return $tabs;
    }

    /**
     * The page's web addresses, one per language, with the same create, edit and
     * delete actions and authorisation the URLs tab had.
     */
    protected function webAddressSection(Schema $schema, bool $contained = true): Section
    {
        // The schema is built before it is bound to the editor in some callers,
        // so the editor class is read when the section is evaluated.
        $pageClass = static fn (mixed $livewire): string => $livewire instanceof EditPage ? $livewire::class : EditPage::class;

        return Section::make(__('capell-admin::form.web_address'))
            ->description(__('capell-admin::form.web_address_description'))
            ->key('web-address')
            ->compact()
            // Inside the SEO settings tab the tab is the card, so no second frame.
            ->contained($contained)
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
        ])
            // A page in the bin has nothing to publish: it is restored first. The panel does not find it.
            ->visible(static fn (?Model $record): bool => ! $record instanceof Model || ! method_exists($record, 'trashed') || ! $record->trashed());
    }

    /** The page editor asks above its form, where it is seen on a phone too. This stays for an editor of another kind. */
    protected function scratchDraftPanel(Schema $schema): Livewire
    {
        $record = $schema->getRecord();

        return Livewire::make(PageScratchDraftPanel::class, [
            'pageId' => (int) ($record instanceof Model ? $record->getKey() : 0),
            'recordClass' => $record instanceof Model ? $record::class : Page::class,
            'currentContext' => $schema->getLivewire() instanceof EditPage
                ? $schema->getLivewire()->scratchDraftContext
                : null,
        ])->hidden($schema->getLivewire() instanceof EditPage);
    }

    protected function featuredImageField(?Schema $schema = null): Component
    {
        $field = ImageSourcePicker::make('image')
            ->sourceStatePath('meta.image_source')
            ->choosesFromMedia($schema instanceof Schema && is_a((string) $schema->getModel(), Page::class, true))
            ->compact();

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
                                ->choosesFromMedia(is_a((string) $schema->getModel(), Page::class, true))
                                ->imageSourcePolicy(blueprintSources: $this->blueprintImageSourcePolicy($schema, 'image')),
                        ],
                        pageGroup: $this->context->resourceName ?? 'page',
                    ),
                    // The editOption quick-edit modal can't host the full Livewire
                    // panel cleanly, so keep a slim inline publish-date field here.
                    PublishDatesGrid::getVisibleFromField(),
                ]),
            // Saving replaces the page's whole `meta`, and this form shows only a part of it.
            KeepsUnshownValues::make(),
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
                        ->rules(['max:255']),
                    $this->getContentEditor($schema),
                ])
                ->contained(fn (string $operation): bool => in_array($operation, ['create', 'edit'], true));
        }

        [$content, $searchAndSharing] = $this->translationComponentGroups($schema);

        return $this->translationsRepeater([...$content, ...$searchAndSharing]);
    }

    /**
     * One language's fields, split into the content and the search and sharing
     * fields. Replacers see both together, as they always have; anything a
     * replacer adds goes with search and sharing.
     *
     * @return array{0: array<int, mixed>, 1: array<int, Component>}
     */
    protected function translationComponentGroups(Schema $schema): array
    {
        $textBoxes = [
            ...$this->resolveTranslationHookComponents($schema, PageTranslationSchemaHookEnum::AfterTitle),
            $this->getContentEditor($schema),
        ];
        $content = [
            ...$this->resolveTranslationHookComponents($schema, PageTranslationSchemaHookEnum::BeforeTitle),
            TitleWithSlugInput::makeForContext($schema, $this->context),
            ...$textBoxes,
            ...$this->resolveTranslationHookComponents($schema, PageTranslationSchemaHookEnum::AfterContentEditor),
        ];

        $searchAndSharing = [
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

        [$content, $searchAndSharing] = $this->splitTranslationComponents($schema, $content, $searchAndSharing);

        return [$this->foldTextBoxes($schema, $content, $textBoxes), $searchAndSharing];
    }

    /**
     * On a page whose words are in a package's editor, one line that says so stands in place of the
     * page's text boxes, which wait closed below it.
     *
     * @param  array<int, mixed>  $content
     * @param  array<int, mixed>  $textBoxes
     * @return array<int, mixed>
     */
    protected function foldTextBoxes(Schema $schema, array $content, array $textBoxes): array
    {
        // Asked for directly: getLivewire() fails on a form that is built without a page, as a package may do to read its fields.
        $livewire = new ReflectionProperty(Schema::class, 'livewire')->getValue($schema);
        $editor = $livewire instanceof EditPage ? $livewire->wordsEditor() : null;

        if (! $editor?->provider instanceof PageWordsEditor) {
            return $content;
        }

        $folded = array_filter($content, static fn (mixed $component): bool => in_array($component, $textBoxes, true));

        if ($folded === []) {
            return $content;
        }

        $place = array_key_first($folded);
        $rest = array_diff_key($content, $folded);
        $rest[$place] = TextBoxesFold::around($folded, $editor->provider, $editor->url);
        ksort($rest);

        return array_values($rest);
    }

    /**
     * Runs the replacers over one language's fields together, then puts each
     * back with the content or with search and sharing.
     *
     * @param  array<int, mixed>  $content
     * @param  array<int, mixed>  $searchAndSharing
     * @return array{0: array<int, mixed>, 1: array<int, Component>}
     */
    protected function splitTranslationComponents(Schema $schema, array $content, array $searchAndSharing): array
    {
        $contentIds = array_map(spl_object_id(...), array_filter($content, is_object(...)));
        $groups = [[], []];

        foreach ($this->applyReplacers($schema, [...$content, ...$searchAndSharing]) as $component) {
            if (is_object($component) && in_array(spl_object_id($component), $contentIds, true)) {
                $groups[0][] = $component;
            } elseif ($component instanceof Component) {
                $groups[1][] = $component;
            }
        }

        return $groups;
    }

    /** @param  array<int, mixed>  $components */
    protected function translationsRepeater(array $components): TranslationsRepeater
    {
        return TranslationsRepeater::make('translations')
            ->columnSpanFull()
            ->schema($components)
            ->contained(fn (string $operation): bool => in_array($operation, ['create', 'edit'], true));
    }

    /**
     * The SEO settings tab with each language's search and sharing fields first.
     *
     * @param  array<int, Component>  $searchAndSharing
     */
    protected function withSearchAndSharing(Tab $tab, array $searchAndSharing): Tab
    {
        $children = $tab->getDefaultChildComponents();

        if ($searchAndSharing === [] || ! is_array($children)) {
            return $tab;
        }

        return $tab->schema([
            TranslatedFields::for('')
                ->key('search-and-sharing')
                ->fields(array_map($this->withoutSeoHeading(...), $searchAndSharing)),
            ...$children,
        ]);
    }

    /**
     * The search fields keep their SEO settings section while replacers look
     * for it; inside the SEO settings tab the same fields sit without a second
     * heading and card.
     */
    protected function withoutSeoHeading(Component $component): Component
    {
        if (! $component instanceof Section || $component->getKey(isAbsolute: false) !== 'search-meta') {
            return $component;
        }

        $children = $component->getDefaultChildComponents();

        return Group::make(is_array($children) ? $children : [])
            ->key('search-meta')
            ->statePath('meta')
            ->columns()
            ->columnSpanFull();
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
                        ->helperText(__('capell-admin::form.meta_title.empty_helper'))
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
        $webAddress = $this->webAddressSection($schema, contained: false);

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
        return $this->ownKey($tab) === $key;
    }

    private function ownKey(Tab $tab): ?string
    {
        $key = new ReflectionProperty($tab, 'key')->getValue($tab);

        return is_string($key) ? $key : null;
    }
}
