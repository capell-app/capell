<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Pages\Pages;

use Capell\Admin\Actions\EditorImpact\BuildRecordImpactPreviewAction;
use Capell\Admin\Actions\MutateContentPresenterAction;
use Capell\Admin\Actions\Pages\AdoptAutosaveAsPageDraftAction;
use Capell\Admin\Actions\Pages\BuildPageDeletionImpactAction;
use Capell\Admin\Actions\Pages\BuildPageEditorSessionAction;
use Capell\Admin\Actions\Pages\DiscardPageEditorScratchDraftAction;
use Capell\Admin\Actions\Pages\IssuePagePreviewTokenAction;
use Capell\Admin\Actions\Pages\RecordDescendantUrlRedirectsAction;
use Capell\Admin\Actions\Pages\RecordPageUrlRedirectsAction;
use Capell\Admin\Actions\Pages\ResolveContentLockHolderNameAction;
use Capell\Admin\Actions\Pages\ResolvePageAvailabilityStateAction;
use Capell\Admin\Actions\Pages\ResolvePageEditorLockAction;
use Capell\Admin\Actions\Pages\ResolvePageEditorProviderAction;
use Capell\Admin\Actions\Pages\ResolvePageJourneyLanguageAction;
use Capell\Admin\Actions\Pages\ResolvePublishPanelViewAction;
use Capell\Admin\Actions\Pages\SavePageAuthoringAction;
use Capell\Admin\Actions\Pages\SavePageEditorScratchDraftAction;
use Capell\Admin\Actions\Pages\ValidatePageAuthoringAction;
use Capell\Admin\Actions\Publishing\CancelScheduledRecordUnpublishAction;
use Capell\Admin\Actions\Publishing\NamePagePublishersAction;
use Capell\Admin\Actions\Publishing\RevertRecordToDraftAction;
use Capell\Admin\Actions\Publishing\ScheduleRecordPublishAction;
use Capell\Admin\Actions\Publishing\ScheduleRecordUnpublishAction;
use Capell\Admin\Actions\Publishing\SendPageForReviewAction;
use Capell\Admin\Actions\Publishing\UnpublishRecordAction;
use Capell\Admin\Contracts\Extenders\PageEditExtender;
use Capell\Admin\Contracts\Extenders\PageTableExtender;
use Capell\Admin\Data\AdminZoneContextData;
use Capell\Admin\Data\Configurators\ConfiguratorContextData;
use Capell\Admin\Data\Pages\DescendantUrlRedirectRequestData;
use Capell\Admin\Data\Pages\OfferedPageEditorData;
use Capell\Admin\Data\Pages\PageAuthoringInputData;
use Capell\Admin\Data\Pages\PageEditorLockRequestData;
use Capell\Admin\Data\Pages\PageEditorLockResultData;
use Capell\Admin\Data\Pages\PageEditorScratchDraftInputData;
use Capell\Admin\Data\Pages\PageEditorScratchDraftResultData;
use Capell\Admin\Data\Pages\PageUrlRedirectRequestData;
use Capell\Admin\Data\Pages\PublishPanelViewData;
use Capell\Admin\Data\Pages\PublishVisibilityActionResultData;
use Capell\Admin\Data\RecordStateData;
use Capell\Admin\Enums\AdminZone;
use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Enums\ListenerEnum;
use Capell\Admin\Enums\PageEditorLockOperation;
use Capell\Admin\Enums\PageEditorScratchDraftStatus;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RollbackDirection;
use Capell\Admin\Filament\Actions\ForceDeleteAction;
use Capell\Admin\Filament\Actions\MenuHeading;
use Capell\Admin\Filament\Actions\Page\CreatePageAction;
use Capell\Admin\Filament\Actions\Page\DeletePageAction;
use Capell\Admin\Filament\Actions\Page\FrontendResourceDiagnosticsHeaderAction;
use Capell\Admin\Filament\Actions\Page\FrontendSourceMapHeaderAction;
use Capell\Admin\Filament\Actions\Page\ReplicatePageAction;
use Capell\Admin\Filament\Actions\RestorePageAction;
use Capell\Admin\Filament\Components\Forms\Page\TranslationsRepeater as PageTranslationsRepeater;
use Capell\Admin\Filament\Components\Forms\ScheduleDateTimePicker;
use Capell\Admin\Filament\Components\Forms\TranslationsRepeater;
use Capell\Admin\Filament\Concerns\HasAncestorBreadcrumbs;
use Capell\Admin\Filament\Concerns\HasBlueprintRelationManagers;
use Capell\Admin\Filament\Concerns\HasCreateActionOnEditPage;
use Capell\Admin\Filament\Concerns\HasDynamicEventListeners;
use Capell\Admin\Filament\Concerns\HasExtensibleRecordHeading;
use Capell\Admin\Filament\Concerns\HoldsSavesDuringUploads;
use Capell\Admin\Filament\Concerns\KeepsImagesInDrafts;
use Capell\Admin\Filament\Concerns\KeepsUploadsInDrafts;
use Capell\Admin\Filament\Concerns\RestoresRecoveredFormState;
use Capell\Admin\Filament\Concerns\SavesAllOrNothing;
use Capell\Admin\Filament\Concerns\SharesPageDraft;
use Capell\Admin\Filament\Concerns\Validate\PageValidation;
use Capell\Admin\Filament\Contracts\HasPageResource;
use Capell\Admin\Filament\Contracts\ValidatesDelete;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\RelationManagers\ActivityHistoryRelationManager;
use Capell\Admin\Filament\RelationManagers\EventSourcedHistoryRelationManager;
use Capell\Admin\Filament\Resources\Pages\Actions\PreviewDraftPageHeaderAction;
use Capell\Admin\Filament\Resources\Pages\Actions\ReviewAiContentHeaderAction;
use Capell\Admin\Filament\Resources\Pages\Actions\RevisionsHeaderAction;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\RelationManagers\UrlsRelationManager;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\AdminZoneRegistry;
use Capell\Admin\Support\Filament\RenderedStateBindings;
use Capell\Admin\Support\HeaderActions\ArrangeHeaderActions;
use Capell\Admin\Support\Livewire\StoppedSave;
use Capell\Admin\Support\Livewire\StoredRecord;
use Capell\Admin\Support\Notifications\DeletedRecordsMessage;
use Capell\Admin\Support\PageDrafts\KeptPageForm;
use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Admin\Support\Pages\HeldNotifications;
use Capell\Admin\Support\Pages\KeptWords;
use Capell\Admin\Support\Pages\PagePreviewDrafts;
use Capell\Admin\Support\Pages\PageUrlRewritePromptState;
use Capell\Admin\Support\Pages\RecordSaves;
use Capell\Admin\Support\Pages\VisitorAccess;
use Capell\Admin\Support\PageUrlPresenter;
use Capell\Admin\Support\Publishing\PagesWaitingForReview;
use Capell\Admin\Support\Publishing\ScheduleTime;
use Capell\Admin\Support\Publishing\SetupAdviceWarning;
use Capell\Admin\Support\Schemas\AdminSchemaExtensionPipeline;
use Capell\Core\Actions\EditorScratchDrafts\SaveEditorScratchDraftAction;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Actions\GetResourceFromBlueprintAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\Publishing\PublicationTransitionResultData;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\EventSourcing\Aggregates\CapellAggregateRoot;
use Capell\Core\EventSourcing\Support\PageRevisionBatch;
use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Contracts\Translatable;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\Core\Support\CapellCoreHelper;
use Capell\Core\Support\Database\ConcurrencyErrors;
use Capell\Core\Support\Dates\DisplayDate;
use Capell\Core\Support\PageTree\PageTreeLock;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublishAbility;
use Capell\Core\Support\Publishing\ReviewableRecords;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\RelationManagers\RelationGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\RelationManagers\RelationManagerConfiguration;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Enums\TextSize;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Facades\FilamentView;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

use function Livewire\store;

use Override;
use Throwable;

/**
 * @property Page $record
 */
#[On('$refresh')]
class EditPage extends EditRecord implements HasPageResource, ValidatesDelete
{
    use HasAncestorBreadcrumbs;
    use HasBlueprintRelationManagers;
    use HasCreateActionOnEditPage;
    use HasDynamicEventListeners;
    use HasExtensibleRecordHeading;
    use HoldsSavesDuringUploads;
    use KeepsImagesInDrafts;
    use KeepsUploadsInDrafts;
    use PageValidation;
    use RestoresRecoveredFormState;
    use SavesAllOrNothing;
    use SharesPageDraft;

    /** The edit page action that opens the History drawer: ?action=versionHistory */
    public const string VERSION_HISTORY_ACTION = 'versionHistory';

    /** The form is kept in the page's shared draft. See {@see SharesPageDraft}. */
    protected const string PAGE_DRAFT_CONTEXT = 'page-draft';

    private const string SLOT_PREVIEW = 'preview';

    private const string SLOT_MENU_PAGE = 'menu-page';

    private const string SLOT_MENU_CONTRIBUTED = 'menu-contributed';

    private const string SLOT_MENU_DIAGNOSTICS = 'menu-diagnostics';

    private const string SLOT_MENU_DANGER = 'menu-danger';

    private const string SLOT_PRIMARY = 'primary';

    /** Opened from elsewhere on the screen, so it is in no menu: {@see cacheInteractsWithHeaderActions()}. */
    private const string SLOT_UNLISTED = 'unlisted';

    private const string SLOT_PUBLISH_MENU = 'publish-menu';

    /** One autosaved draft per person per page, for somebody whose changes wait for a review. */
    private const string AUTOSAVE_CONTEXT = 'page-editor';

    /**
     * Stored with each autosave: the page's latest recorded version when the form
     * was loaded. Never part of the form. A version, not the page's saved time,
     * because a content-only save changes the page's translations, not its row.
     */
    private const string AUTOSAVE_PAGE_VERSION_KEY = PageFormDraftPart::VERSION_KEY;

    /**
     * Stored with an autosave of a record that records no versions, such as an article
     * or event: when that record was last saved, as it was when the form was loaded.
     */
    private const string AUTOSAVE_RECORD_SAVED_AT_KEY = PageFormDraftPart::SAVED_AT_KEY;

    /** Stored beside that time: what the record held, as a hash. */
    private const string AUTOSAVE_SAVED_STATE_KEY = '_capell_saved_state';

    /**
     * Stored with an autosave that has images added to its text: the draft's copy of
     * each, by upload key. The browser's own recovery still names them by that key.
     */
    private const string AUTOSAVE_IMAGES_KEY = '_capell_draft_images';

    /** Stored with an autosave whose own save was refused for a newer one: the tab it came from. */
    private const string AUTOSAVE_REFUSED_KEY = '_capell_refused_in';

    /** Stored with an autosave a package could not stage, because its copy of the page was refused: the workspace of that copy. */
    private const string AUTOSAVE_REFUSED_COPY_KEY = '_capell_refused_copy';

    /** Stored with an autosave whose form took back changes that were set aside: which ones. */
    private const string AUTOSAVE_RESTORED_KEY = '_capell_restored';

    /**
     * The first visible of these is the header's only coloured button, and the
     * save buttons read left to right in this order, so it always comes first.
     */
    private const array PRIMARY_PRIORITY = ['restore', 'save', 'publish', 'submitPageForReview', 'sendForReview', 'saveDraft'];

    public static bool $formActionsAreSticky = false;

    /** @var array<int, string> */
    #[Locked]
    public array $urlChanges = [];

    /**
     * Whether the page's words were in a package's editor when the form opened. Kept for as long as the form is
     * open, so that typing in a text box and saving it does not rebuild the form around the person.
     */
    #[Locked]
    public ?bool $wordsAreInAnotherEditor = null;

    /** @var array<int, array<int, string>> */
    #[Locked]
    public array $descendantUrlChanges = [];

    #[Locked]
    public string $scratchDraftContext = '';

    #[Locked]
    public ?string $scratchDraftRevision = null;

    /** When this person's autosaved draft of the page was last saved, for the header's quiet "Draft saved, not live". */
    #[Locked]
    public ?string $autosavedAt = null;

    /** Set while an autosave older than the page waits for Keep mine or Use the published version. */
    #[Locked]
    public bool $autosaveIsStale = false;

    /** The page's latest recorded version when this form was loaded from it, stored with each autosave. */
    #[Locked]
    public ?int $pageVersionOpen = null;

    /** When the record was last saved, as it was when this form was loaded from it. */
    #[Locked]
    public ?int $recordSavedAtOpen = null;

    /** What a record without versions held then, as a hash: deleting and restoring it saves it without changing it. */
    #[Locked]
    public ?string $savedStateOpen = null;

    /** The record this form was loaded from. While a package stages the form, its copy stands in for that record. */
    #[Locked]
    public ?string $recordKeyOpen = null;

    /** The workspace that record was staged in, or 0 for the page itself. */
    #[Locked]
    public int $workspaceOpen = 0;

    /** The newest version somebody else recorded, so the browser can tell their save from this person's own. */
    #[Locked]
    public int $otherVersionOpen = 0;

    /** Who is editing the page now, while this person's own changes are refused because of it. */
    #[Locked]
    public ?string $notSavedBecauseOf = null;

    /** Who saved the page after this form last loaded or saved it, once a save was refused because of it. */
    #[Locked]
    public ?string $newerSaveBy = null;

    /** When this person saved the page in another tab, once a save was refused because of it. */
    #[Locked]
    public ?string $newerOwnSaveAt = null;

    /**
     * The set-aside changes that were put back in this form. Once the form is saved they are in the page.
     *
     * @var array{id: int, revision: string|null}|null
     */
    #[Locked]
    public ?array $restoredDraft = null;

    /** The workspace of a staged copy that refused this form. What is saved in that copy is asked about before the form replaces it. */
    #[Locked]
    public ?int $refusedByCopy = null;

    /** Set once the form shows the page to somebody who can only read it, so nothing in it is taken for their words. */
    #[Locked]
    public bool $openedForReading = false;

    /** Set while the last words typed are only in the browser, because the database refused to keep them. */
    #[Locked]
    public bool $wordsAreNotKept = false;

    /**
     * The last message that the page was saved or published. Each one has an id of its own: a closed message
     * stays closed in the browser, so the next one with the same id could arrive without being seen.
     */
    #[Locked]
    public ?string $publishedMessageId = null;

    protected bool $wasSavedInThisRequest = false;

    /** A host's panel need not ask before somebody leaves with unsaved words; the page editor always does. */
    protected ?bool $hasUnsavedDataChangesAlert = true;

    protected ?bool $isWaitingForReview = null;

    /** Asked for every field of the form, so it is worked out once for each request. */
    protected ?bool $opensForReading = null;

    /**
     * The fields this request sent back just as the form already held them. Kept by field,
     * because one request can carry a real edit as well.
     *
     * @var array<string, true>
     */
    protected array $unchangedFields = [];

    /** Set while Save draft saves, so the save cannot change the page's publish dates. */
    protected bool $keepsPublishDates = false;

    /** @var list<string> */
    protected $listeners = [
        'auditRestored',
    ];

    /** Whether the last save of the form went through, or null when nothing has saved it in this request. */
    private ?bool $formWasSaved = null;

    /** @var array<string, mixed> Where this request has kept the form so far, which stays when a save after it is undone. */
    private array $keptBesideSave = [];

    /** Whether the save in progress was to change what visitors see. */
    private bool $wasGoingLive = false;

    /** Set once a button's work is done in this request. Running the request again would then do that work twice. */
    private bool $hasRunAction = false;

    /** Set once the database refused the words in this request. Nobody is made to wait for that a second time. */
    private bool $wereWordsRefused = false;

    /** The translations as the browser sent them for the save in progress. */
    private mixed $typedTranslations = null;

    /** @var array<int, string> */
    private array $headerActionPlacement = [];

    /** @var list<Action> Ready to open, though no button or menu of the header shows them. */
    private array $unlistedHeaderActions = [];

    private ?PublishPanelViewData $publishViewData = null;

    /**
     * What this person may do with the page, kept only while the editor is drawn: every button asks it several
     * times, and nothing changes the page or its rights then. Null outside that time, so an action asks again.
     *
     * @var array<string, bool>|null
     */
    private ?array $answersWhileDrawing = null;

    /** @return class-string<PageResource> */
    #[Override]
    public static function getResource(): string
    {
        /** @var class-string<PageResource> $resource */
        $resource = AdminSurfaceLookup::resource(ResourceEnum::Page);

        return $resource;
    }

    #[Override]
    public function mount(int|string $record): void
    {
        $this->scratchDraftContext = self::AUTOSAVE_CONTEXT;
        parent::mount($record);

        $this->rememberSavedState();

        if (! $this->isTrashedRecord()) {
            AdoptAutosaveAsPageDraftAction::run($this->record);
        }

        // Somebody who can only read the page holds nobody else up, and sees it as visitors do.
        if ($this->opensForReading()) {
            $this->openedForReading = true;

            return;
        }

        $this->acquirePageLock();
        $this->runInRecordContext(function (): void {
            $this->openPageDraft();
            $this->restoreOwnAutosave();
        });
    }

    /** The editor that held the page's words when the form opened, while this person may use it. */
    public function wordsEditor(): ?OfferedPageEditorData
    {
        if ($this->wordsAreInAnotherEditor === false || ! $this->record instanceof Page) {
            return null;
        }

        $editors = resolve(ResolvePageEditorProviderAction::class);

        if ($this->wordsAreInAnotherEditor === null) {
            $this->wordsAreInAnotherEditor = $editors->wordsEditor($this->record) instanceof OfferedPageEditorData;
        }

        return $this->wordsAreInAnotherEditor ? $editors->offeredWordsEditor($this->record) : null;
    }

    #[Override]
    public function hydrate(): void
    {
        parent::hydrate();

        if ($this->scratchDraftContext === '') {
            $this->scratchDraftContext = self::AUTOSAVE_CONTEXT;
        }

        $kept = StoppedSave::keptOf($this->getId());

        foreach ($kept as $property => $value) {
            $this->{$property} = $value;
        }

        // This run may be stopped before it keeps anything itself: the next one still starts from here.
        $this->keptBesideSave = $kept;
    }

    /**
     * Where this request has kept what was typed, for when its save is undone and it runs again.
     *
     * @return array<string, mixed>
     */
    #[Unexposed]
    public function keptBesideSave(): array
    {
        return $this->keptBesideSave;
    }

    /** What somebody who pressed Publish has to know when the database stopped it. */
    #[Unexposed]
    public function stoppedSaveBody(): ?string
    {
        return $this->wasGoingLive ? (string) __('capell-admin::message.publish_stopped_body') : null;
    }

    /**
     * Filament looks a page's hooks up by its exact class. An article or event editor is
     * a page editor too, so it keeps the hooks added for this one, such as the autosave timer.
     *
     * @return array<string>
     */
    #[Override]
    public function getRenderHookScopes(): array
    {
        return array_values(array_unique([...parent::getRenderHookScopes(), self::class]));
    }

    public function hasPageHierarchy(): bool
    {
        $resource = static::getResource();

        return $resource::hasPageHierarchy();
    }

    #[Override]
    public function form(Schema $schema): Schema
    {
        $resource = static::getResource();

        // Read-only while the changed-page question is open, while nothing could hold this person's
        // changes for review, or while the page is in the bin, so nothing typed then is lost.
        return $resource::configuredForm($schema, ConfiguratorContextData::forEdit(
            ConfiguratorTypeEnum::Page,
            $resource::getResourceName(),
        ))->disabled(fn (): bool => $this->autosaveIsStale || $this->opensForReading() || $this->isTrashedRecord());
    }

