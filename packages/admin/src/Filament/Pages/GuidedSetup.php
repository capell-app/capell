<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages;

use Capell\Admin\Actions\Pages\ResolvePageEditorProviderAction;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Support\EventSourcing\EventSourcedRestoreAccess;
use Capell\Admin\Support\Notifications\FailureReason;
use Capell\Core\Actions\FirstRun\AttachGuidedSetupLogoAction;
use Capell\Core\Actions\FirstRun\BuildGuidedSetupSpecAction;
use Capell\Core\Actions\FirstRun\CloseGuidedSetupTryItAction;
use Capell\Core\Actions\FirstRun\CompleteGuidedSetupAction;
use Capell\Core\Actions\FirstRun\PublishGuidedSetupSiteAction;
use Capell\Core\Actions\FirstRun\ResolveGuidedSetupStateAction;
use Capell\Core\Actions\FirstRun\ResolveGuidedSetupTryItStateAction;
use Capell\Core\Actions\FirstRun\SkipGuidedSetupAction;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Contracts\Publishing\AuthorizesPublicationTransition;
use Capell\Core\Data\FirstRun\GuidedSetupInputData;
use Capell\Core\Data\FirstRun\GuidedSetupStateData;
use Capell\Core\Data\FirstRun\GuidedSetupTryItStateData;
use Capell\Core\Data\Publishing\PublicationTransitionRequestData;
use Capell\Core\Data\SiteSpec\SiteSpecPresetData;
use Capell\Core\Enums\FirstRun\GuidedSetupTrack;
use Capell\Core\Enums\Publishing\PublicationTransition;
use Capell\Core\Exceptions\GuidedSetupLogoNotAttachedException;
use Capell\Core\Exceptions\GuidedSetupRefusedException;
use Capell\Core\Exceptions\SiteSpecPublishRefusedException;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Support\FirstRun\GuidedSetupLogo;
use Capell\Core\Support\Install\InstallHelp;
use Capell\Core\Support\Install\InstallSiteName;
use Capell\Core\Support\Media\StorableUploadRule;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\SiteSpec\SiteSpecApplierRegistry;
use Capell\Core\Support\SiteSpec\SiteSpecPresetRegistry;
use Capell\Core\ThemeStudio\Assets\ThemeTokenValidator;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Capell\Core\ThemeStudio\Typography\ThemeFontCatalogue;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Concerns\HasUnsavedDataChangesAlert;
use Filament\Pages\Page as FilamentPage;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Artisan;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Override;
use RuntimeException;
use Throwable;

/**
 * The first screen a new administrator sees. A business owner answers four short steps that turn an
 * empty site into a private set of draft pages; a developer building the site in code sees the paths
 * and commands they need and gets one private sample page. Either way the pages are written by the
 * SiteSpec apply path in Core, and nothing is public until the person chooses to publish. The last
 * step has them publish, change a line and bring the earlier version back, so they see page history
 * working before they leave.
 */
class GuidedSetup extends FilamentPage
{
    use HasUnsavedDataChangesAlert;

    /**
     * The commands the developer track shows, each with the example arguments it is shown with.
     * The test checks every one is a registered Artisan command, so a renamed command fails it. {site}
     * stands for this site's id.
     *
     * @var list<string>
     */
    public const array DEVELOPER_COMMANDS = [
        'capell:make:page-type service-page',
        'capell:make:theme my-theme --local',
        'capell:doctor',
        'capell:site-spec-export {site}',
    ];

    /** The command the Site Importer extension adds, shown only when it is installed. */
    public const string IMPORT_SITE_COMMAND = 'capell:import-site';

    public const string DOCS_FRONTEND_URL = 'https://docs.capell.app/frontend/';

    public const string DOCS_QUICKSTART_URL = 'https://docs.capell.app/getting-started/create-your-first-page/';

    public const string DOCS_GUIDES_URL = 'https://docs.capell.app/getting-started/';

    /** Which path the person is on: business (the four steps) or developer (one screen and a sample page). */
    public string $track = 'business';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /**
     * Fixed when the page opens: finishing setup ends the state that found the site, so later requests keep this id.
     * Locked so a browser cannot point the page at another site.
     */
    #[Locked]
    public ?int $siteId = null;

    #[Locked]
    public bool $created = false;

    /** How many of the created pages are new private drafts, so the finish screen counts what setup really added. */
    #[Locked]
    public int $draftPageCount = 0;

    /** The install's home page is still the placeholder, so Publish site will write the preset's home page over it. */
    #[Locked]
    public bool $homeIsPlaceholder = false;

    #[Locked]
    public ?string $homeUrl = null;

    #[Locked]
    public ?string $siteUrl = null;

    #[Locked]
    public bool $sitePublished = false;

    /** The site was published but the logo held back since setup is still waiting to be attached. */
    #[Locked]
    public bool $logoPending = false;

    /** What the person can ask for help with after an error. They read and change it in their own browser. */
    #[Locked]
    public ?string $helpTitle = null;

    #[Locked]
    public ?string $helpText = null;

    /** Counts the errors, so the fields show the text of the last one and not the one edited before. */
    #[Locked]
    public int $helpNumber = 0;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'setup';

    protected string $view = 'capell-admin::filament.pages.guided-setup';

    private ?Site $resolvedSite = null;

    /** @var list<string>|null */
    private ?array $slugsInUse = null;

    #[Override]
    public static function canAccess(): bool
    {
        $actor = auth()->user();

        if ($actor === null) {
            return false;
        }

        // Still reachable after the pages are created, until they are published, so the person can finish,
        // and after publishing while the logo setup held back is still waiting to be added.
        $site = self::editableSite()
            ?? ResolveGuidedSetupStateAction::make()->awaitingPublication($actor)
            ?? ResolveGuidedSetupStateAction::make()->awaitingTryIt($actor)
            ?? self::siteWithPendingLogo();

        return $site instanceof Site && SiteResource::canEdit($site);
    }

