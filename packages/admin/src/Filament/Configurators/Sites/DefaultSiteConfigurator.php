<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Configurators\Sites;

use Capell\Admin\Actions\Dashboard\ResolveDashboardSiteTimezoneAction;
use Capell\Admin\Contracts\ConfiguratorInterface;
use Capell\Admin\Contracts\ConfiguratorTypeEnumInterface;
use Capell\Admin\Contracts\Extenders\SiteSchemaExtender;
use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Enums\PageTranslationSchemaHookEnum;
use Capell\Admin\Enums\SchemaExtenderEnum;
use Capell\Admin\Enums\SiteCreateWizardHookEnum;
use Capell\Admin\Filament\Components\Forms\FixedWidthSidebar;
use Capell\Admin\Filament\Components\Forms\ImageIconUpload;
use Capell\Admin\Filament\Components\Forms\MediaLibraryFileUpload;
use Capell\Admin\Filament\Components\Forms\PageSelect;
use Capell\Admin\Filament\Components\Forms\Site\DefaultPagesCheckboxList;
use Capell\Admin\Filament\Components\Forms\Site\DomainsRepeater;
use Capell\Admin\Filament\Components\Forms\Site\DomainsSchema;
use Capell\Admin\Filament\Components\Forms\Site\FooterLineInput;
use Capell\Admin\Filament\Components\Forms\Site\LanguageSelect;
use Capell\Admin\Filament\Components\Forms\Site\LanguagesSchema;
use Capell\Admin\Filament\Components\Forms\Site\SettingsSchema;
use Capell\Admin\Filament\Components\Forms\Site\SiteTranslationsRepeater;
use Capell\Admin\Filament\Components\Forms\Site\StandardVideoSchema;
use Capell\Admin\Filament\Components\Forms\Site\Wizard\DetailsStep;
use Capell\Admin\Filament\Components\Forms\SiteSelect;
use Capell\Admin\Filament\Components\Forms\SocialIcons;
use Capell\Admin\Filament\Components\Forms\TranslationLanguageSelect;
use Capell\Admin\Filament\Concerns\HasConfigurator;
use Capell\Admin\Support\Schemas\AdminSchemaExtensionPipeline;
use Capell\Core\Enums\PackageRole;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\CapellCoreHelper;
use Capell\Core\Support\Packages\PackageRoleResolver;
use Capell\Core\Support\Permissions\SiteAccess;
use DateTimeZone;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Enums\GridDirection;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class DefaultSiteConfigurator implements ConfiguratorInterface
{
    use HasConfigurator;

    /** The tabs of a site's page. An extension adds its own with SiteSchemaExtender::extendTabs(). */
    public const string TABS_KEY = 'site-sections';

    protected static ConfiguratorTypeEnumInterface $configuratorType = ConfiguratorTypeEnum::Site;

    /** @return array<int, mixed> */
    public static function relationManagers(Model $record): array
    {
        return resolve(AdminSchemaExtensionPipeline::class)
            ->siteRelationManagers($record, []);
    }

    /** @return iterable<int, SiteSchemaExtender> */
    public static function getExtenders(): iterable
    {
        return app()->tagged(SchemaExtenderEnum::Site->value);
    }

    /** @return array<int, mixed> */
    public function make(Schema $schema): array
    {
        return match ($schema->getOperation()) {
            'create', 'createOption', 'replicate' => $this->getCreateFormSchema($schema),
            default => $this->getEditFormSchema($schema),
        };
    }

    /** @return array<int, mixed> */
    protected function getCreateFormSchema(Schema $schema): array
    {
        return [
            Wizard::make([
                $this->makeDetailsStep($schema),
                $this->makeDomainsStep(),
                $this->makePagesStep(),
            ])
                ->extraAttributes([
                    'class' => 'minimal-wizard',
                ])
                ->columnSpanFull()
                ->submitAction($this->getSubmitFormAction())
                ->contained(in_array($schema->getOperation(), ['create', 'edit'], true)),
        ];
    }

    /** @return array<int, mixed> */
    protected function getEditFormSchema(Schema $schema): array
    {
        return [
            FixedWidthSidebar::make()
                ->mainSchema([
                    Tabs::make()
                        // Not inherited, so field keys and hint action paths stay the same.
                        ->key(self::TABS_KEY, isInheritable: false)
                        ->columnSpanFull()
                        ->tabs(resolve(AdminSchemaExtensionPipeline::class)->siteTabs($schema, [
                            $this->makeSiteContentTab($schema),
                            $this->makeSiteContactTab($schema),
                            $this->makeSiteBrandTab(),
                        ])),
                ])
                ->sidebarSchema([
                    $this->makeSiteSettingsSection($schema),
                ]),
        ];
    }

    protected function getSubmitFormAction(): Action
    {
        return Action::make('create')
            ->label(__('filament-panels::resources/pages/create-record.form.actions.create.label'))
            ->submit('create')
            ->keyBindings(['mod+s']);
    }

    /**
     * The package that declares the site-social-fields role owns the social fields, so these
     * built-in ones step aside when it is installed.
     */
    private static function siteSocialFieldsOwnedByPackage(): bool
    {
        return resolve(PackageRoleResolver::class)->hasInstalledPackageWithRole(PackageRole::SiteSocialFields);
    }

    private function hasNoLanguage(Get $get): bool
    {
        return blank($get('../../language_id'));
    }

    /** The settings beside the tabs: what decides whether and how the site is served. */
    private function makeSiteSettingsSection(Schema $schema): Section
    {
        return Section::make()
            ->compact()
            ->schema([
                SettingsSchema::statusToggle(),
                ...SettingsSchema::make(
                    $schema,
                    components: [
                        LanguageSelect::make('language_id'),
                        $this->makeTimeZone(),
                        $this->makeRequiredTranslations(),
                        $this->makeRelatedSites(),
                        SettingsSchema::orderInput(),
                    ],
                    withOrderAndStatus: false,
                ),
            ]);
    }

    private function makeDetailsStep(Schema $schema): Step
    {
        return DetailsStep::make('details')
            ->columns()
            ->schema(
                SettingsSchema::make(
                    $schema,
                    LanguagesSchema::make(),
                    withOrderAndStatus: false,
                ),
            );
    }

    private function makeDomainsStep(): Step
    {
        return Step::make(__('capell-admin::tab.domains'))
            ->description(__('capell-admin::generic.site_domains_description'))
            ->schema([
                DomainsRepeater::make()
                    ->relationship('siteDomains')
                    ->schema(DomainsSchema::make()),
            ]);
    }

    private function makePagesStep(): Step
    {
        return Step::make(__('capell-admin::tab.pages'))
            ->description(__('capell-admin::generic.create_default_pages'))
            ->schema([
                Section::make(__('capell-admin::form.setup_pages'))
                    ->description(__('capell-admin::generic.setup_pages_info'))
                    ->compact()
                    ->schema([
                        DefaultPagesCheckboxList::make('auto_create_pages')
                            ->label(__('capell-admin::form.default_pages'))
                            ->helperText(__('capell-admin::generic.default_pages_helper'))
                            ->dehydrated(false)
                            ->columns(['md' => 2, 'default' => 1, 'lg' => 3, 'xl' => 4])
                            ->columnSpanFull(),
                        Repeater::make('pages')
                            ->label(__('capell-admin::form.pages'))
                            ->helperText(__('capell-admin::generic.custom_pages_helper'))
                            ->hiddenLabel()
                            ->addActionLabel(__('capell-admin::button.add_page'))
                            ->dehydrated(false)
                            ->defaultItems(0)
                            ->simple(
                                TextInput::make('name')
                                    ->label(__('capell-admin::form.name'))
                                    ->helperText(__('capell-admin::generic.custom_page_name_helper'))
                                    ->required()
                                    ->distinct()
                                    ->placeholder(__('capell-admin::form.page_name_placeholder')),
                            ),
                    ]),
                SettingsSchema::orderInput(),
                SettingsSchema::statusToggle(),
                ...resolve(AdminSchemaExtensionPipeline::class)
                    ->siteCreateWizardComponentsForHook(Schema::make(), SiteCreateWizardHookEnum::PagesStepEnd),
            ]);
    }

    /** @return array<int, Component> */
    private function makeEditFormComponents(Schema $schema): array
    {
        $components = [
            TextInput::make('title')
                ->label(__('capell-admin::form.title'))
                ->requiredBasedOnType(),

            Group::make()
                ->statePath('meta')
                ->hidden($this->hasNoLanguage(...))
                ->schema([
                    TextInput::make('label')
                        ->label(__('capell-admin::form.site_short_name'))
                        ->placeholder(__('capell-admin::form.site_short_name_placeholder')),
                ]),

            TranslationLanguageSelect::make()
                ->dehydratedWhenHidden()
                ->withRelationship()
                // Raw state avoids the relationship-aware state casts, which need a model instance.
                ->hidden(fn (TranslationLanguageSelect $component): bool => is_numeric($state = $component->getRawState()) && (int) $state !== 0),

            Group::make()
                ->statePath('meta')
                ->hidden($this->hasNoLanguage(...))
                ->schema([
                    FooterLineInput::make(),
                ])
                ->columnSpanFull(),
        ];

        return [
            ...resolve(AdminSchemaExtensionPipeline::class)
                ->siteTranslationComponentsForHook($schema, PageTranslationSchemaHookEnum::BeforeTitle),
            ...$components,
            ...resolve(AdminSchemaExtensionPipeline::class)
                ->siteTranslationComponentsForHook($schema, PageTranslationSchemaHookEnum::AfterTitle),
        ];
    }

    private function makeSiteContentTab(Schema $schema): Tab
    {
        return Tab::make(__('capell-admin::tab.content'))
            ->key('site-content', isInheritable: false)
            ->schema([
                SiteTranslationsRepeater::make($schema)
                    ->schema([
                        Grid::make(['default' => 1, 'md' => 2])
                            ->columnSpanFull()
                            ->schema($this->makeEditFormComponents($schema)),
                    ]),
            ]);
    }

    /** One choice, saved with the form. It says nothing while there is no other site to choose. */
    private function makeRelatedSites(): Group
    {
        return Group::make()
            ->statePath('meta')
            ->visible(static fn (?Site $record): bool => SiteAccess::current()->query(Site::class)
                ->when($record instanceof Site, static fn (Builder $query): Builder => $query->whereKeyNot($record?->getKey()))
                ->exists())
            ->schema([
                SiteSelect::make('related')
                    ->label(__('capell-admin::form.related_sites'))
                    ->helperText(__('capell-admin::generic.related_sites_description'))
                    ->modifyQueryUsing(
                        fn (?Site $record, Builder $query) => $record instanceof Site
                            ? $query->whereKeyNot($record->getKey())
                            : $query,
                    )
                    ->multiple(),
            ]);
    }

    /**
     * Where a tab stores belongs on a group in it: two tabs that store in the same place would open together.
     *
     * @param  array<int, mixed>  $components
     */
    private function metaGroup(array $components): Group
    {
        return Group::make($components)
            ->statePath('meta')
            ->columnSpanFull()
            ->columns(['default' => 1, 'md' => 2]);
    }

    private function makeSiteContactTab(Schema $schema): Tab
    {
        $components = [
            TextInput::make('business_name')
                ->label(__('capell-admin::form.business_name'))
                ->helperText(__('capell-admin::generic.business_name_info')),
            TextInput::make('email')
                ->label(__('capell-admin::form.email'))
                ->email(),
            TextInput::make('phone')
                ->label(__('capell-admin::form.phone'))
                ->tel(),
            PageSelect::make('contact_page_id')
                ->label(__('capell-admin::form.contact_page'))
                ->helperText(__('capell-admin::generic.contact_page_info')),
        ];

        return Tab::make(__('capell-admin::generic.contact'))
            ->key('site-contact', isInheritable: false)
            ->schema([$this->metaGroup(resolve(AdminSchemaExtensionPipeline::class)
                ->siteMetaDetailsComponents($schema, $components))]);
    }

    private function makeSiteBrandTab(): Tab
    {
        return Tab::make(__('capell-admin::generic.brand'))
            ->key('site-brand', isInheritable: false)
            ->schema([$this->metaGroup([
                MediaLibraryFileUpload::make('logo')
                    ->label(__('capell-admin::form.logo')),
                MediaLibraryFileUpload::make('logo_inverted')
                    ->label(__('capell-admin::form.logo_inverted'))
                    ->hint(__('capell-admin::generic.logo_inverted_hint')),
                ImageIconUpload::make('icon')
                    ->label(__('capell-admin::form.icon'))
                    ->disk('public')
                    ->directory('site')
                    ->panelAspectRatio(null)
                    ->panelLayout('compact'),
                ImageIconUpload::make('favicon')
                    ->label(__('capell-admin::form.favicon'))
                    ->disk('public')
                    ->directory('site')
                    ->panelAspectRatio(null)
                    ->panelLayout('compact'),
                Toggle::make('mail.use_site_logo')
                    ->label(__('capell-admin::form.mail_use_site_logo'))
                    ->helperText(__('capell-admin::form.mail_use_site_logo_helper'))
                    ->default(true)
                    // A site that never chose has its logo in its emails, and saving the form is no choice.
                    ->formatStateUsing(static fn (?Site $record = null): bool => (bool) data_get($record?->meta, 'mail.use_site_logo', true))
                    ->columnSpanFull(),
                MediaLibraryFileUpload::make('image')
                    ->label(__('capell-admin::form.site_share_image'))
                    ->helperText(__('capell-admin::generic.site_share_image_help')),
                ColorPicker::make('brand_color')
                    ->label(__('capell-admin::form.brand_color'))
                    ->helperText(__('capell-admin::generic.brand_color_info'))
                    // Capell's themes paint with their own colours. A site that has one keeps it, for a theme that reads it.
                    ->visible(static fn (?Site $record): bool => $record instanceof Site && filled($record->getMeta('brand_color')))
                    ->autoFormat(),
                TextInput::make('twitter')
                    ->label(__('capell-admin::form.twitter_handle'))
                    ->helperText(__('capell-admin::generic.twitter_handle_info'))
                    ->placeholder('@yourhandle')
                    ->maxLength(50)
                    ->dehydrated(static fn (): bool => ! self::siteSocialFieldsOwnedByPackage())
                    ->visible(static fn (): bool => ! self::siteSocialFieldsOwnedByPackage()),
                SocialIcons::make('social_links')
                    ->dehydrated(static fn (): bool => ! self::siteSocialFieldsOwnedByPackage())
                    ->visible(static fn (): bool => ! self::siteSocialFieldsOwnedByPackage())
                    ->columnSpanFull(),
            ]), Group::make([StandardVideoSchema::make()])->columnSpanFull()->statePath('meta')]);
    }

    /** Left empty, the site keeps following the configuration and the admin. */
    private function makeTimeZone(): Select
    {
        $zones = DateTimeZone::listIdentifiers();

        return Select::make('admin.timezone')
            ->label(__('capell-admin::form.site_timezone'))
            ->helperText(__('capell-admin::form.site_timezone_helper'))
            ->placeholder(fn (?Site $record): string => __('capell-admin::form.site_timezone_placeholder', [
                'zone' => $record instanceof Site ? resolve(ResolveDashboardSiteTimezoneAction::class)->withoutChoice($record) : FilamentTimezone::get(),
            ]))
            ->options(array_combine($zones, str_replace('_', ' ', $zones)))
            ->searchable();
    }

    private function makeRequiredTranslations(): CheckboxList
    {
        return CheckboxList::make('admin.require_translations')
            ->label(__('capell-admin::form.required_translations'))
            ->options(
                function (): array {
                    /** @var class-string<Language> $model */
                    $model = Language::class;

                    return $model::query()
                        ->ordered()
                        ->pluck('name', 'code')
                        ->toArray();
                },
            )
            ->columns()
            ->gridDirection(GridDirection::Row)
            ->disableOptionWhen(
                function (Get $get, ?Site $record, string $value): bool {
                    $translations = $get('../../translations');

                    $siteLanguageIds = collect(is_array($translations) ? $translations : [])
                        ->pluck('language_id')
                        ->filter()
                        ->toArray();

                    $defaultLanguageId = $get('../../language_id');
                    if (filled($defaultLanguageId)) {
                        $siteLanguageIds[] = (int) $defaultLanguageId;
                    }

                    if ($record instanceof Site) {
                        $siteLanguageIds[] = $record->language_id;
                    }

                    $siteLanguages = CapellCoreHelper::getLanguageCodesByIds($siteLanguageIds);

                    return ! in_array($value, $siteLanguages, true);
                },
            );
    }
}
