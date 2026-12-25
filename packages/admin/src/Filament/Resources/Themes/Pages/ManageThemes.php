<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Themes\Pages;

use Capell\Admin\Actions\Themes\CreateAvailableThemeAction;
use Capell\Admin\Actions\Themes\CreateCustomThemeAction;
use Capell\Admin\Actions\Themes\CreateThemePreviewUrlAction;
use Capell\Admin\Actions\Themes\ResolveThemeChangeNotesAction;
use Capell\Admin\Actions\Themes\ResolveThemeLibraryAction;
use Capell\Admin\Actions\Themes\ResolveThemesScreenAction;
use Capell\Admin\Actions\Themes\SetActiveThemeForSitesAction;
use Capell\Admin\Data\Themes\SetActiveThemeForSitesData;
use Capell\Admin\Data\Themes\ThemeChangeNoteData;
use Capell\Admin\Data\Themes\ThemeLibraryCardData;
use Capell\Admin\Data\Themes\ThemesScreenData;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\Themes\ThemeActivationScope;
use Capell\Admin\Filament\Concerns\HasImportExportHeaderActions;
use Capell\Admin\Filament\Concerns\HasPrimaryHeaderAction;
use Capell\Admin\Filament\Concerns\Validate\ThemeValidation;
use Capell\Admin\Filament\Contracts\ValidatesDelete;
use Capell\Admin\Filament\Resources\Themes\Tables\ThemesTable;
use Capell\Admin\Filament\Resources\Themes\ThemeResource;
use Capell\Admin\Filament\Resources\Themes\Widgets\ThemesAlertsWidget;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Schemas\AdminSchemaExtensionPipeline;
use Capell\Admin\Support\Themes\ThemeLibraryRuntime;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Override;

class ManageThemes extends ManageRecords implements ValidatesDelete
{
    use HasImportExportHeaderActions;
    use HasPrimaryHeaderAction;
    use ThemeValidation;

    /** The website whose theme is shown on top, when somebody has several. */
    public ?int $shownSiteId = null;

    /** @var array{installed: list<ThemeLibraryCardData>, available: list<ThemeLibraryCardData>, pending: int, pendingInstalls: list<array{name: string, package: string, command: string}>, warnings: list<ThemeLibraryCardData>}|null */
    private ?array $themeLibraryData = null;

    private ?ThemesScreenData $themesScreen = null;

    /** @return class-string<ThemeResource> */
    #[Override]
    public static function getResource(): string
    {
        /** @var class-string<ThemeResource> $resource */
        $resource = AdminSurfaceLookup::resource(ResourceEnum::Theme);

        return $resource;
    }

    #[Override]
    public function mount(): void
    {
        parent::mount();

        $siteId = request()->query('site');
        $this->shownSiteId = is_string($siteId) && ctype_digit($siteId) ? (int) $siteId : null;
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        return __('capell-admin::themes_screen.title');
    }

    /** @return array{installed: list<ThemeLibraryCardData>, available: list<ThemeLibraryCardData>, pending: int, pendingInstalls: list<array{name: string, package: string, command: string}>, warnings: list<ThemeLibraryCardData>} */
    public function getThemeLibraryData(): array
    {
        return $this->themeLibraryData ??= ResolveThemeLibraryAction::run();
    }

    public function getThemesScreen(): ThemesScreenData
    {
        return $this->themesScreen ??= ResolveThemesScreenAction::run($this->getThemeLibraryData(), $this->shownSiteId);
    }

    public function updatedShownSiteId(): void
    {
        $this->themesScreen = null;
    }

    /** Opens the site's own pages in this theme, for the person who asks and nobody else. */
    public function previewTheme(int|string $theme): void
    {
        $siteId = $this->getThemesScreen()->siteId;

        if ($siteId !== null) {
            $this->openPreview($theme, $siteId);
        }
    }