    /**
     * A notice above the form comes and goes: publishing clears the stored copy of a page, and the notice about it with
     * it. Its place stays on the page, hidden while it is empty. Without it, Livewire takes the form for the notices,
     * builds everything below them again and lists each column of the tables twice.
     */
    #[Override]
    #[Unexposed]
    public function headerWidgets(Schema $schema): Schema
    {
        return parent::headerWidgets($schema)
            ->hidden(false)
            ->extraAttributes(fn (): array => ($this->cachedHeaderWidgetsSchemaComponents ??= $this->getWidgetsSchemaComponents($this->getHeaderWidgets())) === []
                ? ['hidden' => true]
                : []);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        // The lock and browser-draft notices usually render nothing, so they share
        // a gapless group with what follows instead of taking a row of their own;
        // a notice that shows keeps its own space below it.
        $components = resolve(AdminZoneRegistry::class)->resolve(
            AdminZone::PageEditContentBefore,
            AdminZoneContextData::pageEdit($this, AdminZone::PageEditContentBefore),
        );

        if ($this->hasCombinedRelationManagerTabsWithContent()) {
            $components[] = Group::make([
                $this->editingNoticeComponent(),
                $this->getRelationManagersContentComponent(),
            ])->key('page-editor-content')->gap(false);
        } else {
            $components[] = Group::make([
                $this->editingNoticeComponent(),
                $this->getFormContentComponent(),
            ])->key('page-editor-content')->gap(false);
            $components[] = $this->getRelationManagersContentComponent();
        }

        $components = [
            ...$components,
            ...resolve(AdminZoneRegistry::class)->resolve(
                AdminZone::PageEditContentAfter,
                AdminZoneContextData::pageEdit($this, AdminZone::PageEditContentAfter),
            ),
        ];

        return $schema->components($components);
    }

    #[Override]
    public function getRelationManagers(): array
    {
        $managers = $this->getAllRelationManagers();

        return array_filter(
            $managers,
            function (string|RelationGroup|RelationManagerConfiguration $manager): bool {
                if ($manager instanceof RelationGroup) {
                    return (bool) count($manager->ownerRecord($this->getRecord())->pageClass(static::class)->getManagers());
                }

                if (is_string($manager) && ! is_subclass_of($manager, RelationManager::class)) {
                    return false;
                }

                return $this->normalizeRelationManagerClass($manager)::canViewForRecord($this->getRecord(), static::class);
            },
        );
    }

    /**
     * An alert raised elsewhere on the page, such as deleting the last web
     * address, re-renders the editor so a header alerts widget that was left
     * out for having nothing to show appears.
     */
    #[On('refresh-alerts')]
    public function refreshHeaderAlerts(): void {}

    /**
     * @param  array<int, string>  $urls
     * @param  array<int, array<int, string>>  $descendantUrls
     */
    #[On('add-url-redirects')]
    public function addUrlRedirects(array $urls, array $descendantUrls = []): void
    {
        Gate::authorize('create', PageUrl::class);

        // A redirect from the page's old address changes what visitors reach.
        // Someone whose changes go to review has not changed the live address.
        if ($this->editsNeedReview()) {
            return;
        }

        $result = RecordPageUrlRedirectsAction::run(new PageUrlRedirectRequestData(
            page: $this->record,
            submittedUrls: $urls,
            expectedUrls: $this->urlChanges,
        ));

        $descendantResult = null;

        if ($descendantUrls !== [] && $this->descendantUrlChanges !== []) {
            $descendantResult = RecordDescendantUrlRedirectsAction::run(new DescendantUrlRedirectRequestData(
                page: $this->record,
                submittedUrls: $descendantUrls,
                expectedUrls: $this->descendantUrlChanges,
            ));
        }

        if ($result->acceptedCount === 0 && ($descendantResult === null || $descendantResult->acceptedCount === 0)) {
            return;
        }

        throw_if(
            $result->acceptedCount > 0 && $result->recordedCount === 0,
            InvalidArgumentException::class,
            'No valid languages found for URL redirects.',
        );

        $notification = Notification::make('url-redirects-added')
            ->title(__('capell-admin::message.url_redirects_added'))
            ->success();

        if ($descendantResult !== null && $descendantResult->recordedCount > 0) {
            $notification->body(__('capell-admin::message.descendant_url_redirects_added', [
                'count' => $descendantResult->recordedCount,
            ]));
        }

        $notification->send();

        $this->dispatch('close-notification', id: 'url-changes');

        $this->dispatch('refresh-relation')->to(UrlsRelationManager::class);
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        return new HtmlString(
            __('capell-admin::heading.edit_page_record', [
                'name' => e(Str::limit($this->recordTitleText(), 40) . ' - ' . $this->record->site->name),
            ]),
        );
    }

    /** The page's own name on every site. An extension may put more beside it, such as a way to another page. */
    #[Override]
    public function getHeading(): string|Htmlable
    {
        $name = e($this->recordTitleText());

        return resolve(AdminSchemaExtensionPipeline::class)->editRecordHeading(
            $this,
            new HtmlString('<span class="capell-record-name" title="' . $name . '">' . $name . '</span>'),
        );
    }

    /** Only what somebody has to act on, such as an address visitors cannot open. The address itself is under the title. */
    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        $states = $this->recordStates();