    /** The person's site that setup published without its logo, so adding the logo can be tried again. */
    public static function siteWithPendingLogo(): ?Site
    {
        $actor = auth()->user();
        $site = $actor === null ? null : SiteAccess::forActor($actor)->query(Site::class)->excludingPreview()->orderBy('id')->first();

        return $site instanceof Site && AttachGuidedSetupLogoAction::pending($site) ? $site : null;
    }

    /** Whether the person should be taken to setup now: it is owed (nothing created yet) and they may do it. */
    public static function isOwed(): bool
    {
        $site = self::editableSite();

        return $site instanceof Site && SiteResource::canEdit($site);
    }

    /** Whether the person may publish the pages setup created and still waiting: they are offered Publish on the dashboard. */
    public static function mayPublishAwaitingSite(): bool
    {
        $actor = auth()->user();
        $site = $actor === null ? null : ResolveGuidedSetupStateAction::make()->awaitingPublication($actor);
        $home = $site instanceof Site ? SiteAccess::forActor($actor)->query(Page::class)->where('site_id', $site->getKey())->homePage()->first() : null;

        return $site instanceof Site
            && $home instanceof Page
            && SiteResource::canEdit($site)
            && resolve(AuthorizesPublicationTransition::class)->allows(new PublicationTransitionRequestData($home, PublicationTransition::PublishNow, $actor, CarbonImmutable::now()));
    }

    /** Says that the site waits to be published, with a button back to setup. The same notice twice shows once. */
    public static function awaitingPublicationNotice(): Notification
    {
        return Notification::make('guided-setup-awaiting-publication')
            ->info()
            ->title((string) __('capell-admin::setup.awaiting_publication'))
            ->body((string) __('capell-admin::setup.awaiting_publication_body'))
            ->actions([Action::make('publish')->label((string) __('capell-admin::setup.awaiting_publication_action'))->url(self::getUrl())]);
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-admin::setup.title');
    }

    /** The site guided setup is for: the first one the person can reach, so it matches the dashboard redirect. */
    public static function editableSite(): ?Site
    {
        $actor = auth()->user();

        if ($actor === null) {
            return null;
        }

        $state = ResolveGuidedSetupStateAction::run($actor);

        return $state->needsSetup && $state->siteId !== null ? SiteAccess::forActor($actor)->query(Site::class)->whereKey($state->siteId)->first() : null;
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        return __('capell-admin::setup.title');
    }