    public function useThemeAction(): Action
    {
        return Action::make('useTheme')
            ->modalHeading(fn (array $arguments): string => $this->switchHeading($arguments['theme'] ?? null))
            ->modalDescription(__('capell-admin::themes_screen.switch_body'))
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel(__('capell-admin::themes_screen.switch_now'))
            ->extraModalFooterActions(fn (Action $action): array => [
                $action->makeModalSubmitAction('previewFirst', arguments: ['preview' => true])
                    ->label(__('capell-admin::themes_screen.preview_first')),
            ])
            ->fillForm(fn (array $arguments): array => ['site_ids' => $this->sitesToStartWith($arguments['site'] ?? null)])
            ->schema(fn (array $arguments): array => [
                Select::make('site_ids')
                    ->label(__('capell-admin::themes_screen.switch_sites'))
                    ->multiple()
                    ->searchable()
                    ->options(fn (): array => ThemesTable::switchableSites())
                    ->getSearchResultsUsing(fn (string $search): array => ThemesTable::switchableSites(search: $search))
                    ->getOptionLabelsUsing(fn (array $values): array => ThemesTable::switchableSites(ids: $this->ids($values)))
                    // With one website there is nothing to ask.
                    ->visible(fn (): bool => count(ThemesTable::switchableSites(limit: 2)) > 1)
                    ->live()
                    ->required(),
                Group::make(fn (Get $get): array => $this->changeNotes(
                    $arguments['theme'] ?? null,
                    $this->ids($get('site_ids')) ?: $this->sitesToStartWith($arguments['site'] ?? null),
                )),
            ])
            ->action(function (array $arguments, array $data): void {
                $siteIds = $this->ids($data['site_ids'] ?? null) ?: $this->sitesToStartWith($arguments['site'] ?? null);
                $theme = $arguments['theme'] ?? null;

                if ($siteIds === [] || (! is_int($theme) && ! is_string($theme))) {
                    $this->refuseTheme();

                    return;
                }

                ($arguments['preview'] ?? false) === true
                    ? $this->openPreview($theme, $siteIds[0])
                    : $this->switchTo($theme, $siteIds);
            });
    }

    public function canCreateThemes(): bool
    {
        return Gate::allows('create', Theme::class);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        /** @var view-string $screenView */
        $screenView = 'capell-admin::filament.resources.themes.themes-screen';
        /** @var view-string $overviewView */
        $overviewView = 'capell-admin::filament.resources.themes.theme-library-overview';

        return $schema
            ->components([
                View::make($screenView)
                    ->columnSpanFull(),
                // Keys, packages, checks and every other job on a theme: there for whoever needs them, and out of the way.
                Section::make(__('capell-admin::themes_screen.developers'))
                    ->id('themes-for-developers')
                    ->collapsed()
                    ->compact()
                    ->secondary()
                    ->columnSpanFull()
                    ->schema([
                        Actions::make([
                            $this->createThemeAction(),
                            $this->installThemeAction(),
                        ]),
                        RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
                        View::make($overviewView),
                        EmbeddedTable::make(),
                        RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
                    ]),
            ]);
    }

    public function notifyThemeColorsChanged(Theme $theme): void
    {
        Notification::make('theme-colors-updated')
            ->title(__('capell-admin::notification.theme_colors_updated'))
            ->info()
            ->send();
    }

    public function createAvailableTheme(string $themeKey): void
    {
        Gate::authorize('create', Theme::class);

        try {
            $theme = CreateAvailableThemeAction::run($themeKey);
        } catch (ValidationException $validationException) {
            $message = collect($validationException->errors())->flatten()->first();

            Notification::make('theme-create-failed')
                ->title(is_string($message) && $message !== ''
                    ? $message
                    : $this->translationString('capell-admin::theme-library.validation.diagnostics_block_create'))
                ->danger()
                ->send();

            return;
        }

        $this->forgetThemes();

        Notification::make('theme-created')
            ->title(__('capell-admin::theme-library.messages.created', ['theme' => e($theme->name)]))
            ->success()
            ->send();
    }

    public function availableThemeCanBeCreated(string $themeKey): bool
    {
        $card = collect($this->getThemeLibraryData()['available'])
            ->first(fn (ThemeLibraryCardData $availableTheme): bool => $availableTheme->themeKey === $themeKey);

        return $card !== null && $card->diagnostics->isValid();
    }

    public function createThemeAction(): Action
    {
        return Action::make('createTheme')
            ->label(__('capell-admin::theme-library.actions.create_new_theme'))
            ->color('gray')
            ->icon('heroicon-o-paint-brush')
            ->slideOver()
            ->modalWidth(Width::ScreenLarge)
            ->modalHeading(__('capell-admin::theme-library.actions.create_new_theme'))
            ->modalSubmitActionLabel(__('capell-admin::theme-library.actions.create_new_theme'))
            ->schema([
                Section::make(__('capell-admin::theme-library.labels.add_theme_custom'))
                    ->schema([
                        TextInput::make('custom_name')
                            ->label(__('capell-admin::table.name'))
                            ->required()
                            ->maxLength(255),
                        TextInput::make('custom_key')
                            ->label(__('capell-admin::table.key'))
                            ->required()
                            ->alphaDash()
                            ->unique(Theme::class, 'key')
                            ->maxLength(255),
                        TextInput::make('custom_description')
                            ->label(__('capell-admin::table.description'))
                            ->maxLength(255),
                        Toggle::make('custom_default')
                            ->label(__('capell-admin::form.default'))
                            // The default theme serves every site, so only unrestricted
                            // site access may set it; the action enforces the same rule.
                            ->visible(fn (): bool => SiteAccess::current()->isGlobal()),
                        Toggle::make('custom_status')
                            ->label(__('capell-admin::table.status'))
                            ->default(true),
                    ]),
            ])
            ->action(function (array $data): void {
                $this->handleCreateTheme($data);
            });
    }