        return $states === []
            ? null
            : new HtmlString(view('capell-admin::components.record-state-summary', ['states' => $states])->render());
    }

    #[On('page-layout-changed')]
    public function layoutUpdated(int $id): void
    {
        $this->data['layout_id'] = $id;

        $this->record->layout_id = $id;

        $this->record->load('layout');
    }

    #[On('page-type-content-structure-updated')]
    public function pageTypeContentStructureUpdated(ContentStructure $contentStructure): void
    {
        // This listener persists the page directly, so it needs the same guards
        // as save(): a locked-out editor must not change the structure, and
        // neither may someone whose changes to this page go to review.
        $this->authorizeAccess();

        if ($this->isFormRefused()) {
            return;
        }

        // The content_structure_override save below records an event-sourced
        // revision (via the recording bridge) before the destructive translation
        // mutation, so the editor can roll back from the page history timeline.
        Notification::make('content-structure-updated')
            ->title(__('capell-admin::message.content_structure_updated'))
            ->body(__('capell-admin::message.content_structure_updated_body'))
            ->warning()
            ->persistent()
            ->send();

        CapellCoreHelper::clearType($this->record->blueprint->id);

        // Persist the mode as a per-page override (was previously a blueprint
        // mutation, which cloned the blueprint when shared and accumulated
        // orphans). The Page accessor prefers the override over the blueprint.
        $this->record->forceFill([
            'content_structure_override' => $contentStructure->value,
        ])->save();
        $this->record->refresh();
        $this->rememberSavedState();

        $translations = $this->withKeptImages($this->data ?? [])['translations'] ?? [];

        $persistedTranslations = $this->record->translations;

        foreach ($translations as $index => $translationData) {
            $this->data['translations'][$index]['content'] = MutateContentPresenterAction::run(
                $this->resolveTranslationContentForStructureUpdate($index, $translationData, $persistedTranslations),
                $contentStructure,
                force: true,
            );
        }

        // The loop above writes persisted, list-keyed content straight into the
        // state, so the editor would hold block `0` with stored (unformatted)
        // field values. Rebuild the form for the new structure and hydrate only
        // the content paths, as a fresh mount would (uuid-keyed builder items,
        // field formatters run). A full fill() would reload the translations
        // from the database and discard the editor's unsaved edits.
        $this->restoreRecoveredFormState($this->data ?? [], isReadByThisForm: true);

        // This tab saved the page, so what it autosaves from now on starts from that save.
        $this->runInRecordContext(fn () => $this->catchUpAutosaveToPage(RecordSaves::latest($this->record)));
    }

    public function saveAsDraft(): void
    {
        $this->authorizeAccess();

        if ($this->isSaveBlockedByUnansweredAutosave() || $this->isSaveBlockedByContentLock() || $this->isSaveBlockedByNewerSave()) {
            return;
        }

        $handler = $this->draftHandler();

        if ($handler !== null) {
            // A package's draft reads the form without saving it, so it is asked here.
            if (! $this->hasEveryUpload()) {
                return;
            }

            if (! $this->stagedByPackage(fn (): bool => $this->callDraftHandler($handler, 'saveAsDraft', $this))) {
                return;
            }

            $this->forgetRestoredDraft();
            $this->discardEditorScratchDraft();
            $this->notifyEditorSaved();

            return;
        }

        $this->save(shouldRedirect: false);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveAsDraftWithLocation(array $data): void
    {
        $this->authorizeAccess();

        if ($this->isSaveBlockedByUnansweredAutosave() || $this->isSaveBlockedByContentLock() || $this->isSaveBlockedByNewerSave()) {
            return;
        }

        $handler = $this->draftHandler();

        if ($handler !== null && $this->hasEveryUpload()) {
            if (! $this->stagedByPackage(fn (): bool => $this->callDraftHandler($handler, 'saveAsDraftWithLocation', $this, $data))) {
                return;
            }

            $this->forgetRestoredDraft();
            $this->discardEditorScratchDraft();
            $this->notifyEditorSaved();
        }
    }

    public function deletePageDraft(int $draftId): void
    {
        $handler = $this->draftHandler();

        if ($handler !== null) {
            $this->callDraftHandler($handler, 'deletePageDraft', $this, $draftId);
        }
    }

    public function redirectToLive(): void
    {
        $handler = $this->draftHandler();

        if ($handler !== null) {
            $this->callDraftHandler($handler, 'redirectToLive', $this);
        }
    }

    /**
     * Remove aggregate `*_count` attributes loaded by resolveRecord via
     * loadCount(). They aren't real columns; the copy-on-write replicate()
     * inside save() would otherwise try to persist them.
     */
    public function stripCountAttributes(Page $record): void
    {
        $attributes = $record->getAttributes();

        foreach (array_keys($attributes) as $attribute) {
            if (str_ends_with($attribute, '_count')) {
                $record->offsetUnset($attribute);
            }
        }
    }

    /**
     * After a publish gives an image its permanent address, the text editor sends that image
     * back with its empty settings filled in, and an empty paragraph where a text was empty.
     * That is no edit, so it must not start a new draft.
     */
    public function updatingData(mixed $value = null, ?string $key = null): void
    {
        if (blank($key)) {
            return;
        }

        // The text editor leaves out an empty list of words, as in an empty cell. Taking away nothing is no edit.
        if ($value === '__rm__' && blank(data_get($this->data, $key))) {
            $this->unchangedFields[$key] = true;

            return;
        }

        // Looked at inside a block, so that the settings of one block compare as they do in a whole text.
        $inBlock = fn (mixed $sent): mixed => $this->withoutEmptySettings([Str::afterLast($key, '.') => $sent]);

        if ($inBlock($value) === $inBlock(data_get($this->data, $key))) {
            $this->unchangedFields[$key] = true;
        }
    }

    public function updatedData(mixed $value = null, ?string $key = null): void
    {
        if (isset($this->unchangedFields[$key ?? ''])) {
            return;
        }

        // The browser's own recovery replaces the whole form and names images and files by uploads that are gone.
        if (blank($key) && is_array($this->data)) {
            $this->data = $this->withKeptImages($this->data);
            $this->hasEveryUpload(isRecovered: true);
            $this->runInRecordContext(fn () => $this->leaveOutDeletedFiles());
        }

        $this->keepWords();
    }

    /**
     * Called by the editor a few seconds after typing stops. It keeps the form in
     * this person's one autosaved draft of the page, overwriting the last one. It
     * never saves the page, so it never publishes and records no version.
     */
    public function autosave(): void
    {
        $user = $this->currentUser();

        if ($this->isTrashedRecord() || ! $user instanceof Authenticatable || ! Gate::forUser($user)->allows('update', $this->record)) {
            return;
        }

        $this->keepWords();
    }

    /**
     * Keeps the form as it is now for this person's preview and returns the preview's address. The page
     * itself, and its autosaved draft, stay as they are.
     */
    public function previewPage(): ?string
    {
        $user = $this->currentUser();
        $page = $this->record;

        if (! ReviewableRecords::includes($page)
            || $this->autosaveIsStale
            || $this->isTrashedRecord()
            || ! $user instanceof Authenticatable
            || ! Gate::forUser($user)->allows('update', $page)
            || ! $this->canPreviewLanguage()) {
            return null;
        }

        $this->runInRecordContext(function () use ($page, $user): void {
            $this->keepsPublishDates = true;

            try {
                $attributes = $this->mutateFormDataBeforeSave($this->form->getStateSnapshot());
            } finally {
                $this->keepsPublishDates = false;
            }

            PagePreviewDrafts::keep($page, $user, Arr::only($attributes, ['name', 'meta', 'layout_id']), $this->translationsAsSaved());
        });

        return IssuePagePreviewTokenAction::run($page, PagePreviewDrafts::MINUTES, $this->selectedLanguageId(), ownDraft: true);
    }

    /** A language added in the form has no stored words to preview until it is saved once. */
    public function canPreviewLanguage(): bool
    {
        $languageId = $this->selectedLanguageId();

        return $languageId === null
            || (ReviewableRecords::includes($this->record)
                && ResolvePageJourneyLanguageAction::run($this->record->site_id, $languageId) !== null
                && $this->record->translations()->where('language_id', $languageId)->exists());
    }

    /** What the header says when this person has no draft of their own; an unpublished or scheduled page says so elsewhere. */
    public function savedStatus(): ?string
    {
        return match (true) {
            $this->hasVisibilityState(PublishVisibilityStateEnum::published) => (string) __('capell-admin::scratch_drafts.published'),
            $this->hasVisibilityState(PublishVisibilityStateEnum::draft) => (string) __('capell-admin::scratch_drafts.autosaved'),
            default => null,
        };
    }

    /** The badge beside the name: where the page itself stands, whatever has been typed since. */
    public function headerState(): RecordStateData
    {
        $view = $this->publishView();

        return match (true) {
            $this->isTrashedRecord() => new RecordStateData(key: 'binned', label: (string) __('capell-admin::publish_panel.badge_binned'), color: 'danger'),
            $view->isScheduled() => new RecordStateData(
                key: 'scheduled',
                label: (string) __('capell-admin::publish_panel.badge_scheduled', ['date' => DisplayDate::dateTime($view->goesLiveAt, $view->timezone)]),
                color: 'warning',
            ),
            default => new RecordStateData(key: $view->status->value, label: $view->status->getLabel(), color: $view->status->getColor()),
        };
    }

    /** Whether visitors see, or will see, something else than the draft of the page. Otherwise all of it is a draft. */
    public function draftDiffersFromSite(): bool
    {
        return $this->hasVisibilityState(PublishVisibilityStateEnum::published, PublishVisibilityStateEnum::scheduled);
    }

    /** @param array<string, mixed> $data */
    #[On('page-scratch-draft-restored')]
    public function restoreEditorScratchDraft(int $pageId, array $data, ?int $draftId = null, ?string $revision = null, ?string $contentHash = null): void
    {
        $user = $this->currentUser();

        if ($pageId !== (int) $this->record->getKey()
            || ! $user instanceof Authenticatable
            || ! Gate::forUser($user)->allows('update', $this->record)
            || $this->opensForReading()
        ) {
            return;
        }

        $draft = null;

        if ($draftId !== null) {
            $draft = SiteAccess::current()->query(EditorScratchDraft::class)
                ->whereKey($draftId)->where('user_id', $user->getAuthIdentifier())
                ->where('site_id', $this->record->site_id)->where('record_type', $this->record->getMorphClass())
                ->where('record_id', $this->record->getKey())->where('locale', app()->getLocale())
                ->where(fn (Builder $query) => $query->where('context', 'page-editor')->orWhere('context', 'like', 'page-editor:%'))
                ->where('revision', $revision)->where('content_hash', $contentHash)
                ->where('expires_at', '>', now())->first();
            if ($draft === null || $draft->payload !== $data) {
                $this->dispatch('page-scratch-draft-updated', pageId: (int) $this->record->getKey());
                Notification::make('editor-scratch-draft-changed')->warning()->title(__('capell-admin::scratch_drafts.changed'))->send();

                return;
            }

            if ($draft->context === $this->scratchDraftContext) {
                $this->scratchDraftRevision = $draft->revision;
            }
        }

        // Looked up while the form still shows the page.
        $kept = KeptPageForm::own($draft);
        [$isOlder, $missing] = $kept instanceof KeptPageForm
            ? $this->runInRecordContext(fn (): array => $this->savesSinceAutosave($kept) === [] ? [false, []] : [true, $this->leftOutOfAutosave($kept)])
            : [false, []];

        $this->useDraftImages($data[self::AUTOSAVE_IMAGES_KEY] ?? null, $kept?->listsFilesOfEverybody() ?? false);
        $data = $this->runInRecordContext(fn (): array => $this->withLanguagesOfRecord($data));

        if (! $this->restoreRecoveredFormState($this->withUploadsBack($this->withoutAutosaveMeta($data), $this->data, $kept?->listsFilesOfEverybody() ?? false))) {
            return;
        }

        $this->restoresOverPageDraft();
        $this->restoredDraft = $draft instanceof EditorScratchDraft && $draft->context !== $this->scratchDraftContext
            ? ['id' => $draft->id, 'revision' => $draft->revision]
            : null;
        $this->refusedByCopy = $kept instanceof KeptPageForm ? $this->copyThatRefused($kept) : $this->refusedByCopy;
        $this->runInRecordContext(fn () => $this->leaveOutDeletedFiles());

        if ($isOlder) {
            Notification::make('editor-scratch-draft-older')
                ->warning()
                ->title(__('capell-admin::scratch_drafts.restored_older'))
                ->body(__('capell-admin::scratch_drafts.restored_older_body') . ($missing === []
                    ? ''
                    : ' ' . __('capell-admin::scratch_drafts.stale_missing', ['items' => implode(', ', $missing)])))
                ->persistent()
                ->send();
        }

        Notification::make('editor-scratch-draft-restored')
            ->success()
            ->title(__('capell-admin::scratch_drafts.restored'))
            ->send();
    }

    /**
     * "Restore browser changes". The copy goes back here and not as an update from the browser: the editors of
     * the blocks it replaces are still on screen then, and would write blocks without a type into the form.
     *
     * @param  array<string, mixed>  $data
     * @return bool whether the form took it, so the browser knows whether it may let go of its copy
     */
    public function restoreBrowserCopy(array $data): bool
    {
        $user = $this->currentUser();

        if ($this->autosaveIsStale
            || $this->opensForReading()
            || ! $user instanceof Authenticatable
            || ! Gate::forUser($user)->allows('update', $this->record)
        ) {
            return false;
        }

        return $this->runInRecordContext(function () use ($data): bool {
            $data = $this->withKeptImages($this->withLanguagesOfRecord($this->withoutAutosaveMeta($data)));

            if (! $this->restoreRecoveredFormState($this->withUploadsBack($data, $this->data))) {
                return false;
            }

            $this->restoredDraft = null;
            $this->leaveOutDeletedFiles();
            $this->restoresOverPageDraft();
            $this->saveScratchDraft();

            return true;
        });
    }

    /**
     * Publishing, scheduling or unpublishing changes the page's status, not this
     * person's unsaved edits, so the autosave stays. Publish and Save version
     * clear it themselves, through the save.
     */
    #[On('page-publish-state-changed')]
    public function discardPublishedEditorScratchDraft(int $pageId): void
    {
        if ($pageId === (int) $this->record->getKey()) {
            $this->dispatch('page-scratch-draft-updated', pageId: $pageId);
        }
    }

    /** Asked after a save was undone: whether this form is older than what the page holds now. */
    #[Unexposed]
    public function isSavedElsewhere(): bool
    {
        return $this->runInRecordContext(fn (): bool => $this->savesSinceOpen() !== []);
    }

    /**
     * The Publish panel beside the form changed the record in this same tab, so the form goes on from there.
     * A save made elsewhere before or after that is still newer than the form.
     */
    #[On('editor-record-changed-here')]
    public function followChangeInThisTab(int $recordId, int $before, int $after): void
    {
        if ($recordId !== (int) $this->record->getKey()) {
            return;
        }

        $this->runInRecordContext(function () use ($before, $after): void {
            if ($this->isCurrentAt($before) && $after <= RecordSaves::latest($this->record) && $this->otherEditorSinceOpen() === null) {
                $this->catchUpAutosaveToPage($after);
            }
        });
    }

    /**
     * An action of this editor, such as Unpublish or one of a package, may save the page. That save was made in
     * this tab, so the form goes on from it, unless the page had been saved elsewhere before.
     *
     * @param  array<string, mixed>  $arguments
     */
    #[Override]
    public function callMountedAction(array $arguments = []): mixed
    {
        $before = $this->runInRecordContext(fn (): int => RecordSaves::latest($this->record));

        $result = parent::callMountedAction($arguments);
        $this->hasRunAction = true;

        $this->runInRecordContext(function () use ($before): void {
            $after = RecordSaves::latest($this->record);

            if ($after !== $before && $this->isCurrentAt($before)) {
                $this->catchUpAutosaveToPage($after);
            }
        });

        return $result;
    }

    #[Override]
    public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void
    {
        $this->authorizeAccess();
        $this->formWasSaved = false;

        if ($this->isFormRefused()) {
            return;
        }

        if (! $this->publishesPageDraft()) {
            $this->recordingOneVersion(fn () => $this->runInRecordContext(fn () => parent::save($shouldRedirect, $shouldSendSavedNotification)));
            $this->rememberWhetherSaved();

            return;
        }

        $this->formWasSaved = $this->publishPageDraft('save');

        if (! $this->formWasSaved) {
            return;
        }

        if ($shouldSendSavedNotification) {
            $this->getSavedNotification()?->send();
        }

        $redirectUrl = $shouldRedirect ? $this->getRedirectUrl() : null;

        if (filled($redirectUrl)) {
            $this->redirect($redirectUrl, navigate: FilamentView::hasSpaMode($redirectUrl));
        }
    }

    /**
     * Whether this editor must stage the form's changes for review instead of
     * saving them to the page, because visitors see the page and this person
     * may not publish it. See {@see PageReviewGuard}.
     */
    public function editsNeedReview(): bool
    {
        return $this->answerWhileDrawing('review', fn (): bool => PageReviewGuard::requiresReview($this->currentUser(), $this->record));
    }

    public function rendering(): void
    {
        $this->answersWhileDrawing = [];
    }

    public function rendered(): void
    {
        $this->answersWhileDrawing = null;
    }

    /**
     * Whether the page opens for reading only: visitors see it or will, this person may not publish it, and
     * no installed package can hold their changes for review. A notice above the form says who can change it.
     */
    public function opensForReading(): bool
    {
        return $this->opensForReading ??= ! PageReviewGuard::canStage($this->record) && $this->editsNeedReview();
    }

    /**
     * Hooks the page editor's phone layout in capell-admin.css, which pins the header actions to
     * the bottom of the screen.
     *
     * @return array<string>
     */
    #[Override]
    public function getPageClasses(): array
    {
        return [...parent::getPageClasses(), 'capell-record-editor', 'capell-page-editor'];
    }

    #[Override]
    public function getFormActionsContentComponent(): Component
    {
        // The save buttons live in the header; the end of the form keeps the
        // note that changes are recovered if the page closes unexpectedly.
        return Group::make([
            Text::make(__('capell-admin::scratch_drafts.none'))
                ->color('gray')
                ->size(TextSize::ExtraSmall),
        ])->key('form-actions-with-recovery-note');
    }

    /**
     * The page editor header is fixed, whatever packages contribute or a
     * subclass appends: the single primary button with its arrow, then Preview
     * and More. Anything Core does not place goes under
     * More, so a new package cannot add another top-level or coloured button.
     */
    #[Override]
    public function cacheInteractsWithHeaderActions(): void
    {
        foreach ($this->arrangeHeaderActions($this->getHeaderActions()) as $action) {
            if ($action instanceof ActionGroup) {
                $action->livewire($this);

                if (! $action->getDropdownPlacement()) {
                    $action->dropdownPlacement('bottom-end');
                }

                /** @var array<string, Action> $flatActions */
                $flatActions = $action->getFlatActions();

                $this->mergeCachedActions($flatActions);
                $this->cachedHeaderActions[] = $action;

                continue;
            }

            $this->cacheAction($action);
            $this->cachedHeaderActions[] = $action;
        }

        foreach ($this->unlistedHeaderActions as $action) {
            $this->cacheAction($action);
        }
    }

    /**
     * Opens the History drawer. The publish panel dispatches this, so
     * the drawer opens without leaving the editor or losing unsaved changes.
     */
    #[On('open-version-history')]
    public function openVersionHistory(): void
    {
        $this->mountAction(self::VERSION_HISTORY_ACTION);
    }

    /**
     * Saves the form and, only when the save succeeded, makes the page live.
     * The save keeps every safeguard of a normal save: the content lock, the
     * validation and the impact confirmation shown before this runs.
     */
    public function saveAndPublish(): void
    {
        $this->authorizeAccess();

        // A page in the bin is restored first.
        if ($this->isTrashedRecord() || $this->isSaveBlockedByUnansweredAutosave() || $this->isSaveBlockedByContentLock() || $this->isSaveBlockedByNewerSave()) {
            return;
        }

        $actor = Auth::user();
        $record = $this->record;

        if (! $actor instanceof User || ! $record instanceof Publishable || ! PublishAbility::allows($actor, $record)) {
            Notification::make('page-publish-not-allowed')
                ->warning()
                ->title(__('capell-admin::message.publish_not_allowed'))
                ->send();

            return;
        }

        if (! $this->publishPageDraft('saveAndPublish', makesVisible: true)) {
            return;
        }

        $notification = Notification::make()
            ->success()
            ->title(__('capell-admin::message.published_notification'))
            ->send();

        $this->publishedMessageId = $notification->getId();

        $this->dispatch('page-publish-state-changed', pageId: (int) $this->record->getKey());
        $this->dispatch('page-editor-saved', pageId: (int) $this->record->getKey(), recordClass: $this->record::class);
        $this->dispatch('refresh-alerts');
    }

    /**
     * Saves the form without its notification or redirect and says whether it
     * saved. Validation errors are thrown as usual; a content lock or another
     * refusal returns false.
     */
    public function saveFormOnly(bool $notify = false): bool
    {
        $this->authorizeAccess();
        $this->formWasSaved = false;

        if ($this->isFormRefused()) {
            return false;
        }

        if ($this->publishesPageDraft()) {
            $isSaved = $this->publishPageDraft('saveVersion');

            if ($isSaved && $notify) {
                $this->getSavedNotification()?->send();
            }

            return $isSaved;
        }

        $this->wasSavedInThisRequest = false;

        $this->recordingOneVersion(fn () => $this->runInRecordContext(fn () => parent::save(shouldRedirect: false, shouldSendSavedNotification: $notify)));

        return $this->rememberWhetherSaved();
    }

    /**
     * Restoring a version from the History drawer replaces the page's
     * content, so the editor reloads rather than keep the old content in its
     * form, where a later save would write it back over the restored version.
     * The confirmation is sent with the redirect, so it shows once it has reloaded.
     */
    #[On('page-version-restored')]
    public function reloadAfterVersionRestore(int $pageId, string $direction = RollbackDirection::Back->value): void
    {
        if ($pageId !== (int) $this->record->getKey()) {
            return;
        }

        // An unanswered older autosave is kept: the reloaded editor asks about it again.
        // So is a draft that somebody else started or saved.
        if (! $this->autosaveIsStale && (! $this->usesPageDraft() || $this->colleaguesInPageDraft() === [])) {
            $this->discardEditorScratchDraft();
        }

        Notification::make()
            ->success()
            ->title(__((RollbackDirection::tryFrom($direction) ?? RollbackDirection::Back)->doneKey()))
            ->send();

        $this->redirect(static::getResource()::getUrl('edit', ['record' => $this->record]));
    }

    /**
     * Asked on opening the editor when the page changed after this person's
     * autosave. It cannot be dismissed: until they choose, the form is read-only,
     * nothing autosaves and nothing saves, so the older autosave stays as it was.
     */
    public function resolveStaleAutosaveAction(): Action
    {
        return Action::make('resolveStaleAutosave')
            ->modalHeading(__('capell-admin::scratch_drafts.stale_title'))
            ->modalDescription(function (): string {
                $draft = $this->ownAutosave();
                $time = $draft?->savedAt?->diffForHumans() ?? '';
                $ownSave = $draft instanceof KeptPageForm
                    ? $this->runInRecordContext(fn (): ?string => $this->ownSaveElsewhere($this->savesSinceAutosave($draft)))
                    : null;

                $isAboutCopy = $draft instanceof KeptPageForm && $this->copyThatRefused($draft) !== null
                    && $this->runInRecordContext(fn (): bool => $this->savesSinceAutosave($draft, withCopy: false) === []);

                $colleagues = $this->colleaguesInPageDraft();

                $question = match (true) {
                    $colleagues !== [] => $this->pageDraftSummary() . ' ' . $this->askAboutColleagues('stale', $colleagues),
                    $isAboutCopy => __('capell-admin::scratch_drafts.stale_body_copy', ['time' => $time]),
                    $ownSave === null => __('capell-admin::scratch_drafts.stale_body', ['time' => $time]),
                    default => __('capell-admin::scratch_drafts.stale_body_own', ['time' => $time, 'saved' => $ownSave]),
                };
                $missing = $draft instanceof KeptPageForm ? $this->runInRecordContext(fn (): array => $this->leftOutOfAutosave($draft)) : [];

                return $missing === []
                    ? $question
                    : $question . ' ' . __('capell-admin::scratch_drafts.stale_missing', ['items' => implode(', ', $missing)]);
            })
            ->modalIcon('heroicon-o-exclamation-triangle')
            ->modalIconColor('warning')
            ->modalWidth(Width::Large)
            ->modalCloseButton(false)
            ->closeModalByClickingAway(false)
            ->closeModalByEscaping(false)
            ->modalCancelAction(false)
            ->modalSubmitActionLabel(__('capell-admin::scratch_drafts.stale_keep_mine'))
            ->extraModalFooterActions([
                Action::make('useSavedPage')
                    ->label(__('capell-admin::scratch_drafts.stale_use_published'))
                    ->color('gray')
                    ->cancelParentActions()
                    ->action(function (Action $action): void {
                        $isSettled = $this->answersForAutosave(function (): bool {
                            $this->useSavedPageOverAutosave();

                            return true;
                        });

                        if (! $isSettled) {
                            $action->halt();
                        }
                    }),
            ])
            ->action(function (Action $action): void {
                if (! $this->answersForAutosave($this->keepOwnAutosave(...))) {
                    $action->halt();
                }
            });
    }

    /** Asked when the live page changed after the draft was started, before the draft replaces those changes. */
    public function publishOverLiveChangesAction(): Action
    {
        return Action::make('publishOverLiveChanges')
            ->modalHeading(__('capell-admin::page_drafts.live_changed_title'))
            ->modalDescription(fn (): string => __('capell-admin::page_drafts.live_changed_body', ['changes' => implode(', ', $this->liveChanges)]))
            ->modalIcon('heroicon-o-exclamation-triangle')
            ->modalIconColor('warning')
            ->modalSubmitActionLabel(__('capell-admin::page_drafts.live_changed_replace'))
            ->requiresConfirmation()
            ->action(function (): void {
                $this->acceptedLiveChanges = array_keys($this->liveChanges);

                match ($this->refusedSave) {
                    'saveAndPublish' => $this->saveAndPublish(),
                    'saveVersion' => $this->saveWithoutPublishing(notify: true),
                    default => $this->save(),
                };
            });
    }

    public function deleteKeptWordsAction(): Action
    {
        return Action::make('deleteKeptWords')
            ->label(__('capell-admin::scratch_drafts.kept_discard'))
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::scratch_drafts.kept_discard_title'))
            ->modalDescription(__('capell-admin::scratch_drafts.kept_discard_body'))
            ->modalSubmitActionLabel(__('capell-admin::scratch_drafts.kept_discard'))
            ->visible(fn (): bool => $this->openedForReading && $this->keptDrafts()->isNotEmpty())
            ->action(function (): void {
                $this->keptDrafts()->each(static fn (EditorScratchDraft $draft): ?bool => $draft->delete());
                Notification::make('kept-words-deleted')->success()->title(__('capell-admin::scratch_drafts.kept_discarded'))->send();
            });
    }

    /**
     * A staged copy's translations and addresses live in its workspace, so the
     * form reads them there.
     */
    #[Override]
    protected function fillForm(): void
    {
        $this->runInRecordContext(fn () => parent::fillForm());
    }

    #[Override]
    protected function getSavedNotification(): ?Notification
    {
        $notification = parent::getSavedNotification();

        if (! $notification instanceof Notification) {
            return null;
        }

        // The editor takes this message away once something newer is typed.
        $this->publishedMessageId = $notification->getId();

        $status = $this->savedStatus();

        if ($status !== null) {
            $notification->title($status);
        }

        $pageUrlString = $this->liveUrl();

        if ($pageUrlString !== null) {
            $notification->actions(
                array_merge(
                    $notification->getActions(),
                    [
                        Action::make('view-page')
                            ->label(__('capell-admin::button.view_page'))
                            ->url($pageUrlString)
                            ->openUrlInNewTab()
                            ->button(),
                    ],
                ),
            );
        }

        return $notification;
    }

    protected function afterSave(): void
    {
        $this->wasSavedInThisRequest = true;
        $this->publishViewData = null;

        /** @var Pageable<Model> $page */
        $page = $this->record;

        SavePageAuthoringAction::run(new PageAuthoringInputData(
            page: $page,
            formData: PageTranslationsRepeater::withoutUnwritten($this->getSchema('form'), is_array($this->data) ? $this->data : []),
            previousUrls: [],
            recordRedirects: true,
        ));

        // The rewrite event can be emitted by the page observer or by the
        // translation lifecycle listener while authoring data is saved. Read
        // the accumulated state only after that work has completed.
        $this->applyPageUrlRewrite($page);

        $this->forgetRestoredDraft();

        // The shared draft goes with everything in it, once all of it is live.
        if ($this->usesPageDraft()) {
            $this->forgetPreview();
        } else {
            $this->discardEditorScratchDraft();
        }

        $this->notifyEditorSaved();

        $this->dispatch('refresh-alerts');

        $this->dispatch('refresh-seo-audit');

        $this->dispatch('refresh-relation')->to(UrlsRelationManager::class);

        $this->notifyUrlChanges();

        $this->notifyEditRecordHeadingSaved();

        CapellCore::subscriberManager()->notifySubscribers(ListenerEnum::AfterSave, $this);

        // Words typed while the save ran stay in the browser only where its answer fits what was sent.
        if (is_array($this->data) && is_array($this->data['translations'] ?? null)) {
            $this->data['translations'] = RenderedStateBindings::inTypedShape($this->typedTranslations, $this->data['translations']);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    #[Override]
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data = parent::mutateFormDataBeforeSave($data);

        unset($data['translations']);

        if ($this->keepsPublishDates) {
            unset($data['visible_from'], $data['visible_until']);
        }

        // Keep stored meta and admin values that no field on this form owns (an extension
        // that is not installed, or an import). Keys a field owns stay as the form leaves them, so
        // clearing a field that skips saving when empty still removes its value.
        foreach (['meta', 'admin'] as $attribute) {
            // Articles, events and other kinds of page need not have both.
            if (! is_array($data[$attribute] ?? null)) {
                continue;
            }

            $stored = $this->record->getAttribute($attribute);

            if (is_array($stored)) {
                $data[$attribute] = array_replace(
                    array_diff_key($stored, $this->formOwnedKeys($attribute)),
                    $data[$attribute],
                );
            }
        }

        return $data;
    }

    protected function afterValidate(): void
    {
        ValidatePageAuthoringAction::run(
            formData: PageTranslationsRepeater::withoutUnwritten($this->getSchema('form'), is_array($this->data) ? $this->data : []),
            page: $this->record,
            operation: 'save',
        );
    }

    // Ideally wanted to do this beforeSave but the relation records are updated before then.
    protected function beforeValidate(): void
    {
        if (! $this->hasEveryUpload()) {
            $this->halt();
        }

        if ($this->hasPageHierarchy() && ! $this->validateParentLanguages()) {
            $this->halt();
        }
    }

    #[Override]
    protected function getHeaderActions(): array
    {
        return $this->getBaseHeaderActions();
    }

    /**
     * Form actions are never shown under the form: the header holds the only
     * save buttons, whichever form action position the admin settings choose.
     *
     * @return array<Action | ActionGroup>
     */
    #[Override]
    protected function getFormActions(): array
    {
        return [];
    }

    /**
     * Every action the editor offers, with Core's own placed in their slot.
     * {@see arrangeHeaderActions()} turns this list into the header.
     *
     * @return list<Action|ActionGroup>
     */
    protected function getBaseHeaderActions(): array
    {
        $this->headerActionPlacement = [];

        $pipeline = resolve(AdminSchemaExtensionPipeline::class);

        // Only header contributions are screened for the content blocks
        // conversion: reading a form action's label here, before it has a
        // record, would break actions whose label needs the page.
        $contributed = collect([
            ...$pipeline->resourceHeaderActions(static::class),
            ...$pipeline->pageHeaderActions(),
        ])
            ->reject(fn (Action|ActionGroup $action): bool => $action instanceof Action && $this->isContentBlocksConversionHeaderAction($action))
            ->push(...$this->getPageEditExtenderFormActions())
            ->values();

        $actions = [];

        foreach ([...$pipeline->pagePreviewActions(), PreviewDraftPageHeaderAction::make()] as $action) {
            $actions[] = $this->place($action, self::SLOT_PREVIEW);
        }

        foreach ($contributed as $action) {
            $actions[] = $this->place($this->prepareContributedAction($action), $this->contributedActionSlot($action, $contributed->all()));
        }

        $hierarchy = $this->hasPageHierarchy();

        // Add sub-page is in the list of the page's children, whose button opens this action. A page
        // without children, such as an article, has New page here.
        $actions[] = $this->place(
            CreatePageAction::make()
                ->label($hierarchy ? __('capell-admin::button.add_sub_page') : __('capell-admin::button.new_page'))
                ->arguments($hierarchy ? ['parent_id' => $this->record->getKey()] : [])
                ->redirectAfterCreate(),
            $hierarchy ? self::SLOT_UNLISTED : self::SLOT_MENU_PAGE,
        );

        // History is a link in the Publish panel, which opens this action. A page in the bin has no such panel.
        $actions[] = $this->place(
            $this->versionHistoryAction(),
            PublishStatusPanel::linksToHistoryOf($this->record) && ! $this->isTrashedRecord() ? self::SLOT_UNLISTED : self::SLOT_MENU_PAGE,
        );

        foreach ([
            ReplicatePageAction::make(),
            $this->discardMyChangesAction(),
            $this->convertContentToHtmlAction(),
        ] as $action) {
            $actions[] = $this->place($action, self::SLOT_MENU_PAGE);
        }

        foreach ([ReviewAiContentHeaderAction::make(), $this->takeOverContentLockAction()] as $action) {
            $actions[] = $this->place($action, self::SLOT_MENU_CONTRIBUTED);
        }

        $developerHeading = MenuHeading::make('developerTools')
            ->label(__('capell-admin::button.for_developers'))
            ->visible(fn (): bool => DeveloperTools::shownTo(auth()->user()));

        foreach ([$developerHeading, FrontendResourceDiagnosticsHeaderAction::make(), FrontendSourceMapHeaderAction::make()] as $action) {
            $actions[] = $this->place($action, self::SLOT_MENU_DIAGNOSTICS);
        }

        foreach ([$this->deletePageAction(), ForceDeleteAction::make()->icon('heroicon-m-trash')] as $action) {
            $actions[] = $this->place($action, self::SLOT_MENU_DANGER);
        }

        // A restored page opens afresh: its form can be typed in again, and Publish takes the place of Restore.
        $restore = RestorePageAction::make()
            ->icon('heroicon-m-arrow-uturn-left')
            ->hidden(fn (): bool => $this->editsNeedReview())
            ->successRedirectUrl(fn (): string => static::getResource()::getUrl('edit', ['record' => $this->record]));

        foreach ([$this->getPageSaveFormAction(), $this->sendForReviewAction(), $restore] as $action) {
            $actions[] = $this->place($action, self::SLOT_PRIMARY);
        }

        // Someone who cannot publish has Save version behind the arrow of Send for review, a review
        // package's or Core's own. Without either it is the button itself: see arrangeHeaderActions().
        $actions[] = $this->place($this->saveDraftAction(), $this->canPublishRecord() ? self::SLOT_PUBLISH_MENU : self::SLOT_PRIMARY);

        foreach ([
            $this->schedulePublishAction(),
            $this->cancelScheduleAction(),
            $this->scheduleUnpublishAction(),
            $this->cancelScheduledUnpublishAction(),
            $this->unpublishPageAction(),
        ] as $action) {
            $actions[] = $this->place($action, self::SLOT_PUBLISH_MENU);
        }

        return $actions;
    }

    /**
     * The one header layout, never more than three controls: the primary button with
     * its arrow, Preview, and More last. Of the primary buttons, the first visible one
     * in {@see PRIMARY_PRIORITY} order is the only coloured one. More never repeats
     * what the screen shows already.
     *
     * @param  array<Action|ActionGroup>  $actions
     * @return list<Action|ActionGroup>
     */
    protected function arrangeHeaderActions(array $actions): array
    {
        $slots = [];

        foreach ($actions as $action) {
            $slot = $this->headerActionPlacement[spl_object_id($action)] ?? self::SLOT_MENU_CONTRIBUTED;
            $slots[$slot][] = $action;
        }

        // Whatever saves or publishes, and a package's own button for it wherever it stands.
        $this->holdSavesDuringUploads([
            ...$slots[self::SLOT_PRIMARY] ?? [],
            ...$slots[self::SLOT_PUBLISH_MENU] ?? [],
            ...array_filter($slots[self::SLOT_MENU_CONTRIBUTED] ?? [], static fn (Action|ActionGroup $action): bool => $action instanceof Action && in_array($action->getName(), ['submitPageForReview', 'saveAsDraft'], true)),
        ]);

        foreach ($slots[self::SLOT_PREVIEW] ?? [] as $action) {
            $action->color('gray');
        }

        // One Preview in the header: a package's live preview ("Preview changes")
        // when it is shown, else Core's "Preview". It takes the place of any other.
        $previews = $slots[self::SLOT_PREVIEW] ?? [];
        $headerPreview = collect($previews)
            ->filter(fn (Action|ActionGroup $action): bool => $action instanceof Action && $action->livewire($this)->isVisible())
            ->sortBy(fn (Action|ActionGroup $action): int => $action instanceof Action && $action->getName() === PreviewDraftPageHeaderAction::getDefaultName() ? 1 : 0)
            ->first();
        $slots[self::SLOT_PREVIEW] = $headerPreview === null ? $previews : [$headerPreview];

        // On a phone the icon alone, with its name as a hint and for screen readers.
        if ($headerPreview instanceof Action) {
            $headerPreview->button()->labeledFrom('sm')->icon($headerPreview->getIcon() ?? Heroicon::OutlinedEye);

            if (blank($headerPreview->getTooltip())) {
                $headerPreview->tooltip(fn (Action $action): string|Htmlable|null => $action->getLabel());
            }
        }

        $this->unlistedHeaderActions = array_values(array_filter(
            [
                ...$headerPreview === null ? [] : array_filter($previews, static fn (Action|ActionGroup $action): bool => $action !== $headerPreview),
                ...$slots[self::SLOT_UNLISTED] ?? [],
            ],
            static fn (Action|ActionGroup $action): bool => $action instanceof Action,
        ));

        $saveSlot = collect($slots[self::SLOT_PRIMARY] ?? [])
            ->filter(fn (Action|ActionGroup $action): bool => $action instanceof Action)
            ->sortBy(fn (Action $action): int => in_array($action->getName(), self::PRIMARY_PRIORITY, true)
                ? (int) array_search($action->getName(), self::PRIMARY_PRIORITY, true)
                : count(self::PRIMARY_PRIORITY))
            ->values();

        foreach ($saveSlot as $action) {
            $action->livewire($this)->color(fn (): string => $this->primaryHeaderActionName(array_values($saveSlot->all())) === $action->getName() ? 'primary' : 'gray');
        }

        // One main button. The others wait behind its arrow, with Schedule, Unpublish and Save version.
        $mainName = $this->primaryHeaderActionName(array_values($saveSlot->all()));
        $mainButton = $saveSlot->filter(fn (Action $action): bool => $action->getName() === $mainName);
        $otherButtons = $saveSlot->reject(fn (Action $action): bool => $action->getName() === $mainName);

        $publishMenuActions = [...$otherButtons->values()->all(), ...$slots[self::SLOT_PUBLISH_MENU] ?? []];
        // Somebody who cannot publish has one thing there, so the arrow is named after it.
        $publishMenuLabel = fn (): string|Htmlable|null => $this->canPublishRecord()
            ? (string) __('capell-admin::button.publish_options')
            : $otherButtons->first(fn (Action $action): bool => $action->isVisible())?->getLabel();
        $publishMenu = $publishMenuActions === []
            ? []
            : [
                ActionGroup::make($publishMenuActions)
                    ->label($publishMenuLabel)
                    ->tooltip($publishMenuLabel)
                    ->icon('heroicon-m-chevron-down')
                    ->iconButton()
                    ->color('gray')
                    ->dropdownPlacement('bottom-end')
                    ->dropdownMaxHeight(ArrangeHeaderActions::MENU_MAX_HEIGHT)
                    ->extraAttributes(['data-publish-menu' => true]),
            ];

        $menu = array_values(array_filter([
            $slots[self::SLOT_MENU_PAGE] ?? [],
            $slots[self::SLOT_MENU_CONTRIBUTED] ?? [],
            $slots[self::SLOT_MENU_DANGER] ?? [],
            $slots[self::SLOT_MENU_DIAGNOSTICS] ?? [],
        ]));

        return [
            ...$mainButton->values()->all(),
            ...$publishMenu,
            ...$slots[self::SLOT_PREVIEW],
            ActionGroup::make(array_map(
                static fn (array $group): ActionGroup => ActionGroup::make($group)->dropdown(false),
                $menu,
            ))
                ->label(__('capell-admin::button.more'))
                ->icon('heroicon-m-ellipsis-vertical')
                ->button()
                ->color('gray')
                ->dropdownPlacement('bottom-end')
                ->dropdownMaxHeight(ArrangeHeaderActions::MENU_MAX_HEIGHT),
        ];
    }

    /**
     * The one primary button, "Publish". On a page visitors cannot see (a draft, or
     * one that was unpublished or reached its end date) it saves, then makes the page
     * live, and only people who can publish see it. On a live or scheduled page it
     * puts the autosaved changes on the page and leaves its dates as they are.
     * Someone whose changes go to review sees Send for review instead, and a
     * workspace copy the workspace's own buttons.
     */
    protected function getPageSaveFormAction(): Action
    {
        return $this->withImpactConfirmation(Action::make('save'), confirmsPublish: true)
            ->label(__('capell-admin::button.publish'))
            ->disabled(fn (): bool => $this->autosaveIsStale)
            // Cmd/Ctrl+S only ever saves: it is bound here only where this button saves.
            ->keyBindings(fn (): ?array => $this->needsPublishing() || $this->isWorkspaceRow() || $this->editsNeedReview() ? null : ['mod+s'])
            ->visible(fn (): bool => ! $this->isTrashedRecord()
                && ! $this->isWorkspaceRow()
                && ! $this->editsNeedReview()
                && (! $this->needsPublishing() || ($this->canPublishRecord() && (! $this->isDraftRecord() || ! $this->isHeaderActionVisible('publish')))))
            ->action(function (): void {
                if ($this->needsPublishing()) {
                    $this->saveAndPublish();

                    return;
                }

                $this->save();
            });
    }

    /**
     * "Save version" in the Publish button's menu. On a page visitors cannot see, or
     * a staged copy, it saves the record where it is as one version, with no dialog,
     * never changes its publish dates and clears the autosave. For someone whose changes go to
     * review it keeps them in a staged copy for review instead. Anyone else has
     * no Save version on a page visitors see: saving it would change what they
     * see, which only Publish does. Content lock, update authorisation, validation and the impact
     * confirmation apply as to any save.
     */
    protected function saveDraftAction(): Action
    {
        return $this->withImpactConfirmation(Action::make('saveDraft'))
            ->label(__('capell-admin::button.save_version'))
            ->disabled(fn (): bool => $this->autosaveIsStale)
            ->icon('heroicon-m-bookmark')
            ->keyBindings(fn (): ?array => $this->needsPublishing() || $this->isWorkspaceRow() || $this->editsNeedReview() ? ['mod+s'] : null)
            ->visible(fn (): bool => ! $this->isTrashedRecord()
                && ($this->needsPublishing() || ($this->editsNeedReview() && ! $this->opensForReading()) || ($this->isWorkspaceRow() && $this->canSaveWorkspaceRow())))
            ->action(function (): void {
                if ($this->editsNeedReview()) {
                    $this->stageEditsForReview(submit: false);

                    return;
                }

                $this->saveWithoutPublishing(notify: true);
            });
    }

    /**
     * Deletes this person's autosaved changes and reloads the editor on the page as it was last saved, which
     * for a live page is what visitors see. The editor reloads because a text editor keeps its own copy of
     * the words.
     */
    protected function discardMyChangesAction(): Action
    {
        return Action::make('discardMyChanges')
            ->label(__('capell-admin::button.discard_my_changes'))
            ->icon('heroicon-m-arrow-uturn-left')
            ->visible(fn (): bool => $this->autosavedAt !== null && ! $this->autosaveIsStale && ! $this->isTrashedRecord())
            ->requiresConfirmation()
            ->color('danger')
            ->modalHeading(__('capell-admin::scratch_drafts.discard_mine_title'))
            ->modalDescription(fn (): string => ($this->usesPageDraft() ? $this->pageDraftSummary() . ' ' : '')
                . ($this->colleaguesInPageDraft() === [] ? '' : $this->askAboutColleagues('discard', $this->colleaguesInPageDraft()) . ' ') . ($this->hasVisibilityState(PublishVisibilityStateEnum::published)
                ? __('capell-admin::scratch_drafts.discard_mine_live')
                : __('capell-admin::scratch_drafts.discard_mine_saved')))
            ->modalSubmitActionLabel(__('capell-admin::button.discard_my_changes'))
            ->action(function (): void {
                if ($this->usesPageDraft() && ! $this->discardPageDraft()) {
                    return;
                }

                $this->discardEditorScratchDraft();

                Notification::make('my-changes-discarded')
                    ->success()
                    ->title(__('capell-admin::scratch_drafts.discarded_mine'))
                    ->send();

                $this->redirect(static::getResource()::getUrl('edit', ['record' => $this->record]));
            });
    }

    /**
     * "Send for review", the primary button of somebody who may edit this page but not publish it, while
     * visitors cannot see it. It saves the page where it is and hands it to the people who may publish it.
     * A review package's own button is used instead when it shows one.
     */
    protected function sendForReviewAction(): Action
    {
        return $this->withImpactConfirmation(Action::make('sendForReview'))
            ->label(fn (): string => $this->isWaitingForReview() ? __('capell-admin::button.waiting_for_review') : __('capell-admin::button.send_for_review'))
            ->disabled(fn (): bool => $this->autosaveIsStale || $this->isWaitingForReview())
            ->visible(fn (): bool => ReviewableRecords::includes($this->record)
                && ! $this->isTrashedRecord()
                && $this->needsPublishing()
                && ! $this->canPublishRecord()
                && ! $this->editsNeedReview()
                && Gate::allows('update', $this->record)
                && ! $this->isHeaderActionVisible('submitPageForReview'))
            ->action(function (): void {
                $sender = Auth::user();

                if (! $sender instanceof User || ! ReviewableRecords::includes($this->record) || ! $this->saveWithoutPublishing(notify: false)) {
                    return;
                }

                $sent = SendPageForReviewAction::run($this->record, $sender);
                $this->isWaitingForReview = null;

                // Save version is the main button from here on.
                $this->cachedHeaderActions = [];
                $this->cacheInteractsWithHeaderActions();

                Notification::make('page-sent-for-review')
                    ->success()
                    ->title($sent->wasAlreadyWaiting ? __('capell-admin::message.page_review_already_waiting') : __('capell-admin::message.page_sent_for_review'))
                    ->body(match (true) {
                        $sent->wasAlreadyWaiting => __('capell-admin::message.page_review_already_waiting_body'),
                        $sent->peopleTold > 0 => trans_choice('capell-admin::message.page_sent_for_review_body', $sent->peopleTold, ['count' => $sent->peopleTold]),
                        default => __('capell-admin::message.page_sent_for_review_nobody_told'),
                    })
                    ->send();

                $this->notifyEditorSaved();
            });
    }

    /**
     * "Schedule" in the Publish button's menu: saves a page that is off the site, then
     * sets when it goes live. On a scheduled page it changes the date.
     */
    protected function schedulePublishAction(): Action
    {
        return Action::make('schedulePublish')
            ->label(fn (): string => $this->publishView()->isScheduled()
                ? __('capell-admin::publish_panel.reschedule')
                : __('capell-admin::button.schedule'))
            ->icon('heroicon-m-calendar')
            ->visible(fn (): bool => $this->canChangePublication()
                && ! $this->publishView()->isLive())
            ->modalDescription(fn (): ?string => $this->setupAdviceWarning())
            ->fillForm(fn (): array => ['publish_at' => $this->publishView()->goesLiveAt?->toDateTimeString()])
            ->schema([
                ScheduleDateTimePicker::make('publish_at')
                    ->label(__('capell-admin::publish_panel.schedule'))
                    ->zone(fn (): string => $this->publishView()->timezone),
            ])
            ->action(function (array $data): void {
                // The form's own look comes after this save has started its transaction.
                $this->rememberStored();
                $this->recordingOneVersion(fn () => $this->saveAndSchedule((string) $data['publish_at']));
            });
    }

    /** Takes a scheduled page back to draft, so it does not go live. */
    protected function cancelScheduleAction(): Action
    {
        return Action::make('cancelSchedule')
            ->label(__('capell-admin::button.cancel_schedule'))
            ->icon('heroicon-m-arrow-uturn-left')
            ->visible(fn (): bool => $this->canChangePublication() && $this->publishView()->isScheduled())
            ->requiresConfirmation()
            ->action(fn () => $this->changePublication(
                fn (Model&Publishable $record, User $actor): PublicationTransitionResultData => RevertRecordToDraftAction::run($record, $actor),
                __('capell-admin::message.reverted_to_draft_notification'),
            ));
    }

    protected function scheduleUnpublishAction(): Action
    {
        return Action::make('scheduleUnpublish')
            ->label(fn (): string => $this->publishView()->hasScheduledUnpublish()
                ? __('capell-admin::button.change_unpublish_date')
                : __('capell-admin::publish_panel.schedule_unpublish'))
            ->icon('heroicon-m-calendar-days')
            ->visible(fn (): bool => $this->canChangePublication()
                && ($this->publishView()->isLive() || $this->publishView()->isScheduled()))
            ->fillForm(fn (): array => ['unpublish_at' => $this->publishView()->expiresAt?->toDateTimeString()])
            ->schema([
                ScheduleDateTimePicker::make('unpublish_at')
                    ->label(__('capell-admin::publish_panel.expires'))
                    ->zone(fn (): string => $this->publishView()->timezone),
            ])
            ->action(fn (array $data) => $this->changePublication(
                fn (Model&Publishable $record, User $actor): PublicationTransitionResultData => ScheduleRecordUnpublishAction::run(
                    $record,
                    $actor,
                    CarbonImmutable::parse((string) $data['unpublish_at']),
                ),
                __('capell-admin::message.scheduled_unpublish_notification'),
                (string) $data['unpublish_at'],
            ));
    }

    protected function cancelScheduledUnpublishAction(): Action
    {
        return Action::make('cancelScheduledUnpublish')
            ->label(__('capell-admin::button.cancel_scheduled_unpublish'))
            ->icon('heroicon-m-x-mark')
            ->visible(fn (): bool => $this->canChangePublication() && $this->publishView()->hasScheduledUnpublish())
            ->requiresConfirmation()
            ->action(fn () => $this->changePublication(
                fn (Model&Publishable $record, User $actor): PublishVisibilityActionResultData => CancelScheduledRecordUnpublishAction::run($record, $actor),
                __('capell-admin::message.scheduled_unpublish_cancelled_notification'),
            ));
    }

    /** Takes a live page off the site. The editor's unsaved edits stay in their autosave. */
    protected function unpublishPageAction(): Action
    {
        return Action::make('unpublishPage')
            ->label(__('capell-admin::button.unpublish'))
            ->icon('heroicon-m-eye-slash')
            ->color('danger')
            ->visible(fn (): bool => $this->canChangePublication() && $this->publishView()->isLive())
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::button.unpublish'))
            ->modalDescription(__('capell-admin::message.unpublish_page_confirmation'))
            ->action(fn () => $this->changePublication(
                fn (Model&Publishable $record, User $actor): PublicationTransitionResultData => UnpublishRecordAction::run($record, $actor),
                __('capell-admin::message.unpublished_notification'),
            ));
    }

    /**
     * Blocks to HTML is destructive: only the text survives, and block types are
     * dropped. A revision is recorded first, but the editor must still choose it
     * deliberately, so it sits under More behind a confirmation.
     */
    protected function convertContentToHtmlAction(): Action
    {
        return Action::make('convertContentToHtml')
            ->label(__('capell-admin::button.convert_content_to_html'))
            ->icon('heroicon-m-document-text')
            ->visible(fn (): bool => $this->record->content_structure === ContentStructure::Blocks
                && ! $this->isTrashedRecord()
                && ! $this->editsNeedReview())
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-exclamation-triangle')
            ->modalIconColor('danger')
            ->modalHeading(__('capell-admin::button.convert_content_to_html_confirm_heading'))
            ->modalDescription(__('capell-admin::button.convert_content_to_html_confirm_body'))
            ->modalSubmitActionLabel(__('capell-admin::button.convert_content_to_html_confirm_submit'))
            ->modalSubmitAction(fn (Action $action): Action => $action->color('danger'))
            ->action(fn () => $this->pageTypeContentStructureUpdated(ContentStructure::Html));
    }

    protected function versionHistoryAction(): Action
    {
        return Action::make(self::VERSION_HISTORY_ACTION)
            ->label(__('capell-admin::event-sourcing.version_history'))
            ->icon('heroicon-o-clock')
            ->visible(fn (): bool => $this->hasVersionHistory())
            ->slideOver()
            ->modalHeading(__('capell-admin::event-sourcing.version_history'))
            ->modalDescription(__('capell-admin::event-sourcing.version_history_description'))
            ->modalContent(function (): ViewContract {
                /** @var view-string $view */
                $view = 'capell-admin::filament.actions.version-history';

                return view($view, [
                    'record' => $this->record,
                    'pageClass' => static::class,
                    'showsActivity' => ActivityHistoryRelationManager::canViewForRecord($this->record, static::class),
                    'autosavedAt' => $this->autosavedAt === null ? null : CarbonImmutable::parse($this->autosavedAt),
                    'draftSummary' => $this->usesPageDraft() ? $this->pageDraftSummary() : null,
                ]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('capell-admin::button.close'))
            ->extraModalFooterActions([
                RevisionsHeaderAction::make(),
            ]);
    }

    protected function hasVersionHistory(): bool
    {
        return EventSourcedHistoryRelationManager::canViewForRecord($this->record, static::class);
    }

    /**
     * Saving opens the impact confirmation only when other content or public
     * URLs depend on this page; an isolated page saves straight away.
     */
    protected function saveAffectsOtherContent(): bool
    {
        if (! Gate::allows('update', $this->record)) {
            return false;
        }

        $impact = BuildRecordImpactPreviewAction::run($this->record);

        return $impact !== null && $impact->groups !== [];
    }

    /**
     * @return array<Action | ActionGroup>
     */
    protected function getPageEditExtenderFormActions(): array
    {
        $stableActions = resolve(AdminZoneRegistry::class)->resolve(
            AdminZone::PageEditFormActions,
            AdminZoneContextData::pageEdit($this),
        );

        return [
            ...$stableActions,
            ...collect(app()->tagged(PageEditExtender::TAG))
                ->flatMap(fn (PageEditExtender $extender): array => $extender->getFormActions())
                ->all(),
        ];
    }

    #[Override]
    protected function getHeaderWidgets(): array
    {
        $stableWidgets = resolve(AdminZoneRegistry::class)->resolve(
            AdminZone::PageEditHeaderWidgets,
            AdminZoneContextData::pageEdit($this, AdminZone::PageEditHeaderWidgets),
        );

        $widgets = [
            ...$stableWidgets,
            ...collect(app()->tagged(PageEditExtender::TAG))
                ->flatMap(fn (PageEditExtender $extender): array => $extender->getHeaderWidgets())
                ->all(),
        ];

        // Each header widget takes a row of the grid even when it renders
        // nothing, so a widget that can tell it has nothing for this page is
        // left out, and with none left the page has no gap above the form.
        return array_values(array_filter(
            $widgets,
            $this->headerWidgetShowsForRecord(...),
        ));
    }

    #[Override]
    protected function resolveRecord(int|string $key): Model
    {
        // A staged copy lives in a workspace that the record lookup and its
        // relations only see from inside; the handler loads it there.
        return PageReviewGuard::runForRecordKey(static::getResource()::getModel(), $key, fn (): Model => $this->resolvePageRecord($key));
    }

    /**
     * @param  Page  $model
     */
    protected function selectChangerItemGroup(Model $model): ?string
    {
        return $model->site->name;
    }

    protected function selectChangerItemLabel(Page $model): HtmlString
    {
        $label = '';

        if ($model->ancestors->isNotEmpty()) {
            $label .= $model->ancestors->pluck('name')
                ->map(fn (string $name): string => e(Str::limit($name, 30)))
                ->implode(' &raquo; ')
                . ' &raquo; ';
        }

        return new HtmlString($label . e($model->name));
    }

    /** Each save records a version, also one that changes only what belongs to the page. One of a staged copy does not count for the page. */
    protected function stored(): string
    {
        return StoredRecord::state($this->record) . ':' . RecordSaves::versionsAfter($this->record, 0)->max('aggregate_version');
    }

    protected function lockStored(): void
    {
        $record = $this->record;

        // Deleting and restoring take their turn in the page tree before the page itself, so a move does too.
        if ($record instanceof Page && array_key_exists('parent_id', $this->data ?? []) && (int) $this->data['parent_id'] !== (int) $record->parent_id) {
            PageTreeLock::run($record->getConnection(), static fn (): null => null);
        }

        StoredRecord::lock($record);
    }

    private function rememberWhetherSaved(): bool
    {
        if ($this->wasSavedInThisRequest) {
            // The words are in the record now. Keeping them again would make a draft of what is saved.
            $this->wordsAreNotKept = false;
        }

        return $this->formWasSaved = $this->wasSavedInThisRequest;
    }

    private function saveAndSchedule(string $publishAt): void
    {
        if ($this->needsPublishing() && ! $this->saveFormOnly()) {
            return;
        }

        // The batch keeps the schedule's recording when the draft did not need saving.
        $this->wasSavedInThisRequest = true;

        $this->changePublication(
            fn (Model&Publishable $record, User $actor): PublicationTransitionResultData => ScheduleRecordPublishAction::run(
                $record,
                $actor,
                CarbonImmutable::parse($publishAt),
            ),
            __('capell-admin::message.scheduled_publish_notification'),
            $publishAt,
        );
    }

    /** Saves the form where the page is, leaving its publish dates as they are, and says whether it saved. */
    private function saveWithoutPublishing(bool $notify): bool
    {
        $this->keepsPublishDates = true;

        try {
            return $this->saveFormOnly(notify: $notify);
        } finally {
            $this->keepsPublishDates = false;
        }
    }

    private function headerWidgetShowsForRecord(mixed $widget): bool
    {
        $class = $widget instanceof WidgetConfiguration ? $widget->widget : $widget;

        if (! is_string($class) || ! method_exists($class, 'showsForRecord')) {
            return true;
        }

        return (bool) $class::showsForRecord($this->getRecord());
    }

    /**
     * Keeps what was typed. When a busy database refuses, StoppedSave tries again, and in the end tells the person:
     * the words are in the browser then, and the editor goes on trying to keep them.
     */
    private function keepWords(): void
    {
        if ($this->wereWordsRefused) {
            return;
        }

        try {
            // A staged copy's row is only found inside its workspace.
            $this->runInRecordContext(fn () => $this->saveScratchDraft());
            $this->wordsAreNotKept = false;
            StoppedSave::keptWords(true);
        } catch (Throwable $throwable) {
            throw_unless(ConcurrencyErrors::caused($throwable), $throwable);

            // What this request saved or did before it stays done, so only these words wait.
            if (StoppedSave::isExplaining() || $this->hasCommittedSave() || $this->hasRunAction) {
                report($throwable);
                $this->wordsAreNotKept = true;
                $this->wereWordsRefused = true;
                StoppedSave::keptWords(false);

                return;
            }

            $this->wasUndoneByDatabase();

            throw $throwable;
        }
    }

    /** Remembers where the form is kept once that is certain: a save around it can still be undone. */
    private function rememberWhereWordsAre(): void
    {
        $kept = [
            'scratchDraftContext' => $this->scratchDraftContext,
            'scratchDraftRevision' => $this->scratchDraftRevision,
            'autosavedAt' => $this->autosavedAt,
            'pageDraftRevision' => $this->pageDraftRevision,
            'pageDraftFormHash' => $this->pageDraftFormHash,
            'replacesColleaguesWords' => $this->replacesColleaguesWords,
        ];

        DB::afterCommit(function () use ($kept): void {
            $this->keptBesideSave = $kept;
        });
    }

    private function saveScratchDraft(): void
    {
        // While an older autosave waits for Keep mine or Use the published version,
        // nothing written now may replace it.
        if (! is_array($this->data) || $this->autosaveIsStale || $this->openedForReading) {
            return;
        }

        // The browser holds the form, so a list of files that is in it already is not one this server made.
        $form = Arr::except($this->withoutAutosaveMeta($this->data), [self::DRAFT_UPLOADS_KEY]);
        $payload = $this->withKeptUploads($this->withKeptImages($form));

        if ($this->draftImages !== []) {
            $payload[self::AUTOSAVE_IMAGES_KEY] = $this->draftImages;
        }

        if ($this->usesPageDraft()) {
            $this->saveSharedPageDraft([...$payload, ...$this->autosaveBase()]);

            return;
        }

        // Somebody published the page while this tab was open, and this person's changes need a review now.
        if ($this->scratchDraftContext === self::PAGE_DRAFT_CONTEXT) {
            $this->scratchDraftContext = self::AUTOSAVE_CONTEXT;
            $this->scratchDraftRevision = null;
        }

        $result = $this->withAutosavesLocked(function () use ($payload): PageEditorScratchDraftResultData {
            if ($this->isRefusedForNewerSave()) {
                $this->leaveAutosaveToOtherTab();
            } else {
                $this->setAsideRefusedAutosave();
            }

            return SavePageEditorScratchDraftAction::run(new PageEditorScratchDraftInputData(
                page: $this->record,
                user: $this->currentUser(),
                locale: app()->getLocale(),
                payload: [...$payload, ...$this->autosaveBase()],
                context: $this->scratchDraftContext,
                expectedRevision: $this->scratchDraftRevision,
            ));
        });

        if ($result->status === PageEditorScratchDraftStatus::Conflict) {
            $this->keepOwnWords([...$payload, KeptPageForm::MADE_HERE_KEY => $this->getId()]);

            return;
        }

        if ($result->status === PageEditorScratchDraftStatus::Locked) {
            $this->notSavedBecauseOf = ResolveContentLockHolderNameAction::run($this->conflictingContentLock()->owner());

            return;
        }

        if (! $result->wasSaved()) {
            return;
        }

        $this->notSavedBecauseOf = null;
        $this->scratchDraftRevision = $result->revision;
        $this->autosavedAt = now()->toIso8601String();
        $this->rememberWhereWordsAre();
        $this->dispatch('page-scratch-draft-updated', pageId: (int) $this->record->getKey());

        // Somebody published the page while this tab was open. The words are safe now, so the form can show the page.
        if ($this->opensForReading()) {
            $this->turnToReading();
        }
    }

    /** @param  array<string, mixed>  $form */
    private function saveSharedPageDraft(array $form): void
    {
        $lock = $this->conflictingContentLock();

        if ($lock->isBlocked()) {
            $this->notSavedBecauseOf = ResolveContentLockHolderNameAction::run($lock->owner());

            return;
        }

        try {
            if (! $this->isRefusedForNewerSave()) {
                $this->setAsideOwnDraft();
            }

            $this->savePageDraft($form);
            // Another tab may have set earlier words of this one aside. They are in the draft again.
            $this->ownWords($this->refusedContext($this->getId()))?->delete();
        } catch (PageDraftSavedMeanwhileException $pageDraftSavedMeanwhileException) {
            $this->keepOwnWords($form, $pageDraftSavedMeanwhileException->draft);

            return;
        }

        $this->notSavedBecauseOf = null;
        $this->dispatch('page-scratch-draft-updated', pageId: (int) $this->record->getKey());
    }

    /**
     * Keeps the form apart from a draft that somebody else changed first, so that both stay.
     *
     * @param  array<string, mixed>  $payload
     */
    private function keepOwnWords(array $payload, ?PageDraft $newerDraft = null): void
    {
        // One place for each tab, so that its older words are not offered beside its newer ones.
        $isRefused = $this->isRefusedForNewerSave();
        $newContext = $this->refusedContext($this->getId());
        $replacement = SavePageEditorScratchDraftAction::run(new PageEditorScratchDraftInputData(
            page: $this->record,
            user: $this->currentUser(),
            locale: app()->getLocale(),
            payload: $payload,
            context: $newContext,
            expectedRevision: $this->ownWords($newContext)?->revision,
        ));
        if ($replacement->wasSaved()) {
            $wasPublishedMeanwhile = $this->opensForReading();
            $this->scratchDraftContext = $newContext;
            $this->scratchDraftRevision = $replacement->revision;
            $this->rememberWhereWordsAre();
            $this->dispatch('page-scratch-context-changed', pageId: (int) $this->record->getKey(), context: $newContext);
            $this->dispatch('page-scratch-draft-conflict', pageId: (int) $this->record->getKey(), currentContext: $newContext);

            if ($this->publishesPageDraft()) {
                // Somebody whose save was refused for a newer one is told so already.
                if (! $isRefused) {
                    $this->tellWhoChangedTheDraft($newerDraft);
                }
            } else {
                Notification::make('editor-scratch-draft-conflict')->warning()->title(__('capell-admin::scratch_drafts.conflict_preserved'))->send();
            }

            if ($wasPublishedMeanwhile) {
                $this->turnToReading();
            }
        } else {
            Notification::make('editor-scratch-draft-conflict')->warning()->title(__('capell-admin::scratch_drafts.conflict'))->send();
        }
    }

    /** Fills the form from the page, now that this person can only read it. Their own words are listed above it. */
    private function turnToReading(): void
    {
        $this->openedForReading = true;
        $this->autosavedAt = null;
        $this->record->refresh();
        $this->fillForm();
    }

    /**
     * Each stored language's fields as a save would write them, by language id, with images added to the text
     * at the address of the draft's copy.
     *
     * @return array<int, array<array-key, mixed>>
     */
    private function translationsAsSaved(): array
    {
        $repeater = $this->form->getComponentByStatePath('translations', withHidden: true);

        if (! $repeater instanceof TranslationsRepeater) {
            return [];
        }

        $stored = $repeater->getCachedExistingRecords();
        $translations = [];

        foreach ($repeater->getItems() as $key => $item) {
            $translation = $stored->get($key);

            if ($translation instanceof Translation) {
                // The snapshot also holds the stored row's own columns, which a save never sends.
                /** @var array<string, mixed> $fields */
                $fields = Arr::only($item->getStateSnapshot(), ['language_id', 'title', 'content', 'meta']);
                $translations[$translation->language_id] = $repeater->mutateRelationshipDataBeforeSave($this->withKeptImages($fields), $translation) ?? [];
            }
        }

        return $translations;
    }

    private function selectedLanguageId(): ?int
    {
        $rows = is_array($this->data['translations'] ?? null) ? array_values($this->data['translations']) : [];
        $languageId = $rows[max(0, (int) ($this->data['activeTab'] ?? 1) - 1)]['language_id'] ?? null;

        return is_numeric($languageId) ? (int) $languageId : null;
    }

    private function withoutEmptySettings(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $kept = array_filter(array_map($this->withoutEmptySettings(...), $value), static fn (mixed $item): bool => $item !== null);

        // An empty text is stored without its paragraph, and the text editor always shows one.
        if (in_array($value['type'] ?? null, ['doc', 'paragraph'], true) && blank($kept['content'] ?? null)) {
            return null;
        }

        // The text editor writes settings on every block, also where none of them is filled in.
        if (($kept['attrs'] ?? null) === []) {
            unset($kept['attrs']);
        }

        if (! array_is_list($value)) {
            ksort($kept);
        }

        return $kept;
    }

    private function resolvePageRecord(int|string $key): Model
    {
        /** @var Page $record */
        $record = parent::resolveRecord($key);

        $record->load([
            'site' => fn (BuilderContract $query): BuilderContract => $query->withTrashed(),
            'layout',
            'blueprint',
            'pageUrls.siteDomain',
            'pageUrls.language',
        ])
            ->loadCount([
                'canonicalPages' => fn (Builder $query): Builder => SiteAccess::current()->scope($query),
            ]);

        if ($this->hasPageHierarchy() && $record->parent_id !== null && $record->parent_id !== 0) {
            $record->load([
                'parent' => function (BuilderContract $query): BuilderContract {
                    if ($query instanceof Builder) {
                        foreach (app()->tagged(PageTableExtender::TAG) as $extender) {
                            if ($extender instanceof PageTableExtender) {
                                $query = $extender->modifyQuery($query);
                            }
                        }

                        $query->with(['blueprint', 'translations.language']);
                    }

                    return $query;
                },
            ])
                ->loadCount([
                    'children' => fn (Builder $query): Builder => SiteAccess::current()->scope($query),
                    'siblings' => fn (Builder $query): Builder => SiteAccess::current()->scope($query),
                ]);
        }

        return $record;
    }

    /**
     * Top-level keys of `meta` or `admin` that a field on the edit form writes, hidden fields included.
     *
     * @return array<string, true>
     */
    private function formOwnedKeys(string $attribute): array
    {
        $form = $this->getSchema('form');

        if (! $form instanceof Schema) {
            return [];
        }

        $prefix = $form->getStatePath() . '.' . $attribute . '.';
        $keys = [];

        foreach ($form->getFlatFields(withHidden: true) as $field) {
            $statePath = $field->getStatePath();

            if (is_string($statePath) && str_starts_with($statePath, $prefix)) {
                $keys[Str::before(Str::after($statePath, $prefix), '.')] = true;
            }
        }

        return $keys;
    }

    /**
     * Whether the form gives the page a new parent or a new slug, which rewrites the address of every
     * page beneath it.
     */
    private function saveChangesAddresses(): bool
    {
        return PageReviewGuard::formChangesAddress($this->record, is_array($this->data) ? $this->data : []);
    }

    /**
     * Refuses, with a message, a save that would write a page visitors see for
     * someone whose changes go to review, or a staged copy that can no longer
     * change (it is in review, approved or published).
     */
    private function isSaveRefusedForReview(): bool
    {
        if ($this->editsNeedReview()) {
            // What was typed since the last autosave is kept too, before the form turns to reading.
            if ($this->opensForReading()) {
                $this->runInRecordContext(fn () => $this->saveScratchDraft());
            }

            Notification::make('page-changes-need-review')
                ->warning()
                ->title(__('capell-admin::message.page_changes_need_review'))
                ->body($this->opensForReading() ? $this->whoCanChangeIt() : __('capell-admin::message.page_changes_need_review_body'))
                ->persistent()
                ->send();

            return true;
        }

        if ($this->saveChangesAddresses() && PageReviewGuard::requiresReviewIncludingDescendants($this->currentUser(), $this->record)) {
            Notification::make('page-address-needs-review')
                ->warning()
                ->title(__('capell-admin::message.page_address_needs_review'))
                ->body(__('capell-admin::message.page_address_needs_review_body'))
                ->persistent()
                ->send();

            return true;
        }

        if ($this->isWorkspaceRow() && ! $this->canSaveWorkspaceRow()) {
            Notification::make('staged-page-locked')
                ->warning()
                ->title(__('capell-admin::message.staged_page_locked'))
                ->body(__('capell-admin::message.staged_page_locked_body'))
                ->persistent()
                ->send();

            return true;
        }

        return false;
    }

    /** Whether the installed handler lets this person save the open staged copy. */
    private function canSaveWorkspaceRow(): bool
    {
        $handler = $this->draftHandler();

        if ($handler === null || ! is_callable([$handler, 'canSaveRecord'])) {
            return true;
        }

        return (bool) $handler->canSaveRecord($this->record);
    }

    /**
     * Stages the form's changes in a copy for review, through the installed
     * handler, and submits that copy when asked. The page itself is not changed.
     */
    private function stageEditsForReview(bool $submit): bool
    {
        $this->authorizeAccess();

        $handler = PageReviewGuard::handler();

        if ($handler === null || ! is_callable([$handler, 'stageForReview']) || ! PageReviewGuard::canStage($this->record) || $this->isSaveBlockedByUnansweredAutosave() || $this->isSaveBlockedByContentLock() || $this->isSaveBlockedByNewerSave()) {
            return false;
        }

        $staged = $this->stagedByPackage(fn (): bool => (bool) $handler->stageForReview($this, $submit));

        // Staging saves the copy, not the page, so the page's addresses did not change.
        $this->urlChanges = [];
        $this->descendantUrlChanges = [];

        if ($staged) {
            $this->forgetRestoredDraft();
        }

        return $staged;
    }

    /**
     * Runs the callback in the open record's own context: a staged copy keeps
     * its translations and addresses in its workspace.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function runInRecordContext(callable $callback): mixed
    {
        $handler = $this->draftHandler();

        if ($handler !== null && is_callable([$handler, 'runInRecordContext'])) {
            return $handler->runInRecordContext($this->record, $callback);
        }

        return $callback();
    }

    private function isFormRefused(): bool
    {
        // A page in the bin is for reading: it is restored first, and no button offers a save.
        if ($this->isTrashedRecord()) {
            return true;
        }

        $isRefused = $this->isSaveBlockedByUnansweredAutosave() || $this->isSaveBlockedByContentLock() || $this->isSaveBlockedByNewerSave() || $this->isSaveRefusedForReview();

        if ($isRefused && $this->isStandInRecord()) {
            $this->refusedByCopy = RecordSaves::workspaceOf($this->record);
        }

        return $isRefused;
    }

    private function isSaveBlockedByContentLock(): bool
    {
        $lock = ResolvePageEditorLockAction::run(new PageEditorLockRequestData(
            record: $this->record,
            user: $this->currentUser(),
            operation: PageEditorLockOperation::Save,
        ));

        if ($lock->isBlocked()) {
            $this->notSavedBecauseOf = ResolveContentLockHolderNameAction::run($lock->owner());
            $this->notifyContentLockConflict($lock->owner(), saveBlocked: true);
        }

        return $lock->isBlocked();
    }

    /**
     * Whether the page was saved after this form was loaded, by somebody else or by this person in
     * another tab, so saving the form would put older words over newer ones. The lock alone does not
     * say: they may have finished and left, and one person's tabs share it. The form is autosaved,
     * and the reloaded editor asks which version to keep.
     */
    private function isSaveBlockedByNewerSave(): bool
    {
        $this->rememberStored();

        $this->newerSaveBy = $this->otherEditorSinceOpen();
        $this->newerOwnSaveAt = $this->newerSaveBy === null
            ? $this->runInRecordContext(fn (): ?string => $this->ownSaveElsewhere($this->savesSinceOpen()))
            : null;

        if ($this->newerSaveBy === null && $this->newerOwnSaveAt === null) {
            return false;
        }

        // A package that stages the form undoes its copy when this is refused, so the form's own draft is kept after that.
        if (! $this->isStandInRecord()) {
            $this->runInRecordContext(fn () => $this->saveScratchDraft());
        }

        Notification::make('page-saved-by-someone-else')
            ->warning()
            ->title($this->newerSaveBy === null
                ? __('capell-admin::message.newer_save_blocked_own', ['time' => $this->newerOwnSaveAt])
                : __('capell-admin::message.newer_save_blocked', ['name' => $this->newerSaveBy]))
            ->body(__('capell-admin::message.newer_save_blocked_body'))
            ->actions([$this->reloadAction()])
            ->persistent()
            ->send();

        return true;
    }

    private function reloadAction(): Action
    {
        return Action::make('reload')
            ->label(__('capell-admin::button.reload_page'))
            ->button()
            // The person's own words are on the page their form came from, not in the copy a package made of it.
            ->url(static::getResource()::getUrl('edit', ['record' => $this->isStandInRecord() ? $this->recordKeyOpen : $this->record]));
    }

    /** The name of somebody else who saved the page after this form was loaded from it. */
    private function otherEditorSinceOpen(): ?string
    {
        foreach ($this->runInRecordContext(fn (): array => $this->savesSinceOpen()) as ['editor' => $editor]) {
            // A save nobody was signed in for, such as a scheduled job, is not another editor.
            if ($editor !== null && ! $this->isCurrentUser($editor)) {
                return ResolveContentLockHolderNameAction::run(Auth::getProvider()->retrieveById($editor));
            }
        }

        return null;
    }

    /**
     * When this person last saved the page elsewhere, if nobody else is among these saves.
     *
     * @param  list<array{editor: int|string|null, at: DateTimeInterface}>  $saves
     */
    private function ownSaveElsewhere(array $saves): ?string
    {
        $people = array_values(array_filter($saves, static fn (array $save): bool => $save['editor'] !== null));

        return $people !== [] && array_all($people, fn (array $save): bool => $this->isCurrentUser($save['editor']))
            ? DisplayDate::dateTime(max(array_column($people, 'at')), ScheduleTime::zoneFor($this->record))
            : null;
    }

    /** Where the record stood when this form was loaded from it, or when this tab last saved it. */
    private function savedPointOpen(): int
    {
        return $this->pageVersionOpen ?: ($this->recordSavedAtOpen ?? 0);
    }

    /** Whether the record had not been saved elsewhere when it stood at this version, or time. */
    private function isCurrentAt(int $point): bool
    {
        $open = $this->savedPointOpen();

        return $point === $open || ($this->pageVersionOpen > 0 && $point > $open
            && RecordSaves::versionsAfter($this->record, $open, [$this->workspaceOpen])->where('aggregate_version', '<=', $point)->doesntExist());
    }

    /** Whether a record without versions holds what it held then, whenever it was saved since. */
    private function stillHolds(mixed $state): bool
    {
        return is_string($state) && ! $this->isStandInRecord() && RecordSaves::version($this->record) === 0 && RecordSaves::state($this->record) === $state;
    }

    /** @return list<array{editor: int|string|null, at: DateTimeInterface}> */
    private function savesSinceOpen(): array
    {
        $saves = $this->savesSince($this->pageVersionOpen ?? 0, $this->recordSavedAtOpen ?? 0);

        return $saves === [] || $this->stillHolds($this->savedStateOpen) ? [] : $saves;
    }

    /** Whether a package has put its copy of the page in the place of the record this form was loaded from. */
    private function isStandInRecord(): bool
    {
        return $this->recordKeyOpen !== null && $this->recordKeyOpen !== (string) $this->record->getKey();
    }

    /**
     * An autosave of an earlier version may not say what it started from, so nothing can be told of who saved since.
     *
     * @param  bool  $withCopy  count the staged copy that refused these words too
     * @return list<array{editor: int|string|null, at: DateTimeInterface}>
     */
    private function savesSinceAutosave(KeptPageForm $draft, bool $withCopy = true): array
    {
        $payload = $draft->payload;
        $version = $payload[self::AUTOSAVE_PAGE_VERSION_KEY] ?? null;
        $savedAt = $payload[self::AUTOSAVE_RECORD_SAVED_AT_KEY] ?? null;

        return is_int($version) && ($version > 0 || is_int($savedAt))
            ? $this->savesSince($version, is_int($savedAt) ? $savedAt : 0, $withCopy ? $this->copyThatRefused($draft) : null)
            : [];
    }

    /** The workspace of the staged copy that refused these words. */
    private function copyThatRefused(KeptPageForm $draft): ?int
    {
        $workspace = $draft->payload[self::AUTOSAVE_REFUSED_COPY_KEY] ?? null;

        return is_int($workspace) ? $workspace : null;
    }

    /**
     * The saves of the record after it was at this version, or after this time for a record that
     * records no versions. A save nobody was signed in for has no editor.
     *
     * A page and its staged copies share one line of versions, so only those of the row that is open count, and
     * those of the row this form was loaded from: publishing a workspace puts its copy in the page's place.
     *
     * @param  int|null  $refusedByCopy  the workspace of a staged copy these words would replace
     * @return list<array{editor: int|string|null, at: DateTimeInterface}>
     */
    private function savesSince(int $version, int $savedAt, ?int $refusedByCopy = null): array
    {
        if (RecordSaves::version($this->record) > 0) {
            // Each version holds the whole page, so only who saved it and when is read.
            return array_values(RecordSaves::versionsAfter($this->record, $version, array_values(array_filter([$this->workspaceOpen, $refusedByCopy], is_int(...))))
                ->orderByDesc('aggregate_version')
                ->get(['meta_data', 'created_at'])
                ->map(fn (object $version): array => ['editor' => $this->versionEditor($version->meta_data), 'at' => CarbonImmutable::parse($version->created_at)])
                ->all());
        }

        // A package made this copy a moment ago, to hold this form. Its time says nothing about the record itself.
        if ($this->isStandInRecord()) {
            return [];
        }

        // The words are saved in rows of their own, which name who saved them.
        $rows = [$this->record, ...($this->record instanceof Translatable ? $this->record->translations()->get()->all() : [])];
        $saves = [];

        foreach ($rows as $row) {
            $rowSavedAt = $row->getAttribute('updated_at');

            if ($rowSavedAt instanceof DateTimeInterface && $rowSavedAt->getTimestamp() > $savedAt) {
                $editor = $row->getAttribute('updated_by');
                $saves[] = ['editor' => is_int($editor) || is_string($editor) ? $editor : null, 'at' => $rowSavedAt];
            }
        }

        return $saves;
    }

    private function versionEditor(mixed $metaData): int|string|null
    {
        $metaData = is_string($metaData) ? json_decode($metaData, true) : null;
        $editor = is_array($metaData) ? ($metaData[CapellAggregateRoot::META_ACTOR_ID] ?? null) : null;

        return is_int($editor) || is_string($editor) ? $editor : null;
    }

    private function isCurrentUser(int|string|null $editor): bool
    {
        return $editor !== null && (string) $editor === (string) Auth::id();
    }

    /** @return list<RecordStateData> */
    private function recordStates(): array
    {
        // The publish status is left out: the badge beside the name says it.
        return array_values(array_filter([
            ResolvePageAvailabilityStateAction::run($this->record)->state(),
        ]));
    }

    /**
     * @param  array<string, mixed>  $translationData
     * @param  Collection<int, Translation>  $persistedTranslations
     */
    private function resolveTranslationContentForStructureUpdate(int|string $index, array $translationData, Collection $persistedTranslations): mixed
    {
        $content = $translationData['content'] ?? null;

        if (! $this->isEmptyEditorContent($content)) {
            return $content;
        }

        if (! is_string($index) || ! str_starts_with($index, 'record-')) {
            return $content;
        }

        $translationId = (int) Str::after($index, 'record-');

        if ($translationId <= 0) {
            return $content;
        }

        $persistedTranslation = $persistedTranslations->firstWhere('id', $translationId);

        if (! $persistedTranslation instanceof Translation) {
            return $content;
        }

        return $persistedTranslation->content;
    }

    /**
     * The rich editor normalises cleared state to an empty document rather than
     * an empty array, so both mean the editor holds no content.
     */
    private function isEmptyEditorContent(mixed $content): bool
    {
        if (in_array($content, [null, '', []], true)) {
            return true;
        }

        return is_array($content)
            && ($content['type'] ?? null) === 'doc'
            && in_array($content['content'] ?? null, [null, []], true);
    }

    /**
     * Publish and Submit for review save the form first and do nothing when that
     * save fails, so neither acts on content the editor has not saved, and
     * neither answers Cmd/Ctrl+S. A package draft save on a draft page does.
     */
    private function prepareContributedAction(Action|ActionGroup $action): Action|ActionGroup
    {
        if (! $action instanceof Action) {
            foreach ($action->getActions() as $member) {
                if ($member instanceof Action) {
                    $this->disableWhileAutosaveQuestionIsOpen($member);
                }
            }

            return $action;
        }

        $this->disableWhileAutosaveQuestionIsOpen($action);

        if ($action->getName() === 'submitPageForReview') {
            $action->label(__('capell-admin::button.send_for_review'));
        }

        if (in_array($action->getName(), ['publish', 'submitPageForReview'], true)) {
            // Cmd/Ctrl+S only ever saves.
            $action->keyBindings(null);
            $action->before(function (Action $action): void {
                // Submitting changes to a page visitors see, or to a staged copy,
                // stages the form's changes and submits that copy, never the page.
                if ($action->getName() === 'submitPageForReview'
                    && ($this->editsNeedReview() || ($this->isWorkspaceRow() && PageReviewGuard::handler() !== null))) {
                    if (! $this->stageEditsForReview(submit: true)) {
                        $action->cancel();
                    }

                    return;
                }

                // Otherwise only a true draft saves first: saving a live, scheduled
                // or expired page here would put unreviewed edits in front of
                // visitors, and an approved staged copy is published as approved.
                if (! $this->isDraftRecord()) {
                    return;
                }

                if (! $this->saveFormOnly()) {
                    $action->cancel();
                }
            });
        }

        if ($action->getName() === 'saveAsDraft') {
            // Cmd/Ctrl+S is Core's Save draft, which saves this page in place.
            $action->keyBindings(null);
        }

        return $action;
    }

    /**
     * A package's header button is disabled while the changed-page question is
     * open, as Publish and Save version are, keeping its own disabled rule.
     */
    private function disableWhileAutosaveQuestionIsOpen(Action $action): void
    {
        $ownRule = (fn (): bool|Closure => $this->isDisabled)->call($action);

        $action->disabled(fn (Action $action): bool => $this->autosaveIsStale || (bool) $action->evaluate($ownRule));
    }

    /**
     * @param  array<int, Action|ActionGroup>  $contributed
     */
    private function contributedActionSlot(Action|ActionGroup $action, array $contributed = []): string
    {
        if (! $action instanceof Action) {
            return self::SLOT_MENU_CONTRIBUTED;
        }

        if ($this->isSitemapHeaderAction($action)) {
            return self::SLOT_MENU_PAGE;
        }

        return match ($action->getName()) {
            // Core's Save draft saves the page in place; a package that stages
            // edits elsewhere (a workspace) offers that under More.
            'saveAsDraft' => self::SLOT_MENU_CONTRIBUTED,
            'publish' => self::SLOT_PRIMARY,
            // Submit for review takes Publish's place for people who cannot
            // publish: on a workspace copy that means publishing the workspace.
            'submitPageForReview' => $this->canPublishInPlace($contributed) ? self::SLOT_MENU_CONTRIBUTED : self::SLOT_PRIMARY,
            default => self::SLOT_MENU_CONTRIBUTED,
        };
    }

    /**
     * @template TAction of Action|ActionGroup
     *
     * @param  TAction  $action
     * @return TAction
     */
    private function place(Action|ActionGroup $action, string $slot): Action|ActionGroup
    {
        $this->headerActionPlacement[spl_object_id($action)] = $slot;

        return $action;
    }

    /**
     * @param  list<Action>  $actions
     */
    private function primaryHeaderActionName(array $actions): ?string
    {
        $byName = [];

        foreach ($actions as $action) {
            $byName[$action->getName()] = $action;
        }

        foreach (self::PRIMARY_PRIORITY as $name) {
            if (isset($byName[$name]) && $byName[$name]->isVisible() && ($name !== 'sendForReview' || ! $this->isWaitingForReview())) {
                return $name;
            }
        }

        return null;
    }

    /** Asked for the button's words, colour and state, so it is looked up once for each time the page is shown. */
    private function isWaitingForReview(): bool
    {
        return $this->isWaitingForReview ??= PagesWaitingForReview::includes($this->record);
    }

    /**
     * Asks the button itself. isVisible() asks its menu first, and the menu asks every button in it, so two
     * buttons in one menu that depend on each other would ask for ever.
     */
    private function isHeaderActionVisible(string $name): bool
    {
        $action = $this->cachedActions[$name] ?? null;

        return $action instanceof Action && ! $action->isHiddenInGroup();
    }

    /**
     * Whether this editor can put the open record live itself. A workspace copy
     * goes live only through the workspace's Publish, which hides itself from
     * someone without permission to publish that workspace.
     *
     * @param  array<int, Action|ActionGroup>  $contributed
     */
    private function canPublishInPlace(array $contributed): bool
    {
        if (! $this->isWorkspaceRow()) {
            return $this->canPublishRecord();
        }

        foreach ($contributed as $action) {
            if ($action instanceof Action && $action->getName() === 'publish') {
                return $action->livewire($this)->isVisible();
            }
        }

        return false;
    }

    private function isWorkspaceRow(): bool
    {
        return (int) ($this->record->getAttributes()['workspace_id'] ?? 0) > 0;
    }

    /**
     * A page that has never been given a publish date (the draft sentinel), as
     * opposed to a scheduled, live or expired one.
     */
    private function isDraftRecord(): bool
    {
        return $this->hasVisibilityState(PublishVisibilityStateEnum::draft);
    }

    /**
     * Whether Publish has to put the page on the site: it has never been published, was
     * unpublished, or has reached its end date. A scheduled page goes live by itself.
     */
    private function needsPublishing(): bool
    {
        return $this->hasVisibilityState(PublishVisibilityStateEnum::draft, PublishVisibilityStateEnum::expired);
    }

    private function hasVisibilityState(PublishVisibilityStateEnum ...$states): bool
    {
        return ! $this->isWorkspaceRow()
            && method_exists($this->record, 'publishVisibilityState')
            && in_array($this->record->publishVisibilityState(), $states, true);
    }

    /**
     * One editor save records one version of the page, however many times the
     * save touches it (the page, then its translations and addresses, then its
     * publish history). A save that did not happen records none. All of it is
     * saved together, or none of it.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    private function recordingOneVersion(Closure $callback): mixed
    {
        return $this->saveAllOrNothing(fn (): mixed => $this->recordOneVersion($callback));
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    private function recordOneVersion(Closure $callback): mixed
    {
        $batch = resolve(PageRevisionBatch::class);
        $this->typedTranslations = $this->data['translations'] ?? null;

        $result = $batch->run(function () use ($batch, $callback): mixed {
            $this->wasSavedInThisRequest = false;
            $result = $callback();

            // Something stopped the save after the form was stored, so none of it stands.
            if ($this->undoesThisSave) {
                $this->wasSavedInThisRequest = false;
            }

            if (! $this->wasSavedInThisRequest) {
                $batch->discard();
            }

            return $result;
        });

        // The version is recorded when the batch ends, so only now is it known.
        if ($this->wasSavedInThisRequest && $this->isStandInRecord()) {
            // The form's words are in the copy now, and that save was made in this tab too.
            $this->pageVersionOpen = RecordSaves::version($this->record);
        } elseif ($this->wasSavedInThisRequest) {
            $this->runInRecordContext(function (): void {
                // A save that only changed photos leaves a record without versions as it was, and other tabs would miss it.
                if (RecordSaves::version($this->record) === 0 && RecordSaves::savedAt($this->record)?->getTimestamp() === $this->recordSavedAtOpen) {
                    $this->record->touch();
                }

                $this->catchUpAutosaveToPage(RecordSaves::latest($this->record));
            });
        }

        return $result;
    }

    private function publishView(): PublishPanelViewData
    {
        return $this->publishViewData ??= ResolvePublishPanelViewAction::run($this->record);
    }

    /**
     * Who may change when the page is live: the same people the publish panel
     * let do it, never on a trashed page, a workspace copy (its workspace
     * publishes it) or for someone whose changes go to review.
     */
    private function canChangePublication(): bool
    {
        return $this->answerWhileDrawing('publication', function (): bool {
            $user = $this->currentUser();

            return $user instanceof Authenticatable
                && $this->record instanceof Publishable
                && ! $this->isTrashedRecord()
                && ! $this->isWorkspaceRow()
                && ! $this->editsNeedReview()
                && ! PageReviewGuard::refusesPublicationChange($user, $this->record)
                && Gate::forUser($user)->allows('update', $this->record)
                && $this->canPublishRecord();
        });
    }

    /** @param  Closure(): bool  $ask */
    private function answerWhileDrawing(string $question, Closure $ask): bool
    {
        if ($this->answersWhileDrawing === null) {
            return $ask();
        }

        return $this->answersWhileDrawing[$question] ??= $ask();
    }

    /**
     * @param  callable(Model&Publishable, User): (PublicationTransitionResultData|PublishVisibilityActionResultData)  $runner
     */
    private function changePublication(callable $runner, string $message, ?string $scheduledFor = null): void
    {
        $actor = Auth::user();
        $record = $this->record;

        if (! $actor instanceof User || ! $record instanceof Publishable || $this->isSaveBlockedByUnansweredAutosave() || $this->isSaveBlockedByContentLock()) {
            return;
        }

        $result = $runner($record, $actor);
        $changed = $result instanceof PublicationTransitionResultData ? $result->changed() : $result->changed;

        if (! $changed) {
            Notification::make('page-publication-change-refused')
                ->warning()
                ->title(__('capell-admin::message.publication_change_refused'))
                ->send();

            return;
        }

        $this->record->refresh();
        $this->publishViewData = null;

        Notification::make()
            ->success()
            ->title($message)
            ->body($scheduledFor === null ? null : ScheduleTime::confirm(CarbonImmutable::parse($scheduledFor), $this->publishView()->timezone))
            ->send();

        $this->dispatch('page-publish-state-changed', pageId: (int) $this->record->getKey());
        $this->dispatch('page-editor-saved', pageId: (int) $this->record->getKey(), recordClass: $this->record::class);
        $this->dispatch('refresh-alerts');
    }

    private function canPublishRecord(): bool
    {
        return $this->answerWhileDrawing('publish', function (): bool {
            $actor = Auth::user();

            return $actor instanceof User
                && $this->record instanceof Publishable
                && PublishAbility::allows($actor, $this->record);
        });
    }

    private function isTrashedRecord(): bool
    {
        return method_exists($this->record, 'trashed') && $this->record->trashed();
    }

    /**
     * @template TAction of Action
     *
     * @param  TAction  $action
     * @return TAction
     */
    private function withImpactConfirmation(Action $action, bool $confirmsPublish = false): Action
    {
        $action
            ->modalHidden(fn (): bool => ! $this->saveAffectsOtherContent() && $this->pagesPublishedWithDraft() === [] && (! $confirmsPublish || ! $this->needsPublishing()))
            ->modalHeading(fn (): string => $this->saveAffectsOtherContent() || $this->pagesPublishedWithDraft() !== [] ? __('capell-admin::impact.heading') : __('capell-admin::impact.publish_heading'))
            ->modalDescription(function () use ($confirmsPublish): string {
                $pages = $this->pagesPublishedWithDraft();
                $advice = $confirmsPublish && $this->needsPublishing() ? $this->setupAdviceWarning() : null;

                return SetupAdviceWarning::before($advice, (string) match (true) {
                    $pages !== [] => __('capell-admin::page_drafts.other_pages', ['pages' => implode(', ', $pages)]),
                    $this->saveAffectsOtherContent() => __('capell-admin::impact.description'),
                    default => __('capell-admin::impact.publish_description'),
                });
            })
            ->modalContent(function (): ?ViewContract {
                if (! $this->saveAffectsOtherContent()) {
                    return null;
                }

                /** @var view-string $view */
                $view = 'capell-admin::filament.forms.record-impact-preview';

                return view($view, ['record' => $this->record]);
            })
            ->modalSubmitActionLabel(fn (): string => $this->saveAffectsOtherContent() ? __('capell-admin::impact.confirm') : __('capell-admin::button.publish'));

        return $action;
    }

    /** Reads the form, not the stored page, because Publish saves first. */
    private function setupAdviceWarning(): ?string
    {
        return SetupAdviceWarning::for($this->record, is_array($this->data) ? $this->data['translations'] ?? [] : null);
    }

    private function isContentBlocksConversionHeaderAction(Action $action): bool
    {
        if (in_array($action->getName(), [
            'convertContentToBlocks',
            'convertToContentBlocks',
            'convert_content_to_blocks',
            'convert-content-to-blocks',
        ], true)) {
            return true;
        }

        return $action->getLabel() === __('capell-admin::button.convert_to_content_blocks');
    }

    private function isSitemapHeaderAction(Action $action): bool
    {
        return $action->getName() === 'sitemap';
    }

    private function recordTitleText(): string
    {
        $title = $this->getRecordTitle();

        return $title instanceof Htmlable ? $title->toHtml() : $title;
    }

    /** The address to open the page at, only while visitors can open it too: before that it is a missing page. */
    private function liveUrl(): ?string
    {
        if (! VisitorAccess::canOpen($this->record, $this->record->pageUrl)) {
            return null;
        }

        $url = PageUrlPresenter::fullUrl($this->record->pageUrl);

        return is_string($url) && $url !== '' ? $url : null;
    }

    private function acquirePageLock(): void
    {
        // A blocked editor sees the holder's name in the read-only banner, so opening the page
        // sends no extra notification.
        ResolvePageEditorLockAction::run(new PageEditorLockRequestData(
            record: $this->record,
            user: $this->currentUser(),
            operation: PageEditorLockOperation::Open,
        ));
    }

    /** The notices above the form: who can change a page this person can only read, or who else is editing it. */
    private function editingNoticeComponent(): Component
    {
        if (! $this->opensForReading()) {
            return Group::make([$this->contentLockHeartbeatComponent(), $this->pageDraftNotice(), ...$this->wordsInPageDraftComponents()])->gap(false);
        }

        return Group::make([
            Callout::make(__('capell-admin::message.page_opens_for_reading'))
                ->description($this->whoCanChangeIt())
                ->icon(Heroicon::OutlinedEye)
                ->color('info'),
            ...$this->keptWordsComponents(),
            ...$this->wordsInPageDraftComponents(),
        ])->extraAttributes(['class' => 'mb-8', 'role' => 'status', 'data-capell-page-read-only' => true]);
    }

    /** Names up to three people who can publish the page, so the reader knows whom to ask. */
    private function whoCanChangeIt(): string
    {
        $people = NamePagePublishersAction::run($this->record);

        return $people === null
            ? (string) __('capell-admin::message.page_opens_for_reading_body')
            : (string) __('capell-admin::message.page_opens_for_reading_ask', ['people' => $people]);
    }

    /**
     * What this person typed and the page does not hold, to copy: they went on typing after sending the page for
     * review, and somebody published it. Nothing could hold a new change, so the words are given back.
     *
     * @return list<Component>
     */
    private function keptWordsComponents(): array
    {
        $drafts = $this->keptDrafts();
        $words = $this->wordsMissingFromPage($drafts->pluck('payload')->all());
        $newest = $drafts->first();

        if ($words === [] || ! $newest instanceof EditorScratchDraft) {
            return [];
        }

        $people = NamePagePublishersAction::run($this->record);
        $details = ['time' => $newest->saved_at->diffForHumans()];

        return [
            Callout::make(__('capell-admin::scratch_drafts.kept_title'))
                ->description($people === null
                    ? __('capell-admin::scratch_drafts.kept_body_nobody', $details)
                    : __('capell-admin::scratch_drafts.kept_body', [...$details, 'people' => $people]))
                ->icon(Heroicon::OutlinedDocumentText)
                ->color('warning')
                ->visible(fn (): bool => $this->keptDrafts()->isNotEmpty())
                ->extraAttributes(['class' => 'mt-4'])
                ->footer([
                    View::make('capell-admin::filament.resources.pages.kept-words')->viewData(['words' => array_values($words)]),
                    $this->deleteKeptWordsAction(),
                ]),
        ];
    }

    /**
     * What this person saved last in the page's draft, before a publish took their right to use it: they find their
     * words here even though they closed the page, and the people who may publish it still have them too.
     *
     * @return list<Component>
     */
    private function wordsInPageDraftComponents(): array
    {
        if ($this->isTrashedRecord() || $this->isWorkspaceRow() || $this->publishesPageDraft()) {
            return [];
        }

        $draft = PageDraft::of($this->record);
        $form = in_array((string) auth()->id(), KeptPageForm::writersOf($draft), true) ? KeptPageForm::shared($draft) : null;

        if (! $form instanceof KeptPageForm) {
            return [];
        }

        // Words that went on in this person's own draft are listed there.
        $words = array_diff_key($this->wordsMissingFromPage([$form->payload]), $this->wordsMissingFromPage($this->keptDrafts()->pluck('payload')->all()));

        if ($words === []) {
            return [];
        }

        $people = NamePagePublishersAction::run($this->record);
        $details = ['time' => (string) $form->savedAt?->diffForHumans()];

        return [
            Callout::make(__('capell-admin::scratch_drafts.kept_title'))
                ->description($people === null
                    ? __('capell-admin::page_drafts.words_in_draft_nobody', $details)
                    : __('capell-admin::page_drafts.words_in_draft', [...$details, 'people' => $people]))
                ->icon(Heroicon::OutlinedDocumentText)
                ->color('warning')
                ->extraAttributes(['class' => 'mt-4', 'data-capell-words-in-page-draft' => true])
                ->footer([View::make('capell-admin::filament.resources.pages.kept-words')->viewData(['words' => array_values($words)])]),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $forms
     * @return array<string, array<string, mixed>> by the words themselves, so that none is listed twice
     */
    private function wordsMissingFromPage(array $forms): array
    {
        $page = is_array($this->data) ? $this->data : [];
        $words = [];

        foreach ($forms as $form) {
            foreach (KeptWords::missingFrom($this->withoutAutosaveMeta(is_array($form) ? $form : []), $page) as $entry) {
                $words[$entry['text']] ??= $entry;
            }
        }

        return $words;
    }

    /**
     * This person's own autosaves of the page, newest first: one for each tab that could not share the first.
     *
     * @return Collection<int, EditorScratchDraft>
     */
    private function keptDrafts(): Collection
    {
        return $this->ownAutosaves()->latest('saved_at')->get()
            ->filter(static fn (EditorScratchDraft $draft): bool => is_array($draft->payload))
            ->values();
    }

    /** @return Builder<EditorScratchDraft> */
    private function ownAutosaves(): Builder
    {
        return SiteAccess::current()->query(EditorScratchDraft::class)
            ->where('user_id', $this->currentUser()?->getAuthIdentifier())
            ->where('site_id', $this->record->site_id)
            ->where('record_type', $this->record->getMorphClass())
            ->where('record_id', $this->record->getKey())
            ->where('locale', app()->getLocale())
            ->where(fn (Builder $query): Builder => $query->where('context', self::AUTOSAVE_CONTEXT)->orWhere('context', 'like', self::AUTOSAVE_CONTEXT . ':%'))
            ->where('expires_at', '>', now());
    }

    private function contentLockHeartbeatComponent(): View
    {
        $conflict = $this->conflictingContentLock();
        $session = BuildPageEditorSessionAction::run(
            page: $this->record,
            user: $this->currentUser(),
            locale: app()->getLocale(),
            heartbeatUrl: Route::has('capell-admin.api.pages.content-lock.heartbeat')
                ? route('capell-admin.api.pages.content-lock.heartbeat', ['page' => $this->record, 'type' => $this->record->getMorphClass()])
                : '',
            releaseUrl: Route::has('capell-admin.api.pages.content-lock.release')
                ? route('capell-admin.api.pages.content-lock.release', ['page' => $this->record, 'type' => $this->record->getMorphClass()])
                : '',
            logoutUrl: Filament::getLogoutUrl(),
            csrfToken: csrf_token(),
            initialConflict: $conflict->isBlocked(),
        );

        return View::make('capell-admin::components.content-lock-heartbeat')
            ->viewData([
                'config' => [
                    ...$session->configuration(),
                    'localDraftSession' => $this->scratchDraftContext === self::PAGE_DRAFT_CONTEXT ? self::AUTOSAVE_CONTEXT : $this->scratchDraftContext,
                    'offersOwnCopy' => true,
                    'pageVersion' => $this->pageVersionOpen,
                    'localDraftOlderMessage' => (string) __('capell-admin::scratch_drafts.local_older'),
                    'localDraftOwnOlderMessage' => (string) __('capell-admin::scratch_drafts.local_older_own'),
                    'notSavedMessage' => (string) __('capell-admin::message.content_lock_not_saved'),
                    'notSavedHelp' => (string) __('capell-admin::message.content_lock_save_blocked'),
                    'newerSaveMessage' => (string) __('capell-admin::message.newer_save_blocked'),
                    'newerOwnSaveMessage' => (string) __('capell-admin::message.newer_save_blocked_own'),
                    'newerSaveHelp' => (string) __('capell-admin::message.newer_save_blocked_body'),
                    'reloadLabel' => (string) __('capell-admin::button.reload_page'),
                    'copyTextLabel' => (string) __('capell-admin::button.copy_my_text'),
                    'textCopiedMessage' => (string) __('capell-admin::message.text_copied'),
                    'copyTextFailedMessage' => (string) __('capell-admin::message.text_copy_failed'),
                    'localDraftChangedMessage' => (string) __('capell-admin::scratch_drafts.local_changed'),
                    'localDraftUnavailableMessage' => (string) __('capell-admin::scratch_drafts.local_unavailable'),
                    'localDraftDiscardConfirm' => (string) __('capell-admin::scratch_drafts.discard_confirm'),
                    'localDraftRestoreConfirm' => $this->restoreQuestion(),
                    'localDraftRestoreAlwaysAsks' => $this->colleaguesInPageDraft() !== [],
                    'localDraftAvailableMessage' => (string) __('capell-admin::scratch_drafts.local_available'),
                    'localDraftRestoreLabel' => (string) __('capell-admin::scratch_drafts.local_restore'),
                    'localDraftDiscardLabel' => (string) __('capell-admin::scratch_drafts.local_discard'),
                    'contentLockReadOnlyMessage' => $conflict->isBlocked()
                        ? (string) __('capell-admin::message.content_lock_held_by', ['name' => ResolveContentLockHolderNameAction::run($conflict->owner())])
                        : (string) __('capell-admin::message.content_lock_read_only'),
                    'contentLockHeldByMessage' => (string) __('capell-admin::message.content_lock_held_by'),
                    'contentLockPermissionMessage' => (string) __('capell-admin::message.content_lock_permission'),
                    'contentLockUnavailableMessage' => (string) __('capell-admin::message.content_lock_unavailable'),
                    'contentLockTakeoverLabel' => (string) __('capell-admin::button.take_over_content_lock'),
                ],
            ]);
    }

    private function takeOverContentLockAction(): Action
    {
        return Action::make('take-over-content-lock')
            ->label(__('capell-admin::button.take_over_content_lock'))
            ->icon('heroicon-o-lock-open')
            ->color('warning')
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::button.take_over_content_lock'))
            ->modalDescription(__('capell-admin::message.content_lock_takeover_confirmation'))
            ->visible(fn (): bool => ! $this->opensForReading() && $this->conflictingContentLock()->isBlocked())
            ->action(function (): void {
                $user = $this->currentUser();

                if (! $user instanceof Authenticatable) {
                    return;
                }

                Gate::forUser($user)->authorize('update', $this->record);

                ResolvePageEditorLockAction::run(new PageEditorLockRequestData(
                    record: $this->record,
                    user: $user,
                    operation: PageEditorLockOperation::TakeOver,
                ));

                // Words refused while the other person was editing are kept before the form goes.
                if ($this->notSavedBecauseOf !== null) {
                    $this->runInRecordContext(fn () => $this->saveScratchDraft());
                }

                $this->dispatch('content-lock-taken-over', pageId: (int) $this->record->getKey());

                Notification::make('content-lock-taken-over')
                    ->success()
                    ->title(__('capell-admin::message.content_lock_taken_over'))
                    ->send();

                // The form was loaded before the other person's last save, so it starts again from the page.
                $this->dispatch('content-lock-reloading', pageId: (int) $this->record->getKey());
                $this->redirect(static::getResource()::getUrl('edit', ['record' => $this->record]));
            });
    }

    private function conflictingContentLock(): PageEditorLockResultData
    {
        return ResolvePageEditorLockAction::run(new PageEditorLockRequestData(
            record: $this->record,
            user: $this->currentUser(),
            operation: PageEditorLockOperation::Inspect,
        ));
    }

    private function currentUser(): ?Authenticatable
    {
        $user = Auth::user();

        return $user instanceof Authenticatable ? $user : null;
    }

    private function notifyEditorSaved(): void
    {
        $this->dispatch('page-editor-saved', pageId: (int) $this->record->getKey(), recordClass: $this->record::class);
        $this->dispatch('page-editor-save-acknowledged', pageId: (int) $this->record->getKey(), data: is_array($this->data) ? $this->data : null);
    }

    /**
     * Opens the editor on this person's autosaved draft, so edits survive a reload
     * without anyone saving. The page itself is unchanged until they publish.
     */
    private function restoreOwnAutosave(): void
    {
        $draft = $this->ownAutosave();

        if (! $draft instanceof KeptPageForm) {
            return;
        }

        // The page was saved after this autosave: ask rather than put the older
        // changes back over it. Until they choose, nothing touches the autosave.
        if ($this->autosaveIsOlderThanPage($draft)) {
            $this->autosaveIsStale = true;
            $this->scratchDraftRevision = $draft->revision;
            $this->defaultAction = 'resolveStaleAutosave';

            return;
        }

        $this->applyOwnAutosave($draft);
    }

    /**
     * Whether the record was saved after the form this autosave came from was loaded, by anybody or
     * by this person in another tab. A save made in the autosave's own tab moved it on to the page
     * as it then was, so that one never counts.
     *
     * An autosave that did not store what it started from falls back to when it was written.
     */
    private function autosaveIsOlderThanPage(KeptPageForm $draft): bool
    {
        $payload = $draft->payload;
        $base = $payload[self::AUTOSAVE_PAGE_VERSION_KEY] ?? null;
        $version = RecordSaves::version($this->record);

        // Only pages record versions. An article or event may have none, so it goes by the time.
        if (is_int($base) && ($base > 0 || $version > 0)) {
            return $this->savesSince($base, 0, $this->copyThatRefused($draft)) !== [];
        }

        if ($this->stillHolds($payload[self::AUTOSAVE_SAVED_STATE_KEY] ?? null)) {
            return false;
        }

        $savedAt = RecordSaves::savedAt($this->record);
        $savedAtOpen = $payload[self::AUTOSAVE_RECORD_SAVED_AT_KEY] ?? null;

        // An editor left open can autosave after someone else's save, so when it was written says nothing.
        if (is_int($savedAtOpen)) {
            return $savedAtOpen !== $savedAt?->getTimestamp();
        }

        return $savedAt instanceof DateTimeInterface && $draft->savedAt instanceof CarbonImmutable && $savedAt > $draft->savedAt;
    }

    /**
     * What an autosave stores about the page its form was loaded from.
     *
     * @return array<string, mixed>
     */
    private function autosaveBase(): array
    {
        return [
            self::AUTOSAVE_PAGE_VERSION_KEY => $this->pageVersionOpen,
            ...($this->pageVersionOpen === 0 ? [
                self::AUTOSAVE_RECORD_SAVED_AT_KEY => $this->recordSavedAtOpen,
                self::AUTOSAVE_SAVED_STATE_KEY => $this->savedStateOpen,
            ] : []),
            ...($this->isRefusedForNewerSave() ? [self::AUTOSAVE_REFUSED_KEY => $this->getId()] : []),
            KeptPageForm::MADE_HERE_KEY => $this->getId(),
            ...($this->refusedByCopy !== null ? [self::AUTOSAVE_REFUSED_COPY_KEY => $this->refusedByCopy] : []),
            ...($this->restoredDraft !== null ? [self::AUTOSAVE_RESTORED_KEY => $this->restoredDraft] : []),
        ];
    }

    /**
     * What an autosave written from now on starts from. The words of a staged copy are only found in its
     * workspace: without them, they would look like a newer save as soon as the form is saved.
     */
    private function rememberSavedState(): void
    {
        $this->runInRecordContext(function (): void {
            $this->recordKeyOpen = (string) $this->record->getKey();
            $this->workspaceOpen = RecordSaves::workspaceOf($this->record);
            $this->pageVersionOpen = RecordSaves::version($this->record);
            $this->recordSavedAtOpen = RecordSaves::savedAt($this->record)?->getTimestamp();
            $this->savedStateOpen = $this->pageVersionOpen === 0 ? RecordSaves::state($this->record) : null;
            $this->otherVersionOpen = $this->newestVersionBySomebodyElse();
        });
    }

    /** Looks back only as far as a browser can still offer the copy it kept. */
    private function newestVersionBySomebodyElse(): int
    {
        if ($this->pageVersionOpen === 0) {
            return 0;
        }

        $versions = RecordSaves::versionsAfter($this->record, 0)
            ->where('created_at', '>=', now()->subMinutes(SaveEditorScratchDraftAction::DEFAULT_TTL_MINUTES))
            ->orderByDesc('aggregate_version')
            ->get(['aggregate_version', 'meta_data']);

        return (int) $versions->first(fn (object $version): bool => ! $this->isCurrentUser($this->versionEditor($version->meta_data)))?->aggregate_version;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withoutAutosaveMeta(array $payload): array
    {
        unset(
            $payload[self::AUTOSAVE_PAGE_VERSION_KEY],
            $payload[self::AUTOSAVE_RECORD_SAVED_AT_KEY],
            $payload[self::AUTOSAVE_SAVED_STATE_KEY],
            $payload[self::AUTOSAVE_IMAGES_KEY],
            $payload[self::AUTOSAVE_REFUSED_KEY],
            $payload[self::AUTOSAVE_REFUSED_COPY_KEY],
            $payload[self::AUTOSAVE_RESTORED_KEY],
            $payload[KeptPageForm::MADE_HERE_KEY],
            $payload[KeptPageForm::WRITERS_KEY],
        );

        return $payload;
    }

    /**
     * After a save or publication change made in this tab, the autosave is against the page as that
     * left it, so reopening it must not ask about it.
     *
     * @param  int  $savedPoint  the version this tab's save made, or its time for a record without versions
     */
    private function catchUpAutosaveToPage(int $savedPoint): void
    {
        $this->rememberSavedState();

        // Whatever was saved elsewhere after this tab's own save stays newer than the form.
        if ($this->pageVersionOpen > 0) {
            $this->pageVersionOpen = $savedPoint;
        } else {
            $this->recordSavedAtOpen = $savedPoint;
        }

        if (! $this->autosaveIsStale && $this->ownAutosave() instanceof KeptPageForm) {
            $this->saveScratchDraft();
        }
    }

    private function applyOwnAutosave(KeptPageForm $draft): bool
    {
        $this->useDraftImages($draft->payload[self::AUTOSAVE_IMAGES_KEY] ?? null, $draft->listsFilesOfEverybody());

        if (! $this->restoreRecoveredFormState($this->withUploadsBack($this->withLanguagesOfRecord($this->withoutAutosaveMeta($draft->payload)), $this->data, $draft->listsFilesOfEverybody()))) {
            return false;
        }

        $restored = $draft->payload[self::AUTOSAVE_RESTORED_KEY] ?? null;
        $this->restoredDraft = is_array($restored) && is_int($restored['id'] ?? null) && is_string($restored['revision'] ?? null)
            ? ['id' => $restored['id'], 'revision' => $restored['revision']]
            : null;
        $this->refusedByCopy = $this->copyThatRefused($draft);
        $this->scratchDraftRevision = $draft->revision;
        $this->autosavedAt = $draft->savedAt?->toIso8601String();
        $this->leaveOutDeletedFiles();

        return true;
    }

    /**
     * Gives the answer, but only for the autosave that was asked about. Another tab may have stored other words
     * since: then nothing is dropped, and the editor opens on what is there now or asks about that, as a reload does.
     *
     * @param  Closure(): bool  $answer
     * @return bool whether the question is settled
     */
    private function answersForAutosave(Closure $answer): bool
    {
        // A staged copy, its words and its photos are only found in its workspace.
        return $this->runInRecordContext(fn (): bool => $this->withAutosavesLocked(function () use ($answer): bool {
            $draft = $this->ownAutosave(locked: true);

            if (! $this->autosaveIsStale || ! $draft instanceof KeptPageForm || $draft->revision === $this->scratchDraftRevision) {
                return $answer();
            }

            Notification::make('editor-scratch-draft-changed')->warning()->title(__('capell-admin::scratch_drafts.stale_changed'))->send();
            // That tab may have saved the page too, so the form goes on from the page as it is now.
            $this->openPageAsSaved();
            $this->scratchDraftRevision = $draft->revision;
            $this->autosaveIsStale = $this->autosaveIsOlderThanPage($draft);

            if (! $this->autosaveIsStale && ! $this->applyOwnAutosave($draft)) {
                // The form cannot take these words, so they stay as they are and the question stays open.
                $this->autosaveIsStale = true;
            }

            return ! $this->autosaveIsStale;
        }));
    }

    /**
     * "Keep mine": puts the older autosave back in the form and moves it on to
     * the page as it now is. When the form cannot take it (the page's content
     * type changed since), the autosave stays exactly as it was and the
     * question stays open, so Use the published version is still possible.
     */
    private function keepOwnAutosave(): bool
    {
        if (! $this->autosaveIsStale) {
            return true;
        }

        $draft = $this->ownAutosave();

        // Another tab saved the page meanwhile, or settled the question itself.
        if (! $draft instanceof KeptPageForm) {
            $this->openPageAsSaved();
            Notification::make('editor-scratch-draft-moved')->warning()
                ->title(__('capell-admin::scratch_drafts.stale_moved'))
                ->body(__('capell-admin::scratch_drafts.stale_moved_body'))
                ->persistent()->send();

            return true;
        }

        $payload = $this->withLanguagesOfRecord($draft->payload);

        // The form is read-only while the question is open, so it is opened to take the restore.
        $this->autosaveIsStale = false;

        if (! $this->applyOwnAutosave($draft)) {
            $this->autosaveIsStale = true;

            return false;
        }

        // The answer is stored with their own changes even while a colleague holds the page, when nothing
        // else autosaves, so it is not asked again. It covers what was saved when the question was asked:
        // a save made since is asked about in turn.
        $answered = [...$payload, ...$this->autosaveBase()];

        if ($draft->isShared) {
            $this->savePageDraft($answered);
        } else {
            $this->scratchDraftRevision = SaveEditorScratchDraftAction::run(
                record: $this->record,
                user: $this->currentUser(),
                locale: app()->getLocale(),
                context: self::AUTOSAVE_CONTEXT,
                payload: $answered,
                ttlMinutes: SaveEditorScratchDraftAction::KEPT_TTL_MINUTES,
            )->revision;
        }

        $this->dispatch('page-scratch-draft-updated', pageId: (int) $this->record->getKey());

        return true;
    }

    /**
     * The languages and photos the page has now and an older autosave has not. After Keep mine the next save
     * takes them off the page, so the question names them. The form shows the page while the question is open.
     *
     * @return list<string>
     */
    private function leftOutOfAutosave(KeptPageForm $draft): array
    {
        $payload = $draft->payload;
        $translations = $payload['translations'] ?? null;
        $repeater = $this->form->getComponentByStatePath('translations', withHidden: true);
        $missing = [];

        if (is_array($translations) && $repeater instanceof TranslationsRepeater) {
            $languages = array_map(strval(...), array_filter(array_column($translations, 'language_id'), is_scalar(...)));

            foreach ($repeater->getCachedExistingRecords() as $key => $translation) {
                if ($translation instanceof Translation && ! isset($translations[$key]) && ! in_array((string) $translation->getAttribute('language_id'), $languages, true)) {
                    $missing[] = (string) $translation->language->name;
                }
            }
        }

        return array_values(array_unique(array_filter([...$missing, ...$this->filesLeftOutOf($payload)])));
    }

    /** "Use the published version": drops the older autosave and keeps the page as it is. */
    private function useSavedPageOverAutosave(): void
    {
        if (! $this->autosaveIsStale) {
            return;
        }

        $this->openPageAsSaved();
        $this->discardEditorScratchDraft();
    }

    /** The page may have been saved again while the question was open, by anybody and in any tab. */
    private function openPageAsSaved(): void
    {
        $this->autosaveIsStale = false;
        $this->record->refresh();
        $this->runInRecordContext(fn () => $this->rememberSavedState());
        $this->fillForm();
        $this->restoredDraft = null;

        if ($this->usesPageDraft()) {
            $this->showPageDraft(PageDraft::of($this->record, lock: true));
            $this->autosavedAt = null;
        }
    }

    /** Nothing saves while the changed-page question waits for an answer. */
    private function isSaveBlockedByUnansweredAutosave(): bool
    {
        if (! $this->autosaveIsStale) {
            return false;
        }

        Notification::make('page-autosave-unanswered')
            ->warning()
            ->title(__('capell-admin::scratch_drafts.stale_unanswered'))
            ->send();

        return true;
    }

    /**
     * Runs the callback while no other tab can store or drop an autosave of this record: they all take this lock
     * first. What the callback looks up is then still so when it writes.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function withAutosavesLocked(Closure $callback): mixed
    {
        // Asked before the transaction starts: its first read fixes what it sees, and MariaDB from 11.6.2 on refuses to lock
        // a row that somebody changed since. The words typed here would then be kept nowhere.
        $record = SiteAccess::current()->query($this->record::class)->whereKey($this->record->getKey())->lockForUpdate();

        return $this->record->getConnection()->transaction(function () use ($callback, $record): mixed {
            $record->first();

            return $callback();
        });
    }

    /**
     * What this form is kept in: the page's draft, or this person's own words.
     *
     * @param  bool  $locked  read what is stored now, also when this request has read it before in a transaction
     */
    private function ownAutosave(bool $locked = false): ?KeptPageForm
    {
        if ($this->usesPageDraft()) {
            return Gate::allows('update', $this->record) ? KeptPageForm::shared(PageDraft::of($this->record, $locked)) : null;
        }

        return KeptPageForm::own($this->ownWords(locked: $locked));
    }

    private function ownWords(string $context = self::AUTOSAVE_CONTEXT, bool $locked = false): ?EditorScratchDraft
    {
        $user = $this->currentUser();

        if ($this->isTrashedRecord() || ! $user instanceof Authenticatable || ! Gate::forUser($user)->allows('update', $this->record)) {
            return null;
        }

        $draft = SiteAccess::current()->query(EditorScratchDraft::class)
            ->where('user_id', $user->getAuthIdentifier())
            ->where('site_id', $this->record->site_id)
            ->where('record_type', $this->record->getMorphClass())
            ->where('record_id', $this->record->getKey())
            ->where('locale', app()->getLocale())
            ->where('context', $context)
            ->where('expires_at', '>', now())
            ->when($locked, fn (Builder $query) => $query->lockForUpdate())
            ->first();

        return $draft instanceof EditorScratchDraft ? $draft : null;
    }

    /**
     * All of one person's tabs share one autosave. Words another tab was told are kept, because its save was
     * refused, move out of the way of this tab's, and the editor offers to restore them.
     */
    private function setAsideRefusedAutosave(): void
    {
        $draft = $this->ownWords(locked: true);
        $tab = is_array($draft?->payload) ? ($draft->payload[self::AUTOSAVE_REFUSED_KEY] ?? null) : null;

        // This tab may have opened with those words itself; then they are its own.
        if (! $draft instanceof EditorScratchDraft || ! is_string($tab) || $draft->revision === $this->scratchDraftRevision) {
            return;
        }

        $context = $this->refusedContext($tab);

        SiteAccess::current()->query(EditorScratchDraft::class)
            ->where($draft->only(['user_id', 'site_id', 'record_type', 'record_id', 'locale']))
            ->where('context', $context)
            ->delete();

        $draft->setAttribute('context', $context);
        $draft->save();
    }

    /**
     * The other way round: this tab's own save was refused while another tab's words are in the shared autosave.
     * Those are not published yet either, so from now on this tab keeps its words beside them.
     */
    private function leaveAutosaveToOtherTab(): void
    {
        if ($this->scratchDraftContext !== self::AUTOSAVE_CONTEXT) {
            return;
        }

        $context = $this->refusedContext($this->getId());
        $setAside = $this->ownWords($context, locked: true);
        $shared = $this->ownWords(locked: true);

        if (! $setAside instanceof EditorScratchDraft && (! $shared instanceof EditorScratchDraft || $shared->revision === $this->scratchDraftRevision)) {
            return;
        }

        $this->scratchDraftContext = $context;
        $this->scratchDraftRevision = $setAside?->revision;
        $this->dispatch('page-scratch-context-changed', pageId: (int) $this->record->getKey(), context: $context);
        $this->dispatch('page-scratch-draft-conflict', pageId: (int) $this->record->getKey(), currentContext: $context);
    }

    private function refusedContext(string $tab): string
    {
        return self::AUTOSAVE_CONTEXT . ':' . hash('xxh128', $tab);
    }

    private function isRefusedForNewerSave(): bool
    {
        return $this->newerSaveBy !== null || $this->newerOwnSaveAt !== null;
    }

    /**
     * Whether a package staged the form. It saves the form in a copy of the page, and that save can be refused, for a
     * newer one or for somebody who is editing the copy. A package that does not notice goes on to say that all went
     * well and to open the copy, which holds other words. So the save decides here: when it was refused the form
     * stays, its words are kept and nothing says they were saved.
     *
     * @param  Closure(): bool  $stage
     */
    private function stagedByPackage(Closure $stage): bool
    {
        $this->formWasSaved = null;
        $held = HeldNotifications::hold();

        try {
            $staged = $stage();
        } catch (Halt $halt) {
            $this->keepRefusedWords();

            throw $halt;
        } finally {
            $held->release(withSuccess: $this->formWasSaved !== false);
        }

        if ($this->formWasSaved !== false) {
            return $staged;
        }

        store($this)->set('redirect', null);
        store($this)->set('skipRender', false);
        $this->keepRefusedWords();

        return false;
    }

    /** After a package could not stage the form: its copy is undone by now, so the words go in the form's own draft. */
    private function keepRefusedWords(): void
    {
        if ($this->formWasSaved === false) {
            $this->runInRecordContext(fn () => $this->saveScratchDraft());
        }
    }

    /** The preview shows words that are live or gone now. */
    private function forgetPreview(): void
    {
        $user = $this->currentUser();

        if (ReviewableRecords::includes($this->record) && $user instanceof Authenticatable) {
            PagePreviewDrafts::forget($this->record, $user);
        }
    }

    private function discardEditorScratchDraft(): void
    {
        // The older autosave waits for Keep mine or Use the published version; only the answer may remove it.
        if ($this->autosaveIsStale) {
            return;
        }

        // A page sent for review keeps its draft, and what is saved in the copy from then on still counts for it.
        if (! $this->isStandInRecord()) {
            $this->refusedByCopy = null;
        }

        $this->forgetPreview();

        if ($this->usesPageDraft()) {
            $this->takeFormOutOfPageDraft();
            $this->notSavedBecauseOf = null;
            $this->dispatch('page-scratch-draft-updated', pageId: (int) $this->record->getKey());

            return;
        }

        $result = $this->withAutosavesLocked(function (): PageEditorScratchDraftResultData {
            $this->setAsideRefusedAutosave();

            return DiscardPageEditorScratchDraftAction::run(
                page: $this->record,
                user: $this->currentUser(),
                locale: app()->getLocale(),
                context: $this->scratchDraftContext,
                expectedRevision: $this->scratchDraftRevision,
            );
        });

        if (! $result->hasUser()) {
            return;
        }

        if ($result->affectedRows === 1) {
            $this->scratchDraftRevision = null;
        }

        $this->autosavedAt = null;
        $this->notSavedBecauseOf = null;

        $this->dispatch('page-scratch-draft-updated', pageId: (int) $this->record->getKey());
    }

    /** The changes that were put back are saved now, so they are no longer on offer. Typed on in their own tab since, they stay. */
    private function forgetRestoredDraft(): void
    {
        // A copy was saved then, and the draft belongs to the page: it goes once the package says the copy is staged.
        if ($this->restoredDraft === null || $this->autosaveIsStale || $this->isStandInRecord()) {
            return;
        }

        SiteAccess::current()->query(EditorScratchDraft::class)
            ->whereKey($this->restoredDraft['id'])
            ->where('user_id', Auth::id())
            ->where('record_type', $this->record->getMorphClass())
            ->where('record_id', $this->record->getKey())
            ->where('revision', $this->restoredDraft['revision'])
            ->delete();

        $this->restoredDraft = null;
    }

    private function notifyContentLockConflict(?Authenticatable $user, bool $saveBlocked = false): void
    {
        $name = ResolveContentLockHolderNameAction::run($user);

        Notification::make($saveBlocked ? 'content-lock-save-blocked' : 'content-lock-active')
            ->warning()
            ->title($saveBlocked
                ? (string) __('capell-admin::message.content_lock_not_saved', ['name' => $name])
                : (string) __('capell-admin::message.content_lock_active', ['name' => $name]))
            ->body($saveBlocked ? (string) __('capell-admin::message.content_lock_save_blocked') : null)
            ->persistent()
            ->send();
    }

    private function draftHandler(): ?object
    {
        return app()->bound('capell.workspace.page-draft-handler')
            ? resolve('capell.workspace.page-draft-handler')
            : null;
    }

    private function callDraftHandler(object $handler, string $method, mixed ...$arguments): bool
    {
        $callback = [$handler, $method];

        if (! is_callable($callback)) {
            throw new InvalidArgumentException(sprintf('Page draft handler method %s is not callable.', $method));
        }

        $callback(...$arguments);

        return true;
    }

    private function deletePageAction(): DeletePageAction
    {
        return DeletePageAction::make()
            ->label(fn (): string => __('capell-admin::button.delete'))
            // Deleting a page visitors see takes it down, which needs review.
            ->hidden(fn (): bool => $this->record->trashed() || $this->editsNeedReview())
            ->successRedirectUrl(function (): ?string {
                $resource = GetResourceFromBlueprintAction::run($this->record->blueprint);
                if ($resource !== null) {
                    return $resource::getUrl();
                }

                return GetEditPageResourceUrlAction::run($this->record);
            })
            ->modalContent(fn (): ViewContract => view('capell-admin::components.record-deletion-impact', [
                'impact' => BuildPageDeletionImpactAction::run($this->record),
            ]))
            ->before(function (self $livewire, DeletePageAction $action): void {
                if (! $livewire->validateDelete($this->record)) {
                    $action->halt();
                }
            })
            ->successNotification(DeletedRecordsMessage::afterOne(...));
    }

    /**
     * @param  Pageable<Model>  $page
     */
    private function applyPageUrlRewrite(Pageable $page): void
    {
        $this->urlChanges = [];
        $this->descendantUrlChanges = [];

        $rewrite = resolve(PageUrlRewritePromptState::class)->consume($page);

        if ($rewrite === null) {
            return;
        }

        $this->urlChanges = collect($rewrite->urlChanges)
            ->mapWithKeys(fn (array $change, int $languageId): array => [$languageId => $change['old']])
            ->all();
        $this->descendantUrlChanges = collect($rewrite->descendantUrlChanges)
            ->mapWithKeys(fn (array $changes, int $pageId): array => [
                $pageId => collect($changes)
                    ->mapWithKeys(fn (array $change, int $languageId): array => [$languageId => $change['old']])
                    ->all(),
            ])
            ->all();
    }

    private function notifyUrlChanges(): void
    {
        if ($this->urlChanges === []) {
            return;
        }

        Notification::make('url-changes')
            ->info()
            ->title(__('capell-admin::message.url_changed'))
            ->body(
                function (): HtmlString {
                    /** @var class-string<Language> $model */
                    $model = Language::class;

                    $languages = $model::query()->whereIn('id', array_keys($this->urlChanges))->get()->keyBy('id');

                    $descendantsLine = $this->descendantUrlChanges === []
                        ? ''
                        : '<br />' . e(__('capell-admin::generic.url_changes_descendants', [
                            'count' => count($this->descendantUrlChanges),
                        ]));

                    return new HtmlString(
                        __('capell-admin::generic.url_changes_info') .
                        '<br />' .
                        collect($this->urlChanges)
                            ->map(function (string $url, int $langId) use ($languages): string {
                                $language = $languages->get($langId);

                                return sprintf(
                                    '• <strong>%s:</strong> %s',
                                    e($language instanceof Language ? $language->name : ''),
                                    e($url),
                                );
                            })
                            ->implode('<br />') .
                        $descendantsLine,
                    );
                },
            )
            ->actions([
                $this->addUrlRedirectNotificationAction(),
            ])
            ->persistent()
            ->send();
    }

    private function addUrlRedirectNotificationAction(): Action
    {
        return Action::make('add-redirect')
            ->label(__('capell-admin::button.add_redirect'))
            ->requiresConfirmation()
            ->modalDescription(fn (): string => $this->descendantUrlChanges === []
                ? __('capell-admin::message.add_url_redirect_confirmation')
                : __('capell-admin::message.add_url_redirect_confirmation_with_descendants', [
                    'count' => count($this->descendantUrlChanges),
                ]))
            ->visible(fn (): bool => auth()->user()?->can('create', PageUrl::class) ?? false)
            ->button()
            ->icon('heroicon-o-plus')
            ->badge(fn (): int => count($this->urlChanges) + array_sum(array_map(count(...), $this->descendantUrlChanges)))
            ->dispatchTo(static::getName(), 'add-url-redirects', [$this->urlChanges, $this->descendantUrlChanges]);
    }

    private function validateParentLanguages(): bool
    {
        $data = PageTranslationsRepeater::withoutUnwritten($this->getSchema('form'), is_array($this->data) ? $this->data : []);
        $parentId = $data['parent_id'] ?? null;

        $selectedLangIds = [];
        foreach ((array) ($data['translations'] ?? []) as $translation) {
            if (isset($translation['language_id'])) {
                $selectedLangIds[] = $translation['language_id'];
            }
        }

        $selectedLangIds = array_map(intval(...), $selectedLangIds);

        $parent = SiteAccess::current()->query(Page::class)
            ->withWhereHas('blueprint')
            ->with('translations')
            ->firstWhere('id', $parentId);

        if ($parent === null) {
            return true;
        }

        $langIds = $parent->translations->pluck('language_id')->toArray();

        foreach ($selectedLangIds as $language_id) {
            if (in_array($language_id, $langIds, true)) {
                continue;
            }

            $language = Language::query()->find($language_id);
            $languageName = $language instanceof Language ? $language->name : '';

            $canEditParent = Gate::allows('update', $parent);
            Notification::make('page_language_parent')
                ->warning()
                ->title(__('capell-admin::message.page_language_parent', ['name' => e($languageName)]))
                ->body($canEditParent ? __('capell-admin::parent_languages.handoff') : __('capell-admin::parent_languages.ask_editor'))
                ->actions($canEditParent ? [
                    Action::make('edit')
                        ->button()
                        ->label(__('capell-admin::generic.edit') . ' ' . Str::limit($parent->name, 30))
                        ->url(GetEditPageResourceUrlAction::run($parent))
                        ->openUrlInNewTab(),
                ] : [])
                ->send();

            return false;
        }

        return true;
    }
}