    public function mount(): void
    {
        $actor = auth()->user();

        if (! static::canAccess()) {
            // Somebody who could set the site up finds setup closed because it is done: the page that says so must not blame their role.
            $first = $actor === null ? null : SiteAccess::forActor($actor)->query(Site::class)->excludingPreview()->orderBy('id')->first();
            request()->attributes->set(AdminProblemPage::SETUP_DONE_ATTRIBUTE, $first instanceof Site && SiteResource::canEdit($first));

            abort(403);
        }

        $awaiting = ! self::editableSite() instanceof Site && $actor !== null ? ResolveGuidedSetupStateAction::make()->awaitingPublication($actor) : null;
        $tryIt = ! self::editableSite() instanceof Site && ! $awaiting instanceof Site && $actor !== null ? ResolveGuidedSetupStateAction::make()->awaitingTryIt($actor) : null;
        $pendingLogo = ! self::editableSite() instanceof Site && ! $awaiting instanceof Site && ! $tryIt instanceof Site ? self::siteWithPendingLogo() : null;
        $site = self::editableSite() ?? $awaiting ?? $tryIt ?? $pendingLogo ?? abort(403);
        $this->siteId = (int) $site->getKey();

        if ($tryIt instanceof Site) {
            // Published, with the last step still open: carry on from where the person left it.
            $this->finish($site);
            $this->sitePublished = true;
            $this->logoPending = AttachGuidedSetupLogoAction::pending($site);
        }

        if ($pendingLogo instanceof Site) {
            // Published, but the logo could not be added: offer to add it again.
            $this->finish($site);
            $this->sitePublished = true;
            $this->logoPending = true;
        }

        if ($awaiting instanceof Site) {
            // Coming back after the pages were created: go straight to opening the homepage or publishing.
            $this->finish($site);
        }

        $state = GuidedSetupStateData::forSite($site);
        $presets = $this->presets();
        $this->track = ($state->track ?? GuidedSetupTrack::Business)->value;

        $this->formSchema()->fill([
            'presetKey' => $this->defaultPresetKey($presets, $state),
            // Nobody chose the installer's stand-in, so the person is asked rather than offered it.
            'siteName' => $site->name === InstallSiteName::STAND_IN ? '' : $site->name,
            'tagline' => '',
            'publicContact' => '',
            'themeKey' => null,
            'primaryColour' => null,
            'typePairing' => null,
            'lookPreset' => null,
            'pageSlugs' => [],
            // The person setting up the site is the safest first guess for where enquiries should go.
            'contactEmail' => $this->ownEmail(),
        ]);
        $this->selectAllPages();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Wizard::make([
                    Step::make('business')
                        ->label(__('capell-admin::setup.step_business'))
                        ->schema([
                            Radio::make('presetKey')
                                // The step title already asks the question; the label stays for screen readers.
                                ->label(__('capell-admin::setup.step_business'))
                                ->hiddenLabel()
                                ->hint(__('capell-admin::setup.business_help'))
                                ->options(fn (): array => collect($this->presets())->mapWithKeys(fn (SiteSpecPresetData $preset): array => [$preset->key => $this->presetLabel($preset)])->all())
                                ->descriptions(fn (): array => collect($this->presets())->mapWithKeys(fn (SiteSpecPresetData $preset): array => [$preset->key => $this->presetDescription($preset)])->all())
                                ->live()
                                ->afterStateUpdated(fn () => $this->selectAllPages())
                                ->required(),
                            $this->siteNameField(),
                            TextInput::make('tagline')
                                ->label(__('capell-admin::setup.one_liner'))
                                ->helperText(__('capell-admin::setup.one_liner_help'))
                                ->maxLength(500)
                                ->live(onBlur: true),
                            TextInput::make('publicContact')
                                ->label(__('capell-admin::setup.public_contact'))
                                ->helperText(__('capell-admin::setup.public_contact_help'))
                                ->maxLength(255)
                                ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                                    if (is_string($value) && BuildGuidedSetupSpecAction::contactLink(trim($value)) === null) {
                                        $fail((string) __('capell-admin::setup.public_contact_invalid'));
                                    }
                                })
                                ->live(onBlur: true),
                        ]),
                    Step::make('look')
                        ->label(__('capell-admin::setup.step_look'))
                        ->schema([
                            Select::make('themeKey')
                                ->label(__('capell-admin::setup.theme'))
                                ->helperText(__('capell-admin::setup.theme_help'))
                                ->options(fn (): array => Theme::query()->whereNotNull('key')->orderBy('name')->pluck('name', 'key')->all())
                                ->placeholder(fn (): string => (string) $this->site()->theme?->name)
                                ->live()
                                ->afterStateUpdated(fn (Set $set) => $set('lookPreset', null)),
                            Select::make('lookPreset')
                                ->label(__('capell-admin::setup.preset'))
                                ->helperText(__('capell-admin::setup.preset_help'))
                                ->options(fn (): array => $this->lookPresetOptions())
                                ->visible(fn (): bool => count($this->lookPresetOptions()) > 1)
                                ->live(),
                            ColorPicker::make('primaryColour')
                                ->label(__('capell-admin::setup.colour'))
                                ->helperText(fn (): string => $this->colourHelp())
                                ->regex('/^#[0-9a-fA-F]{6}$/')
                                // Visitors read links and see buttons in this colour, so one that fades into the page is refused.
                                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                    if (is_string($value) && (new ThemeTokenValidator)->contrastIssues($value, $this->lookValues()['surfaceColor'] ?? '#ffffff') !== []) {
                                        $fail((string) __('capell-admin::setup.colour_hard_to_read'));
                                    }
                                })
                                ->live(onBlur: true),
                            Select::make('typePairing')
                                ->label(__('capell-admin::setup.fonts'))
                                ->helperText(__('capell-admin::setup.fonts_help'))
                                ->options(fn (): array => $this->typePairingOptions())
                                ->live(),
                            View::make('capell-admin::filament.pages.guided-setup-look-preview')
                                ->viewData(fn (): array => $this->lookPreview()),
                            FileUpload::make('logo')
                                ->label(__('capell-admin::setup.logo'))
                                ->helperText(__('capell-admin::setup.logo_help'))
                                ->image()
                                ->acceptedFileTypes(['image/png', 'image/svg+xml'])
                                ->rule(new StorableUploadRule)
                                ->disk(GuidedSetupLogo::DISK)
                                ->directory(GuidedSetupLogo::DIRECTORY)
                                ->visibility('private'),
                        ]),
                    Step::make('pages')
                        ->label(__('capell-admin::setup.step_pages'))
                        ->schema([
                            Text::make(__('capell-admin::setup.pages_help')),
                            CheckboxList::make('pageSlugs')
                                ->label(__('capell-admin::setup.step_pages'))
                                ->hiddenLabel()
                                // Home is always created (see the help text), so it is not offered:
                                // a checkbox for it could only ever look unticked.
                                ->options(fn (): array => array_diff_key($this->pageOptions(), [BuildGuidedSetupSpecAction::HOME_SLUG => true]))
                                ->descriptions(fn (): array => $this->pageDescriptions())
                                ->live(),
                        ]),
                    Step::make('review')
                        ->label(__('capell-admin::setup.step_review'))
                        ->schema([
                            View::make('capell-admin::filament.pages.guided-setup-review')
                                ->viewData(fn (): array => ['summary' => $this->reviewSummary()]),
                            Text::make(fn (): string => $this->reviewBody()),
                            Text::make(fn (): string => $this->contactFormPreview())
                                ->visible(fn (): bool => $this->contactFormPreview() !== ''),
                            TextInput::make('contactEmail')
                                ->label(__('capell-admin::setup.contact_email'))
                                // It starts as the person's own address, and says so: messages from visitors would go there.
                                ->helperText(fn (): string => (string) ($this->ownEmail() === null ? __('capell-admin::setup.contact_email_help') : __('capell-admin::setup.contact_email_filled_in')))
                                ->email()
                                ->maxLength(255)
                                ->visible(fn (): bool => $this->createsContactForm())
                                ->required(fn (): bool => $this->createsContactForm()),
                        ]),
                ])
                    ->submitAction(Action::make('createPages')
                        ->label(__('capell-admin::setup.create_pages'))
                        ->submit('createPages')
                        ->color('primary'))
                    ->skippable(false)
                    // capell-admin.css lets each step's name wrap.
                    ->extraAttributes(['class' => 'capell-guided-setup-wizard']),
            ]);
    }

    /** The developer track asks for the name too: its home page and the browser tab carry it. */
    public function developerForm(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([$this->siteNameField()]);
    }

    public function createPages(): void
    {
        $this->runSetup($this->input(), $this->storedLogo());
    }

    /** The developer track's only action: one private sample page, then the last step. */
    public function createSamplePage(): void
    {
        $state = $this->formSchema('developerForm')->getState();

        $this->runSetup(new GuidedSetupInputData(
            presetKey: '',
            siteName: (string) ($state['siteName'] ?? ''),
            track: GuidedSetupTrack::Developer,
        ), null);
    }

    public function isDeveloperTrack(): bool
    {
        return GuidedSetupTrack::tryFrom($this->track) === GuidedSetupTrack::Developer;
    }

    /** How far the person has got through the last step, read from the page's history. */
    public function tryItState(): GuidedSetupTryItStateData
    {
        return ResolveGuidedSetupTryItStateAction::run($this->site(), auth()->user());
    }

    /** Finishing is allowed once every row is done; the button says so until then. */
    public function finishTryIt(): void
    {
        abort_unless($this->created && $this->sitePublished && $this->tryItState()->complete(), 403);

        CloseGuidedSetupTryItAction::run($this->site());
        Notification::make()->success()->title((string) __('capell-admin::setup.try_it_finished'))->send();
        $this->redirect(CapellDashboard::getUrl(), navigate: false);
    }

    /** Closes the last step without finishing it; the dashboard checklist keeps the restore task open. */
    public function skipTryIt(): void
    {
        abort_unless($this->created && $this->sitePublished, 403);

        CloseGuidedSetupTryItAction::run($this->site());
        $this->redirect(CapellDashboard::getUrl(), navigate: false);
    }

    /**
     * What the install put in place, for the developer track: the Capell packages and the site's theme.
     *
     * @return array{packages: list<string>, theme: string}
     */
    public function installedSummary(): array
    {
        $packages = array_values(array_map(strval(...), CapellCore::getPackages()->keys()->all()));
        $theme = trim((string) $this->site()->loadMissing('theme')->theme?->name);

        return [
            'packages' => $packages,
            'theme' => $theme !== '' ? $theme : (string) __('capell-admin::setup.developer_no_theme'),
        ];
    }

    /**
     * Where a developer adds their own code, relative to the application root.
     *
     * @return array<string, string> path => what lives there
     */
    public function developerPaths(): array
    {
        return [
            'app/Filament/Configurators/Pages' => (string) __('capell-admin::setup.developer_path_configurators'),
            // capell:make:theme my-theme --local writes the package to packages/<key>-theme.
            'packages/my-theme-theme' => (string) __('capell-admin::setup.developer_path_theme'),
            'config/capell*.php' => (string) __('capell-admin::setup.developer_path_config'),
        ];
    }

    /** @return list<string> the commands to show, as typed at the terminal */
    public function developerCommands(bool $withImporter = false): array
    {
        $siteId = (string) $this->siteId;
        $commands = array_map(static fn (string $command): string => 'php artisan ' . str_replace('{site}', $siteId, $command), self::DEVELOPER_COMMANDS);

        if ($withImporter) {
            $commands[] = 'php artisan ' . self::IMPORT_SITE_COMMAND . ' https://example.com --plan';
        }

        return $commands;
    }

    /** @return array<string, string> label => URL */
    public function developerLinks(): array
    {
        return [
            (string) __('capell-admin::setup.developer_link_frontend') => self::DOCS_FRONTEND_URL,
            (string) __('capell-admin::setup.developer_link_quickstart') => self::DOCS_QUICKSTART_URL,
            (string) __('capell-admin::setup.developer_link_guides') => self::DOCS_GUIDES_URL,
        ];
    }

    /** The site importer is optional, so it is detected by the command it registers rather than by its package name. */
    public function siteImporterAvailable(): bool
    {
        return array_key_exists(self::IMPORT_SITE_COMMAND, Artisan::all());
    }

    public function skip(): void
    {
        try {
            SkipGuidedSetupAction::run($this->site());
        } catch (GuidedSetupRefusedException) {
            $this->redirect(CapellDashboard::getUrl(), navigate: false);

            return;
        }

        // The answers are let go on purpose, so the browser must not ask again while leaving.
        $this->rememberData();

        // Skipping closes the wizard for good, so the notice says where the setup carries on: the site's settings.
        Notification::make()
            ->success()
            ->title((string) __('capell-admin::setup.skipped'))
            ->actions([
                Action::make('openSiteSettings')
                    ->label((string) __('capell-admin::dashboard.first_run_task_site_action'))
                    ->url(SiteResource::getUrl('edit', ['record' => $this->site()])),
            ])
            ->send();

        $this->redirect(CapellDashboard::getUrl(), navigate: false);
    }

    public function publishAction(): Action
    {
        return Action::make('publish')
            ->label(__('capell-admin::setup.publish_site'))
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::setup.publish_site'))
            ->modalDescription(fn (): string => (string) __('capell-admin::setup.publish_confirm_body', [
                'url' => $this->publicUrl(),
            ]))
            ->modalSubmitActionLabel(__('capell-admin::setup.publish_site'))
            ->visible(fn (): bool => $this->created && ! $this->sitePublished)
            ->action(fn () => $this->publishSite());
    }

    /** Puts the home page live and opens it in the editor, or says what stopped it and changes nothing. The other pages stay drafts. */
    public function publishSite(): void
    {
        $actor = auth()->user();
        throw_if($actor === null, RuntimeException::class, 'A signed-in person is required to publish.');

        // Only while this site's created pages are still waiting to be published, read from the database rather
        // than the component state, so a replayed snapshot cannot republish pages after the site has gone live.
        $awaiting = ResolveGuidedSetupStateAction::make()->awaitingPublication($actor);
        abort_unless($awaiting instanceof Site && (int) $awaiting->getKey() === $this->siteId, 403);

        $site = $this->site();
        $this->withdrawHelp();

        try {
            PublishGuidedSetupSiteAction::run($site, $actor);
        } catch (GuidedSetupRefusedException $refused) {
            // Already published, by this request's twin or another person.
            abort_unless($refused->reason === GuidedSetupRefusedException::HOME_OFFLINE, 403);
            Notification::make()
                ->warning()
                ->title((string) __('capell-admin::setup.home_offline'))
                ->body((string) __('capell-admin::setup.home_offline_body'))
                ->actions($this->homeUrl === null ? [] : [
                    Action::make('openHome')->label((string) __('capell-admin::setup.home_offline_action'))->url($this->homeUrl),
                ])
                ->persistent()
                ->send();

            return;
        } catch (GuidedSetupLogoNotAttachedException $logoNotAttached) {
            $this->sitePublished = true;
            $this->logoPending = true;
            $this->offerHelp(InstallHelp::SETUP_LOGO, $logoNotAttached->getPrevious() ?? $logoNotAttached);
            Notification::make()->warning()->title((string) __('capell-admin::setup.logo_not_attached'))->persistent()->send();

            return;
        } catch (SiteSpecPublishRefusedException $refused) {
            $this->offerHelp(InstallHelp::SETUP_PUBLISH, $refused);
            Notification::make()
                ->danger()
                ->title((string) __('capell-admin::setup.publish_failed', ['page' => $refused->firstPageName() ?? (string) __('capell-admin::setup.step_pages')]))
                ->persistent()
                ->send();

            return;
        } catch (Throwable $throwable) {
            $this->offerHelp(InstallHelp::SETUP_PUBLISH, $throwable);
            Notification::make()->danger()->title((string) __('capell-admin::setup.publish_error'))->body(FailureReason::of($throwable)->toHtml())->persistent()->send();

            return;
        }

        $this->sitePublished = true;
        Notification::make()->success()->title((string) __('capell-admin::setup.published'))->send();

        // The developer track carries on with its sample page here; everyone else goes to their finished home page.
        if (! $this->isDeveloperTrack() && $this->homeUrl !== null) {
            $this->redirect($this->homeUrl, navigate: false);
        }
    }

    public function retryLogoAction(): Action
    {
        return Action::make('retryLogo')
            ->label(__('capell-admin::setup.retry_logo'))
            ->visible(fn (): bool => $this->logoPending)
            ->action(fn () => $this->retryLogo());
    }

    /** Tries again to attach the logo setup held back, after publishing could not attach it. */
    public function retryLogo(): void
    {
        $site = $this->site();
        abort_unless(AttachGuidedSetupLogoAction::pending($site), 403);
        $this->withdrawHelp();

        try {
            AttachGuidedSetupLogoAction::run($site);
        } catch (Throwable $throwable) {
            $this->offerHelp(InstallHelp::SETUP_LOGO, $throwable);
            Notification::make()->warning()->title((string) __('capell-admin::setup.logo_not_attached'))->body(FailureReason::of($throwable)->toHtml())->persistent()->send();

            return;
        }

        $this->logoPending = false;
        Notification::make()->success()->title((string) __('capell-admin::setup.logo_attached'))->send();
    }

    /** @return list<SiteSpecPresetData> */
    public function presets(): array
    {
        return resolve(SiteSpecPresetRegistry::class)->all();
    }

    /** @return array<string, string> slug => page name, without the pages this site already has: setup leaves those alone */
    public function pageOptions(): array
    {
        $options = [];
        // Once setup has made its pages they count as the site's own, so nothing is left out any more.
        $this->slugsInUse ??= $this->created ? [] : BuildGuidedSetupSpecAction::slugsInUse($this->site());

        foreach ($this->selectedPreset()?->spec['pages'] ?? [] as $page) {
            if (is_array($page) && is_string($page['slug'] ?? null) && ($page['slug'] === BuildGuidedSetupSpecAction::HOME_SLUG || ! in_array($page['slug'], $this->slugsInUse, true))) {
                $options[$page['slug']] = (string) ($page['name'] ?? $page['slug']);
            }
        }

        return $options;
    }

    /** @return array<string, string> */
    public function pageDescriptions(): array
    {
        $descriptions = [];

        foreach ($this->selectedPreset()?->spec['pages'] ?? [] as $page) {
            if (is_array($page) && is_string($page['slug'] ?? null)) {
                $descriptions[$page['slug']] = (string) ($page['description'] ?? '');
            }
        }

        return $descriptions;
    }

    /** What setup will do, in plain words: the new draft pages, any menu or form, and what happens to the current home page. */
    public function reviewBody(): string
    {
        $menu = resolve(SiteSpecApplierRegistry::class)->has('navigation');
        $form = $this->createsContactForm();
        $count = count($this->newPageSlugs());

        $extras = match (true) {
            $menu && $form => (string) __('capell-admin::setup.review_extras_menu_form'),
            $menu => (string) __('capell-admin::setup.review_extras_menu'),
            $form => (string) __('capell-admin::setup.review_extras_form'),
            default => '',
        };

        return trim(implode(' ', array_filter([
            trans_choice('capell-admin::setup.review_pages', $count, ['count' => $count]),
            $extras,
            (string) __('capell-admin::setup.review_home'),
        ])));
    }

    /** @return array<string, string> */
    public function typePairingOptions(): array
    {
        return [
            'inter+inter' => (string) __('capell-admin::setup.fonts_clean'),
            'manrope+inter' => (string) __('capell-admin::setup.fonts_friendly'),
            'playfair+source-sans' => (string) __('capell-admin::setup.fonts_classic'),
            'fraunces+inter' => (string) __('capell-admin::setup.fonts_warm'),
            'space-grotesk+ibm-plex-sans' => (string) __('capell-admin::setup.fonts_technical'),
            'newsreader+source-serif' => (string) __('capell-admin::setup.fonts_editorial'),
        ];
    }

    /** @return array<string, string> The presets the chosen theme declares. */
    public function lookPresetOptions(): array
    {
        $themeKey = (string) ($this->data['themeKey'] ?? '') ?: (string) $this->site()->theme?->key;
        $registry = resolve(ThemeRegistry::class);

        return $themeKey !== '' && $registry->has($themeKey) ? $registry->definition($themeKey)->presetOptions() : [];
    }

    /** @return array{name: string, tagline: string, colour: string, buttonText: string, page: string, text: string, headingFont: string, bodyFont: string, themeDecides: bool} */
    public function lookPreview(): array
    {
        $colour = (string) ($this->data['primaryColour'] ?? '');
        $pairing = (string) ($this->data['typePairing'] ?? '');
        $values = $this->lookValues();
        $chosen = array_key_exists($pairing, $this->typePairingOptions());
        $fonts = $chosen ? explode('+', $pairing, 2) : [$values['headingFont'] ?? 'inter', $values['bodyFont'] ?? 'inter'];
        $hasColour = preg_match('/^#[0-9a-fA-F]{6}$/', $colour) === 1;
        $colour = $hasColour ? $colour : ($values['primaryColor'] ?? '#374151');

        return [
            'name' => trim((string) ($this->data['siteName'] ?? '')),
            'tagline' => trim((string) ($this->data['tagline'] ?? '')),
            'colour' => $colour,
            'buttonText' => (new ThemeTokenValidator)->contrastIssues('#ffffff', $colour) === [] ? '#ffffff' : '#1c1917',
            'page' => $values['surfaceColor'] ?? '#ffffff',
            'text' => $values['foregroundColor'] ?? '#111827',
            'headingFont' => ThemeFontCatalogue::stack($fonts[0]),
            'bodyFont' => ThemeFontCatalogue::stack($fonts[1]),
            // A theme may use fonts and colours of its own, so the preview says where it is not showing the person's choice.
            'themeDecides' => ! $chosen || ! $hasColour,
        ];
    }

    /**
     * The answers the person is about to create the site from, as label and value pairs.
     *
     * @return array<string, string>
     */
    public function reviewSummary(): array
    {
        $tagline = trim((string) ($this->data['tagline'] ?? ''));
        $contact = trim((string) ($this->data['publicContact'] ?? ''));
        $themeKey = (string) ($this->data['themeKey'] ?? '');
        $theme = $themeKey !== '' ? Theme::query()->where('key', $themeKey)->first() : $this->site()->theme;
        $colour = (string) ($this->data['primaryColour'] ?? '');
        $options = $this->pageOptions();
        $pages = array_map(static fn (string $slug): string => $options[$slug] ?? $slug, $this->newPageSlugs());

        return array_filter([
            (string) __('capell-admin::setup.site_name') => trim((string) ($this->data['siteName'] ?? '')),
            (string) __('capell-admin::setup.one_liner') => $tagline !== '' ? $tagline : (string) __('capell-admin::setup.review_not_set'),
            (string) __('capell-admin::setup.public_contact') => $contact !== '' ? $contact : (string) __('capell-admin::setup.review_not_set'),
            (string) __('capell-admin::setup.theme') => (string) ($theme->name ?? ''),
            (string) __('capell-admin::setup.colour') => preg_match('/^#[0-9a-fA-F]{6}$/', $colour) === 1 ? $colour : '',
            (string) __('capell-admin::setup.fonts') => $this->typePairingOptions()[(string) ($this->data['typePairing'] ?? '')] ?? '',
            (string) __('capell-admin::setup.logo') => filled($this->data['logo'] ?? null) ? (string) __('capell-admin::setup.review_logo_added') : '',
            (string) __('capell-admin::setup.review_new_pages') => $pages === [] ? (string) __('capell-admin::setup.review_no_pages') : implode(', ', $pages),
        ], static fn (string $value): bool => $value !== '');
    }

    /** Whether setup will create a contact form: the Form Builder extension is installed and a chosen page holds the preset's form. */
    public function createsContactForm(): bool
    {
        return $this->contactForm() !== null;
    }

    /**
     * What the contact form will ask visitors, so the person can check it before anything is created.
     * Empty when setup creates no contact form or the form has no labelled fields.
     */
    public function contactFormPreview(): string
    {
        $form = $this->contactForm();

        if ($form === null) {
            return '';
        }

        $labels = [];

        foreach (is_array($form['fields'] ?? null) ? $form['fields'] : [] as $field) {
            if (is_array($field) && is_string($field['label'] ?? null) && trim($field['label']) !== '') {
                $labels[] = trim($field['label']);
            }
        }

        if ($labels === []) {
            return '';
        }

        $page = is_string($form['placeOnPage'] ?? null) ? ($this->pageOptions()[$form['placeOnPage']] ?? $form['placeOnPage']) : null;

        $fields = implode(', ', $labels);

        if ($page === null) {
            return (string) __('capell-admin::setup.contact_form_preview', ['fields' => $fields]);
        }

        return (string) __('capell-admin::setup.contact_form_preview_on_page', ['page' => $page, 'fields' => $fields]);
    }

    /** A custom page asks only when it says so itself: the answers typed here are not saved until the pages are created. */
    protected function hasUnsavedDataChangesAlert(): bool
    {
        return true;
    }

    /** @return array<Action> */
    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            Action::make('skip')
                ->label(__('capell-admin::setup.skip'))
                ->color('gray')
                ->visible(fn (): bool => ! $this->created)
                // Skipping closes the setup for good, so it asks first where something would be lost.
                ->requiresConfirmation()
                ->modalHidden(fn (): bool => ! $this->hasUnsavedAnswers())
                ->modalHeading(__('capell-admin::setup.skip_confirm_heading'))
                ->modalDescription(__('capell-admin::setup.skip_confirm_body'))
                ->modalSubmitActionLabel(__('capell-admin::setup.skip_confirm_button'))
                ->action(fn () => $this->skip()),
        ];
    }

    /**
     * Everything the view shows, worked out once per render so the Blade template runs no queries:
     * the last step's rows once pages exist, otherwise the developer screen when that track is chosen.
     *
     * @return array<string, mixed>
     */
    #[Override]
    protected function getViewData(): array
    {
        if ($this->created) {
            return ['tryIt' => $this->tryItViewData(), 'developer' => null];
        }

        if (! $this->isDeveloperTrack()) {
            return ['tryIt' => null, 'developer' => null];
        }

        $importer = $this->siteImporterAvailable();

        return ['tryIt' => null, 'developer' => [
            'installed' => $this->installedSummary(),
            'paths' => $this->developerPaths(),
            'commands' => $this->developerCommands($importer),
            'importer' => $importer,
            'links' => $this->developerLinks(),
        ]];
    }

    /** Whether the answers differ from the ones the page opened with, by the same measure as the browser's question. */
    private function hasUnsavedAnswers(): bool
    {
        $opened = $this->savedDataHash;
        $this->rememberData();
        [$now, $this->savedDataHash] = [$this->savedDataHash, $opened];

        return $now !== $opened;
    }

    /** A theme keeps one main colour for all its sites, so the person hears it when another site changes too. */
    private function colourHelp(): string
    {
        $help = (string) __('capell-admin::setup.colour_help');
        $themeKey = (string) ($this->data['themeKey'] ?? '') ?: (string) $this->site()->theme?->key;
        $shared = $themeKey !== '' && Site::query()
            ->whereKeyNot($this->site()->getKey())
            ->whereRelation('theme', 'key', $themeKey)
            ->exists();

        return $shared ? $help . ' ' . __('capell-admin::setup.colour_shared') : $help;
    }

    private function ownEmail(): ?string
    {
        $email = data_get(auth()->user(), 'email');

        return is_string($email) && $email !== '' ? $email : null;
    }

    /** @return array{state: GuidedSetupTryItStateData, editUrl: string|null, historyUrl: string|null, canRestore: bool, pageName: string} */
    private function tryItViewData(): array
    {
        $site = $this->site();
        $page = ResolveGuidedSetupTryItStateAction::page($site);
        $editUrl = $page instanceof Page && PageResource::canEdit($page) ? GetEditPageResourceUrlAction::run($page) : null;
        $name = $page instanceof Page ? trim((string) $page->name) : '';
        // Restoring needs the rollback permission as well as the right to edit, as the History drawer checks.
        $canRestore = $editUrl !== null && $page instanceof Page && resolve(EventSourcedRestoreAccess::class)->allowsRestore($page);

        return [
            'state' => ResolveGuidedSetupTryItStateAction::run($site, auth()->user(), $page),
            'editUrl' => $editUrl,
            'historyUrl' => $canRestore ? $editUrl . (str_contains((string) $editUrl, '?') ? '&' : '?') . 'action=' . EditPage::VERSION_HISTORY_ACTION : null,
            'canRestore' => $canRestore,
            'pageName' => $name !== '' ? $name : (string) __('capell-admin::setup.try_it_page_fallback'),
        ];
    }

    private function offerHelp(string $step, Throwable $throwable): void
    {
        $help = InstallHelp::for($step, $throwable->getMessage());
        $this->helpTitle = $help->title;
        $this->helpText = $help->report;
        $this->helpNumber++;
    }

    private function withdrawHelp(): void
    {
        $this->helpTitle = null;
        $this->helpText = null;
    }

    private function runSetup(GuidedSetupInputData $input, ?string $logo): void
    {
        $site = $this->site();
        $this->withdrawHelp();

        try {
            CompleteGuidedSetupAction::run($input, $site, $logo);
        } catch (GuidedSetupRefusedException $refused) {
            GuidedSetupLogo::discard($logo);
            Notification::make()
                ->danger()
                ->title((string) __('capell-admin::setup.create_failed', ['reason' => match ($refused->reason) {
                    GuidedSetupRefusedException::HAS_EXISTING_WORK => (string) __('capell-admin::setup.create_refused_has_existing_work'),
                    default => (string) __('capell-admin::setup.create_refused_already_set_up'),
                }]))
                ->persistent()
                ->send();

            return;
        } catch (Throwable $throwable) {
            GuidedSetupLogo::discard($logo);
            $this->offerHelp(InstallHelp::SETUP_CREATE_PAGES, $throwable);
            Notification::make()
                ->danger()
                ->title((string) __('capell-admin::setup.create_failed', ['reason' => FailureReason::of($throwable)->toHtml()]))
                ->persistent()
                ->send();

            return;
        }

        $this->finish($site);
        // What was typed is saved now.
        $this->rememberData();
    }

    /**
     * The preset's first contact form that setup will create, or null when the Form Builder
     * extension is not installed or the page the form goes on was not chosen.
     *
     * @return array<array-key, mixed>|null
     */
    private function contactForm(): ?array
    {
        if (! resolve(SiteSpecApplierRegistry::class)->has(BuildGuidedSetupSpecAction::FORMS_KEY)) {
            return null;
        }

        $forms = $this->selectedPreset()?->spec['packageData'][BuildGuidedSetupSpecAction::FORMS_KEY] ?? [];

        foreach (is_array($forms) ? $forms : [] as $form) {
            $page = is_array($form) ? ($form['placeOnPage'] ?? null) : null;

            if (is_array($form) && (! is_string($page) || in_array($page, $this->selectedSlugs(), true))) {
                return $form;
            }
        }

        return null;
    }

    private function finish(Site $site): void
    {
        $actor = auth()->user();
        $home = $actor === null ? null : SiteAccess::forActor($actor)->query(Page::class)->where('site_id', $site->getKey())->homePage()->orderBy('id')->first();

        $this->created = true;
        $this->draftPageCount = count(ResolveGuidedSetupStateAction::untouchedSetupPages($site));
        $this->homeIsPlaceholder = $home instanceof Page && ResolveGuidedSetupStateAction::holdsInstallWords($site, $home);
        $this->siteUrl = $this->publicUrl();
        $this->homeUrl = $home instanceof Page
            ? resolve(ResolvePageEditorProviderAction::class)->editorUrl($home) ?? GetEditPageResourceUrlAction::run($home)
            : null;
    }

    /** @return array<string, string> The colours and fonts of the chosen style, or of the theme's own when none is chosen. */
    private function lookValues(): array
    {
        $themeKey = (string) ($this->data['themeKey'] ?? '') ?: (string) $this->site()->theme?->key;
        $registry = resolve(ThemeRegistry::class);

        if ($themeKey === '' || ! $registry->has($themeKey)) {
            return [];
        }

        $definition = $registry->definition($themeKey);
        $preset = $definition->preset((string) ($this->data['lookPreset'] ?? '')) ?? $definition->presets[0] ?? null;

        return array_filter($preset?->resolvedValues() ?? [], is_string(...));
    }

    /** @return list<string> the chosen pages setup adds as new drafts; the home page already exists */
    private function newPageSlugs(): array
    {
        return array_values(array_filter($this->selectedSlugs(), static fn (string $slug): bool => $slug !== BuildGuidedSetupSpecAction::HOME_SLUG));
    }

    /** @return list<string> */
    private function selectedSlugs(): array
    {
        return array_values(array_intersect(
            array_unique([BuildGuidedSetupSpecAction::HOME_SLUG, ...array_map(strval(...), (array) ($this->data['pageSlugs'] ?? []))]),
            array_keys($this->pageOptions()),
        ));
    }

    private function selectAllPages(): void
    {
        $this->data['pageSlugs'] = array_values(array_filter(array_keys($this->pageOptions()), static fn (string $slug): bool => $slug !== 'home'));
    }

    /** Core's own starting points are named in the person's language; one from an extension keeps its own name. */
    private function presetLabel(SiteSpecPresetData $preset): string
    {
        return (string) match ($preset->key) {
            'service-business' => __('capell-admin::setup.presets.service-business.label'),
            'shop-front' => __('capell-admin::setup.presets.shop-front.label'),
            'studio' => __('capell-admin::setup.presets.studio.label'),
            default => $preset->label,
        };
    }

    private function presetDescription(SiteSpecPresetData $preset): string
    {
        return (string) match ($preset->key) {
            'service-business' => __('capell-admin::setup.presets.service-business.description'),
            'shop-front' => __('capell-admin::setup.presets.shop-front.description'),
            'studio' => __('capell-admin::setup.presets.studio.description'),
            default => $preset->description,
        };
    }

    private function selectedPreset(): ?SiteSpecPresetData
    {
        $key = (string) ($this->data['presetKey'] ?? '');

        return $key === '' ? null : resolve(SiteSpecPresetRegistry::class)->get($key);
    }

    private function input(): GuidedSetupInputData
    {
        $state = $this->formSchema()->getState();

        return new GuidedSetupInputData(
            presetKey: (string) ($state['presetKey'] ?? ''),
            siteName: (string) ($state['siteName'] ?? ''),
            tagline: (string) ($state['tagline'] ?? ''),
            themeKey: filled($state['themeKey'] ?? null) ? (string) $state['themeKey'] : null,
            primaryColour: filled($state['primaryColour'] ?? null) ? (string) $state['primaryColour'] : null,
            pageSlugs: array_values(array_map(strval(...), (array) ($state['pageSlugs'] ?? []))),
            contactEmail: $this->createsContactForm() && filled($state['contactEmail'] ?? null) ? (string) $state['contactEmail'] : null,
            typePairing: filled($state['typePairing'] ?? null) ? (string) $state['typePairing'] : null,
            lookPreset: filled($state['lookPreset'] ?? null) ? (string) $state['lookPreset'] : null,
            publicContact: filled($state['publicContact'] ?? null) ? trim((string) $state['publicContact']) : null,
        );
    }

    /**
     * The uploaded logo's path on the guided setup logo disk, or null. Only a file this request
     * uploaded, or the path the form stored it under, is used; GuidedSetupLogo refuses any path
     * outside its directory, so a path written by the browser can never reach another file.
     */
    private function storedLogo(): ?string
    {
        $logo = $this->data['logo'] ?? null;
        $logo = is_array($logo) ? (array_values($logo)[0] ?? null) : $logo;

        if ($logo instanceof TemporaryUploadedFile) {
            $logo = $logo->store(GuidedSetupLogo::DIRECTORY, GuidedSetupLogo::DISK);
        }

        return is_string($logo) && GuidedSetupLogo::path($logo) !== null ? $logo : null;
    }

    private function siteNameField(): TextInput
    {
        return TextInput::make('siteName')
            ->label(__('capell-admin::setup.site_name'))
            ->helperText(__('capell-admin::setup.site_name_help'))
            ->required()
            ->maxLength(255)
            ->live(onBlur: true);
    }

    private function formSchema(string $name = 'form'): Schema
    {
        $schema = $this->getSchema($name);
        throw_unless($schema instanceof Schema, RuntimeException::class, 'The guided setup form is unavailable.');

        return $schema;
    }

    private function site(): Site
    {
        if (! $this->resolvedSite instanceof Site) {
            $actor = auth()->user();
            $site = $this->siteId === null || $actor === null ? null : SiteAccess::forActor($actor)->query(Site::class)->whereKey($this->siteId)->first();
            abort_unless($site instanceof Site && SiteResource::canEdit($site), 403);
            $this->resolvedSite = $site;
        }

        return $this->resolvedSite;
    }

    private function defaultDomainUrl(): string
    {
        $domain = $this->site()->defaultDomain;

        return $domain instanceof SiteDomain ? $domain->full_url : (string) config('app.url');
    }

    private function publicUrl(): string
    {
        return $this->defaultDomainUrl();
    }

    /** @param list<SiteSpecPresetData> $presets */
    private function defaultPresetKey(array $presets, GuidedSetupStateData $state): string
    {
        foreach ($presets as $preset) {
            if ($state->suiteKey !== null && in_array($state->suiteKey, $preset->suiteKeys, true)) {
                return $preset->key;
            }
        }

        foreach ($presets as $preset) {
            if ($preset->key === 'service-business') {
                return $preset->key;
            }
        }

        return $presets === [] ? '' : $presets[0]->key;
    }
}