    public function installThemeAction(): Action
    {
        return Action::make('installTheme')
            ->label(__('capell-admin::theme-library.actions.install_theme'))
            ->color('gray')
            ->icon('heroicon-o-cube')
            ->slideOver()
            ->modalWidth(Width::ScreenLarge)
            ->modalHeading(__('capell-admin::theme-library.actions.install_theme'))
            ->modalSubmitActionLabel(__('capell-admin::theme-library.actions.install_theme'))
            ->schema([
                Section::make(__('capell-admin::theme-library.labels.add_theme_package'))
                    ->schema([
                        Select::make('available_theme_key')
                            ->label(__('capell-admin::theme-library.labels.available_theme'))
                            ->options(fn (ManageThemes $livewire): array => collect($livewire->getThemeLibraryData()['available'])
                                ->mapWithKeys(fn (ThemeLibraryCardData $card): array => [$card->themeKey => sprintf(
                                    '%s (%s)',
                                    $card->title,
                                    trans_choice('capell-admin::theme-library.labels.preset_count', count($card->presetNames), ['count' => count($card->presetNames)]),
                                )])
                                ->all())
                            ->disableOptionWhen(fn (string $value, ManageThemes $livewire): bool => ! $livewire->availableThemeCanBeCreated($value))
                            ->searchable()
                            ->required(),
                    ]),
                Section::make(__('capell-admin::theme-library.labels.add_theme_marketplace'))
                    ->schema([
                        Text::make(__('capell-admin::theme-library.help.marketplace')),
                    ]),
            ])
            ->action(function (array $data): void {
                $this->handleInstallTheme($data);
            });
    }

    #[Override]
    protected function getHeaderWidgets(): array
    {
        return [
            ThemesAlertsWidget::class,
        ];
    }

    #[Override]
    protected function getActions(): array
    {
        $themeHeaderActions = resolve(AdminSchemaExtensionPipeline::class)->resourceHeaderActions(static::class);

        return $this->prependImportHeaderAction($themeHeaderActions);
    }

    /** @return list<int> */
    private function ids(mixed $values): array
    {
        return array_values(array_map(intval(...), array_filter(is_array($values) ? $values : [], is_numeric(...))));
    }

    /** @param  list<int>  $siteIds */
    private function switchTo(int|string $chosen, array $siteIds): void
    {
        $theme = $this->themeToUse($chosen);

        if (! $theme instanceof Theme) {
            $this->refuseTheme();

            return;
        }

        $before = Theme::query()->find(ThemesTable::findScopedSite($siteIds[0])?->theme_id);

        SetActiveThemeForSitesAction::run(new SetActiveThemeForSitesData(
            themeId: (int) $theme->getKey(),
            scope: ThemeActivationScope::SelectedSites,
            siteIds: $siteIds,
        ));

        $this->shownSiteId = $siteIds[0];
        $this->forgetThemes();

        $switched = Notification::make('theme-switched')
            ->title((string) __('capell-admin::themes_screen.switched', ['theme' => e($theme->name)]))
            ->success();

        if ($before instanceof Theme && ! $before->is($theme)) {
            $switched->body((string) __('capell-admin::themes_screen.switched_body', ['theme' => e($before->name)]));
        }

        $switched->send();
    }

    private function openPreview(int|string $chosen, int $siteId): void
    {
        $theme = $this->themeToUse($chosen);

        if (! $theme instanceof Theme) {
            $this->refuseTheme();

            return;
        }

        $site = ThemesTable::findScopedSite($siteId);
        $page = ThemesTable::defaultPreviewPage($site);

        if (! $site instanceof Site || ! $page instanceof Page) {
            Notification::make('theme-preview-without-page')
                ->title((string) __('capell-admin::themes_screen.no_page', ['site' => e($site->name ?? '')]))
                ->warning()
                ->send();

            return;
        }

        if (! CreateThemePreviewUrlAction::mayPreviewOn($site, $theme)) {
            Notification::make('theme-preview-not-allowed')
                ->title((string) __('capell-admin::themes_screen.preview_not_allowed', ['site' => e($site->name)]))
                ->warning()
                ->send();

            return;
        }

        $this->redirect(CreateThemePreviewUrlAction::run($theme, $site, $page));
    }

    /**
     * A number is a theme that is set up here; a word is the key of one that a package brings. The second
     * kind is set up first, or brought back if it was deleted, which changes nothing for visitors.
     */
    private function themeToUse(int|string $chosen): ?Theme
    {
        $isSetUp = is_int($chosen) || ctype_digit($chosen);

        $card = collect($this->getThemeLibraryData()[$isSetUp ? 'installed' : 'available'])
            ->first(fn (ThemeLibraryCardData $card): bool => $isSetUp ? $card->themeId === (int) $chosen : $card->themeKey === $chosen);

        if (! $card instanceof ThemeLibraryCardData || ! $card->usable()) {
            return null;
        }

        if (! $isSetUp) {
            Gate::authorize('create', Theme::class);
            $theme = $this->restoreDeletedTheme($card->themeKey) ?? CreateAvailableThemeAction::run($card->themeKey);
            $this->forgetThemes();
        } else {
            $theme = Theme::query()->findOrFail($card->themeId);
        }

        Gate::authorize('update', $theme);

        return $theme;
    }

    /** A theme that was deleted keeps the owner's colours, so it comes back as it was. */
    private function restoreDeletedTheme(string $key): ?Theme
    {
        $theme = Theme::onlyTrashed()->where('key', $key)->latest('deleted_at')->first();

        if (! $theme instanceof Theme || ! Gate::allows('restore', $theme)) {
            return null;
        }

        // It is wanted now, so it is switched on. Which theme new websites start with stays as it is.
        $theme->fill(['status' => true, 'default' => $theme->default && ! Theme::query()->default()->exists()]);
        $theme->restore();

        return $theme;
    }

    private function refuseTheme(): void
    {
        Notification::make('theme-not-switched')
            ->title(__('capell-admin::themes_screen.theme_gone'))
            ->danger()
            ->send();
    }

    /**
     * What happens to the pages of these websites, as far as a package knows it.
     *
     * @param  list<int>  $siteIds
     * @return list<Callout>
     */
    private function changeNotes(mixed $chosen, array $siteIds): array
    {
        return array_map(
            static fn (ThemeChangeNoteData $note): Callout => Callout::make($note->title)
                ->description($note->lines === [] ? null : new HtmlString(implode('<br>', array_map(e(...), $note->lines))))
                ->info(),
            ResolveThemeChangeNotesAction::run(
                $this->themeCard($chosen)->themeKey ?? '',
                array_keys(ThemesTable::switchableSites(ids: $siteIds)),
            ),
        );
    }

    /** With several websites in sight and only one to change, nothing is asked: the heading names it instead. */
    private function switchHeading(mixed $chosen): string
    {
        $theme = $this->themeName($chosen);
        $sites = ThemesTable::switchableSites(limit: 2);

        return count($sites) === 1 && count($this->getThemesScreen()->sites) > 1
            ? (string) __('capell-admin::themes_screen.switch_heading_site', ['site' => reset($sites), 'theme' => $theme])
            : (string) __('capell-admin::themes_screen.switch_heading', ['theme' => $theme]);
    }

    private function themeName(mixed $chosen): string
    {
        return $this->themeCard($chosen)->title ?? (string) __('capell-admin::themes_screen.this_theme');
    }

    private function themeCard(mixed $chosen): ?ThemeLibraryCardData
    {
        $library = $this->getThemeLibraryData();

        return collect([...$library['installed'], ...$library['available']])
            ->first(fn (ThemeLibraryCardData $card): bool => (string) ($card->themeId ?? $card->themeKey) === (is_scalar($chosen) ? (string) $chosen : ''));
    }

    /** @return list<int> */
    private function sitesToStartWith(mixed $asked): array
    {
        $askedSite = is_numeric($asked) ? array_keys(ThemesTable::switchableSites(ids: [(int) $asked])) : [];

        if ($askedSite !== []) {
            return $askedSite;
        }

        $sites = array_keys(ThemesTable::switchableSites(limit: 2));

        return count($sites) === 1 ? $sites : [];
    }

    private function forgetThemes(): void
    {
        $this->themeLibraryData = null;
        $this->themesScreen = null;
        // Its cards count the sites that use a theme, and that has just changed.
        app()->forgetInstance(ThemeLibraryRuntime::class);
        $this->resetTable();
    }

    private function translationString(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : $key;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function handleCreateTheme(array $data): void
    {
        Gate::authorize('create', Theme::class);

        $theme = CreateCustomThemeAction::run(
            name: (string) ($data['custom_name'] ?? ''),
            key: (string) ($data['custom_key'] ?? ''),
            description: (string) ($data['custom_description'] ?? ''),
            default: (bool) ($data['custom_default'] ?? false),
            status: (bool) ($data['custom_status'] ?? true),
        );

        $this->forgetThemes();

        Notification::make('theme-created')
            ->title(__('capell-admin::theme-library.messages.created', ['theme' => e($theme->name)]))
            ->success()
            ->send();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function handleInstallTheme(array $data): void
    {
        $this->createAvailableTheme((string) ($data['available_theme_key'] ?? ''));
    }
}
