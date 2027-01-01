<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Pages\Pages;

use Capell\Admin\Actions\EditorImpact\BuildRecordImpactPreviewAction;
use Capell\Admin\Actions\MutateContentPresenterAction;
use Capell\Admin\Actions\Pages\BuildPageDeletionImpactAction;
use Capell\Admin\Actions\Pages\BuildPageEditorSessionAction;
use Capell\Admin\Actions\Pages\CancelPageScheduleAction;
use Capell\Admin\Actions\Pages\DiscardPageEditorScratchDraftAction;
use Capell\Admin\Actions\Pages\RecordDescendantUrlRedirectsAction;
use Capell\Admin\Actions\Pages\RecordPageUrlRedirectsAction;
use Capell\Admin\Actions\Pages\ResolveContentLockHolderNameAction;
use Capell\Admin\Actions\Pages\ResolvePageAvailabilityStateAction;
use Capell\Admin\Actions\Pages\ResolvePageEditorLockAction;
use Capell\Admin\Actions\Pages\ResolvePageEditorProviderAction;
use Capell\Admin\Actions\Pages\ResolvePageSavingAction;
use Capell\Admin\Actions\Pages\SavePageAuthoringAction;
use Capell\Admin\Actions\Pages\SavePageEditorScratchDraftAction;
use Capell\Admin\Actions\Pages\SchedulePageAction;
use Capell\Admin\Actions\Pages\ValidatePageAuthoringAction;
use Capell\Admin\Actions\Publishing\RevertRecordToDraftAction;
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
use Capell\Admin\Data\Pages\PageSavingData;
use Capell\Admin\Data\Pages\PageSavingLineData;
use Capell\Admin\Data\Pages\PageUrlRedirectRequestData;
use Capell\Admin\Data\RecordStateData;
use Capell\Admin\Enums\AdminZone;
use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Enums\ListenerEnum;
use Capell\Admin\Enums\PageEditorLockOperation;
use Capell\Admin\Enums\PageEditorScratchDraftStatus;
use Capell\Admin\Enums\PageStandingEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RollbackDirection;
use Capell\Admin\Enums\SaveButtonEnum;
use Capell\Admin\Enums\SaveMenuEnum;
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
use Capell\Admin\Filament\Resources\Pages\Actions\ReviewAiContentHeaderAction;
use Capell\Admin\Filament\Resources\Pages\Actions\RevisionsHeaderAction;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\RelationManagers\UrlsRelationManager;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\AdminZoneRegistry;
use Capell\Admin\Support\EventSourcing\EventSourcedRestoreAccess;
use Capell\Admin\Support\Filament\RenderedStateBindings;
use Capell\Admin\Support\HeaderActions\ArrangeHeaderActions;
use Capell\Admin\Support\Livewire\FormContent;
use Capell\Admin\Support\Livewire\StoppedSave;
use Capell\Admin\Support\Livewire\StoredRecord;
use Capell\Admin\Support\Notifications\DeletedRecordsMessage;
use Capell\Admin\Support\PageDrafts\KeptPageForm;
use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Admin\Support\Pages\HeldNotifications;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Admin\Support\Pages\PageUrlRewritePromptState;
use Capell\Admin\Support\Pages\RecordSaves;
use Capell\Admin\Support\Pages\VisitorAccess;
use Capell\Admin\Support\PageUrlPresenter;
use Capell\Admin\Support\Publishing\SavingMoment;
use Capell\Admin\Support\Publishing\ScheduleTime;
use Capell\Admin\Support\Publishing\SetupAdviceWarning;
use Capell\Admin\Support\Schemas\AdminSchemaExtensionPipeline;
use Capell\Admin\Support\TypedWork\SecretFields;
use Capell\Core\Actions\ContentLocks\ReleaseContentLockAction;
use Capell\Core\Actions\EditorScratchDrafts\SaveEditorScratchDraftAction;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Actions\GetResourceFromBlueprintAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\Publishing\PageApprovals;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\EventSourcing\Support\PageRevisionBatch;
use Capell\Core\Exceptions\PageDraftNotPublishedException;
use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\Core\Support\CapellCoreHelper;
use Capell\Core\Support\Database\ConcurrencyErrors;
use Capell\Core\Support\Dates\DisplayDate;
use Capell\Core\Support\Diagnostics\SchedulerHeartbeat;
use Capell\Core\Support\PageTree\PageTreeLock;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublishAbility;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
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
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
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

    private const string SLOT_PREVIEW = 'preview';

    private const string SLOT_MENU_PAGE = 'menu-page';

    private const string SLOT_MENU_CONTRIBUTED = 'menu-contributed';

    private const string SLOT_MENU_DIAGNOSTICS = 'menu-diagnostics';

    private const string SLOT_MENU_DANGER = 'menu-danger';

    private const string SLOT_PRIMARY = 'primary';

    /** Opened from elsewhere on the screen, so it is in no menu: {@see cacheInteractsWithHeaderActions()}. */
    private const string SLOT_UNLISTED = 'unlisted';

    private const string SLOT_PUBLISH_MENU = 'publish-menu';

    /** What one person typed and did not save, in a place of its own for each tab: `page-editor:<tab>`. */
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
    private const string AUTOSAVE_SAVED_STATE_KEY = PageFormDraftPart::SAVED_STATE_KEY;

    /**
     * Stored with an autosave that has images added to its text: the draft's copy of
     * each, by upload key. The browser's own recovery still names them by that key.
     */
    private const string AUTOSAVE_IMAGES_KEY = '_capell_draft_images';

    /** What the browser calls these words. */
    private const string AUTOSAVE_PRINT_KEY = '_capell_print';

    /** Stored by earlier versions: the tab a refused autosave came from. */
    private const string AUTOSAVE_REFUSED_KEY = '_capell_refused_in';

    /** Stored with an autosave a package could not stage, because its copy of the page was refused: the workspace of that copy. */
    private const string AUTOSAVE_REFUSED_COPY_KEY = '_capell_refused_copy';

    /** Stored by earlier versions: the changes a form had taken back. */
    private const string AUTOSAVE_RESTORED_KEY = '_capell_restored';

    /** Stored with an autosave: the draft of the page its form was opened on, if any. */
    private const string AUTOSAVE_PAGE_DRAFT_KEY = '_capell_page_draft';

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

    /** When what was typed in this tab was last kept. The browser lets go of its own copy then. */
    #[Locked]
    public ?string $autosavedAt = null;

    /** When this person last typed here on another visit, in milliseconds: the browser does not offer the same words again. */
    #[Locked]
    public ?int $wordsLeftAt = null;

    /** What the browser called those words when it sent them while the tab closed, so it knows its own copy of them. */
    #[Locked]
    public ?string $wordsLeftPrint = null;

    #[Locked]
    public ?string $wordsLeftTab = null;

    /** @var array<string, mixed> What the page held when words that were continued here were typed, until they are saved. */
    #[Locked]
    public array $continuedFrom = [];

    /** The version of the page that the words in this form were begun on. */
    #[Locked]
    public ?int $wordsBeganOn = null;

    /** When a record without versions, such as an article, was last saved before the words in this form were begun. */
    #[Locked]
    public ?int $wordsBeganAfterSaveAt = null;

    /** Whether this person said that the continued words may replace what somebody else has saved since. */
    #[Locked]
    public bool $replacesNewerSave = false;

    /** @var array{save?: string, data?: array<string, mixed>} The save that waits for that answer. */
    #[Locked]
    public array $waitingSave = [];

    /** The form as this tab last loaded or stored it, as a hash. A form that still equals it holds nothing unsaved. */
    #[Locked]
    public ?string $storedFormHash = null;

    /** The form as it is kept for this person alone from this tab, as a hash. Null while nothing is kept. */
    #[Locked]
    public ?string $keptFormHash = null;

    /**
     * Whether the form of this answer is stored, or kept, just as it stands. The browser goes by this and by what was
     * changed there since, and by nothing it remembers itself: a button changes the form after its words were kept,
     * also in the same request, and a save can be undone.
     */
    #[Locked]
    public bool $isFormKept = true;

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

    /** Whether the form is larger than what is kept for somebody, so what was typed is only in this window. */
    #[Locked]
    public bool $isTooLargeToKeep = false;

    /** Who saved the page after this form last loaded or saved it, once a save was refused because of it. */
    #[Locked]
    public ?string $newerSaveBy = null;

    /** When this person saved the page in another tab, once a save was refused because of it. */
    #[Locked]
    public ?string $newerOwnSaveAt = null;

    /** The workspace of a staged copy that refused this form. What is saved in that copy is asked about before the form replaces it. */
    #[Locked]
    public ?int $refusedByCopy = null;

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

    /** Whether this request opens the form, so what is in it is what is stored. */
    private bool $isOpening = false;

    /** @var array{0: array<string, mixed>|null, 1: string}|null the form that was read last in this request, and its hash */
    private ?array $hashedForm = null;

    private ?string $printOfWords = null;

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

    /** How this person saves the page, kept only while the editor is drawn, as {@see $answersWhileDrawing}. */
    private ?PageSavingData $savingWhileDrawing = null;

    /** @var array{0: array{id: int, name: string}|null}|null The open workspace, kept only while the editor is drawn. */
    private ?array $openWorkspaceWhileDrawing = null;

    /** What the header was arranged for. A save can change it, and then the buttons change with it. */
    private ?PageSavingData $arrangedFor = null;

    /** @var list<Action> Ready to open, though no button or menu of the header shows them. */
    private array $unlistedHeaderActions = [];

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
        $this->scratchDraftContext = $this->contextOfThisTab();
        parent::mount($record);
        $this->lookForWordsLeft();

        $this->rememberSavedState();

        // A draft that goes live at its date holds nobody up who is editing the page then.
        if (! $this->goesLiveByItself()) {
            $this->acquirePageLock();
        }

        $this->runInRecordContext(fn () => $this->openPageDraft());
        $this->isOpening = true;
    }

    /** The editor that held the page's words when the form opened. It has an address while this person may open it. */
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

        // A tab that was open during an update kept its words in the page's draft until now.
        $this->scratchDraftContext = $this->contextOfThisTab();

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

        // Read-only while the page is in the bin, so nothing typed then is lost.
        return $resource::configuredForm($schema, ConfiguratorContextData::forEdit(
            ConfiguratorTypeEnum::Page,
            $resource::getResourceName(),
        ))->disabled(fn (): bool => $this->isTrashedRecord());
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
            : new HtmlString(view('capell-admin::components.record-state-summary', ['states' => $states, 'explains' => true])->render());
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
        // The open form holds the choice the page had when it was opened. Saving reads the words back by it,
        // so an old one would give the new editor words in the other editor's shape.
        $this->data['content_structure_override'] = $contentStructure->value;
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

        if ($this->isSaveBlockedByContentLock() || $this->isSaveBlockedByNewerSave() || $this->isNewerSaveAskedAbout('saveAsDraft')) {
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

        if ($this->isSaveBlockedByContentLock() || $this->isSaveBlockedByNewerSave() || $this->isNewerSaveAskedAbout('saveAsDraftWithLocation', $data)) {
            return;
        }

        $handler = $this->draftHandler();

        if ($handler !== null && $this->hasEveryUpload()) {
            if (! $this->stagedByPackage(fn (): bool => $this->callDraftHandler($handler, 'saveAsDraftWithLocation', $this, $data))) {
                return;
            }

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
            $this->knowFilesOfOwnWords();
            $this->data = $this->withKeptImages($this->data ?? []);
            $this->hasEveryUpload(isRecovered: true);
            $this->runInRecordContext(fn () => $this->leaveOutDeletedFiles());
        }

        $this->keepWords(onlyUnsaved: true);
    }

    /**
     * Called by the editor a few seconds after typing stops. It keeps the form in
     * this person's one autosaved draft of the page, overwriting the last one. It
     * never saves the page, so it never publishes and records no version.
     *
     * The browser may send it in one request with a save, and it runs after that save then.
     *
     * @param  string|null  $print  what the browser calls these words, sent while the tab closes
     */
    public function autosave(?string $print = null): void
    {
        $this->printOfWords = $print !== null && preg_match('/^[0-9a-z-]{1,40}$/', $print) === 1 ? $print : null;

        $user = $this->currentUser();

        if ($this->isTrashedRecord() || ! $user instanceof Authenticatable || ! Gate::forUser($user)->allows('update', $this->record)) {
            return;
        }

        $this->keepWords(onlyUnsaved: true);
    }

    /** Once for a request, however many fields it sent: this reads the whole form. */
    public function dehydrate(): void
    {
        // An editor that extends this one may still have filled in something when the form opened. Nobody typed that.
        if ($this->isOpening) {
            $this->storedFormHash = $this->hashOfContent();
        }

        $this->wordsBeganOn = $this->continuedFrom[self::AUTOSAVE_PAGE_VERSION_KEY] ?? $this->pageVersionOpen;
        $this->wordsBeganAfterSaveAt = $this->wordsBeganOn === 0 ? ($this->continuedFrom[self::AUTOSAVE_RECORD_SAVED_AT_KEY] ?? $this->recordSavedAtOpen) : null;
        $hash = $this->hashOfContent();
        $this->isFormKept = $hash === ($this->keptFormHash ?? $this->storedFormHash);

        // The question before leaving compares every setting, the empty ones too, so it would come for a saved page.
        if ($hash === $this->storedFormHash) {
            $this->rememberData();
        }
    }

    /** Whether visitors do not see all of this page yet, also before anything is typed. */
    public function hasPreview(): bool
    {
        return $this->saving()->hasPreview;
    }

    /**
     * The badge that opens a preview, beside the one that says where the page stands. An extension brings it, with
     * {@see PagePreviewActionExtender}; the first one this person may use is shown, always as a badge with an eye.
     */
    public function previewBadge(): ?Action
    {
        foreach ($this->unlistedHeaderActions as $action) {
            if (($this->headerActionPlacement[spl_object_id($action)] ?? null) === self::SLOT_PREVIEW && $action->isVisible()) {
                return $action->badge()->color('gray')->icon(Heroicon::OutlinedEye);
            }
        }

        return null;
    }

    /** The badge beside the name: where the page itself stands, whatever has been typed since. */
    public function standing(): PageStandingEnum
    {
        return $this->saving()->standing;
    }

    /** When what is typed in this tab was last kept for this person alone. */
    public function keptWork(): ?string
    {
        return $this->autosavedAt === null ? null : (string) __('capell-admin::page_saving.kept', [
            'time' => SavingMoment::brief(CarbonImmutable::parse($this->autosavedAt), ScheduleTime::zoneFor($this->record)),
        ]);
    }

    /** What to say while what was typed is only in this window. */
    public function workNotKept(): ?string
    {
        return match (true) {
            $this->isTooLargeToKeep => (string) __('capell-admin::page_saving.not_kept_too_large'),
            $this->wordsAreNotKept, $this->notSavedBecauseOf !== null => (string) __('capell-admin::page_saving.not_kept'),
            default => null,
        };
    }

    /** @param array<string, mixed> $data */
    #[On('page-scratch-draft-restored')]
    public function restoreEditorScratchDraft(int $pageId, array $data, ?int $draftId = null, ?string $revision = null, ?string $contentHash = null): void
    {
        $user = $this->currentUser();

        if ($pageId !== (int) $this->record->getKey()
            || ! $user instanceof Authenticatable
            || ! Gate::forUser($user)->allows('update', $this->record)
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
        }

        // Looked up while the form still shows the page.
        $kept = KeptPageForm::own($draft);
        [$isOlder, $missing] = $kept instanceof KeptPageForm
            ? $this->runInRecordContext(fn (): array => $this->savesSinceAutosave($kept) === [] && ! $this->beganOnAnotherDraft($kept) ? [false, []] : [true, $this->leftOutOfAutosave($kept)])
            : [false, []];

        $this->useDraftImages($data[self::AUTOSAVE_IMAGES_KEY] ?? null, $kept?->listsFilesOfEverybody() ?? false);
        // A staged copy's texts and pictures are only found inside its workspace.
        $isRestored = $this->runInRecordContext(fn (): bool => $this->restoreRecoveredFormState($this->withUploadsBack(
            $this->withoutAutosaveMeta($this->withLanguagesOfRecord($data)),
            $this->data,
            $kept?->listsFilesOfEverybody() ?? false,
        )));

        if (! $isRestored) {
            return;
        }

        $this->restoresOverPageDraft();
        $this->autosavedAt = now()->toIso8601String();
        $this->continuedFrom = $draft instanceof EditorScratchDraft
            ? Arr::only($draft->payload, [self::AUTOSAVE_PAGE_VERSION_KEY, self::AUTOSAVE_RECORD_SAVED_AT_KEY, self::AUTOSAVE_SAVED_STATE_KEY])
            : [];
        $this->replacesNewerSave = false;

        // From here on they are what is typed in this tab, so nobody is asked about them again.
        if ($draft instanceof EditorScratchDraft && $draft->context !== $this->scratchDraftContext) {
            $this->withAutosavesLocked(function () use ($draft): void {
                $this->ownWords(locked: true)?->delete();
                $draft->setAttribute('context', $this->scratchDraftContext);
                $draft->save();
            });
            $this->dispatch('page-scratch-draft-updated', pageId: (int) $this->record->getKey());
        }

        $this->refusedByCopy = $kept instanceof KeptPageForm ? $this->copyThatRefused($kept) : $this->refusedByCopy;
        $this->runInRecordContext(fn () => $this->leaveOutDeletedFiles());
        $this->keptFormHash = $draft instanceof EditorScratchDraft ? $this->hashOfContent() : null;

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
     * @param  int|null  $version  what the page stood at when these words were begun
     * @param  string|null  $tab  the tab they were typed in
     * @param  int|null  $savedAt  when a record without versions was last saved by then
     * @return bool whether the form took it, so the browser knows whether it may let go of its copy
     */
    public function restoreBrowserCopy(array $data, ?int $version = null, ?string $tab = null, ?int $savedAt = null): bool
    {
        $user = $this->currentUser();

        if (! $user instanceof Authenticatable
            || ! Gate::forUser($user)->allows('update', $this->record)
        ) {
            return false;
        }

        $this->knowFilesOfOwnWords();

        return $this->runInRecordContext(function () use ($data, $version, $tab, $savedAt): bool {
            $data = $this->withKeptImages($this->withLanguagesOfRecord($this->withoutAutosaveMeta($data)));

            if (! $this->restoreRecoveredFormState($this->withUploadsBack($data, $this->data))) {
                return false;
            }

            $this->leaveOutDeletedFiles();
            $this->restoresOverPageDraft();
            $this->continuedFrom = match (true) {
                $version !== null && $version >= 0 && $version < $this->pageVersionOpen => [self::AUTOSAVE_PAGE_VERSION_KEY => $version, self::AUTOSAVE_RECORD_SAVED_AT_KEY => 0],
                $version === 0 && $savedAt !== null && $savedAt < (int) $this->recordSavedAtOpen => [self::AUTOSAVE_PAGE_VERSION_KEY => 0, self::AUTOSAVE_RECORD_SAVED_AT_KEY => $savedAt],
                default => [],
            };
            $this->replacesNewerSave = false;
            $this->autosavedAt = null;
            $this->saveScratchDraft();

            if ($this->autosavedAt !== null) {
                $this->dropEarlierWordsOf($tab);
            }

            return true;
        });
    }

    /** "Discard browser changes": the earlier words of the same tab go too, or they would be asked about next. */
    public function discardBrowserCopy(?string $tab = null): void
    {
        $user = $this->currentUser();

        if ($user instanceof Authenticatable && Gate::forUser($user)->allows('update', $this->record)) {
            $this->dropEarlierWordsOf($tab);
        }
    }

    /**
     * Publishing, scheduling or unpublishing changes the page's status, not this
     * person's unsaved edits, so the autosave stays. Saving and
     * publishing clear it themselves.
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
     * Asked when somebody types on after they sent the page for review: it may have been published or changed since. The
     * notice above the form then says so at once, and not only when they save.
     */
    public function lookForNewerSave(): void
    {
        $this->newerSaveBy = $this->otherEditorSinceOpen();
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

        if ($this->isFormRefused() || $this->isNewerSaveAskedAbout('save')) {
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

        // A save, a publish or a date can change which buttons there are.
        if ($this->arrangedFor instanceof PageSavingData && [$this->arrangedFor->main, $this->arrangedFor->menu] !== [$this->saving()->main, $this->saving()->menu]) {
            $this->cachedHeaderActions = [];
            $this->cacheInteractsWithHeaderActions();
        }
    }

    public function rendered(): void
    {
        $this->answersWhileDrawing = null;
        $this->savingWhileDrawing = null;
        $this->openWorkspaceWhileDrawing = null;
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

    /** The save buttons live in the header. */
    #[Override]
    public function getFormActionsContentComponent(): Component
    {
        return Group::make([]);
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
        if ($this->isTrashedRecord() || $this->isDraftNotShown() || $this->isSaveBlockedByContentLock() || $this->isSaveBlockedByNewerSave() || $this->isNewerSaveAskedAbout('saveAndPublish')) {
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
            ->title(__('capell-admin::page_saving.saved_live'))
            ->send();

        $this->publishedMessageId = $notification->getId();

        $this->dispatch('page-publish-state-changed', pageId: (int) $this->record->getKey());
        $this->dispatch('page-editor-saved', pageId: (int) $this->record->getKey(), recordClass: $this->record::class, publishedRevision: $this->publishedDraftRevision);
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

        if ($this->isFormRefused() || $this->isNewerSaveAskedAbout('saveVersion')) {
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
     * What was typed and not saved stays kept, so the reloaded editor offers it.
     * The confirmation is sent with the redirect, so it shows once it has reloaded.
     */
    #[On('page-version-restored')]
    public function reloadAfterVersionRestore(int $pageId, string $direction = RollbackDirection::Back->value): void
    {
        if ($pageId !== (int) $this->record->getKey()) {
            return;
        }

        Notification::make()
            ->success()
            ->title(__((RollbackDirection::tryFrom($direction) ?? RollbackDirection::Back)->doneKey()))
            ->send();

        $this->redirect(static::getResource()::getUrl('edit', ['record' => $this->record]));
    }

    /** Asked once, when words that were continued would replace what somebody else has saved since they were typed. */
    public function replaceNewerSaveAction(): Action
    {
        return Action::make('replaceNewerSave')
            ->modalHeading(fn (): string => __('capell-admin::page_saving.replace_newer_title', ['name' => $this->editorSinceContinued() ?? __('capell-admin::scratch_drafts.someone')]))
            ->modalDescription(fn (): string => __('capell-admin::page_saving.replace_newer_body', ['name' => $this->editorSinceContinued() ?? __('capell-admin::scratch_drafts.someone')]))
            ->modalIcon('heroicon-o-exclamation-triangle')
            ->modalIconColor('warning')
            ->modalSubmitActionLabel(__('capell-admin::page_saving.replace_newer'))
            ->requiresConfirmation()
            ->action(function (Action $action): void {
                $waiting = $this->waitingSave;
                $this->waitingSave = [];
                $this->replacesNewerSave = true;

                match ($waiting['save'] ?? null) {
                    'save' => $this->save(),
                    'saveAndPublish' => $this->saveAndPublish(),
                    'saveVersion' => $this->saveWithoutPublishing(notify: true),
                    'saveAsDraft' => $this->saveAsDraft(),
                    'saveAsDraftWithLocation' => $this->saveAsDraftWithLocation($waiting['data'] ?? []),
                    'schedule' => $this->scheduleAsOneVersion($waiting['data'] ?? []),
                    default => null,
                };

                // The live page can have a question of its own, and that one takes the place of this.
                if ($this->liveChanges !== []) {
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
            ->action(function (Action $action): void {
                $this->acceptedLiveChanges = array_keys($this->liveChanges);
                $this->liveChanges = [];

                match ($this->refusedSave) {
                    'saveAndPublish' => $this->saveAndPublish(),
                    'saveVersion' => $this->saveWithoutPublishing(notify: true),
                    default => $this->save(),
                };

                // Another part of the draft has changes to ask about too, so the question stays open.
                if ($this->liveChanges !== []) {
                    $action->halt();
                }
            });
    }

    /**
     * The whole form as a hash of what is in it. It is read as the browser gets it: a number field holds 1.0 when the form
     * opens and 1 when the browser has sent it back, and that is no change.
     *
     * @param  array<string, mixed>|null  $form
     */
    protected function readForm(?array $form): string
    {
        return hash('xxh128', json_encode(FormContent::of($form), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** The page editor keeps what is typed as a draft, and has its own way to choose between two versions. */
    protected function keepsNewerSaves(): bool
    {
        return false;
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

        $notification->title($this->hasVisibilityState(PublishVisibilityStateEnum::published)
            ? __('capell-admin::page_saving.saved_live')
            : $this->savedForLaterTitle($this->record->getAttribute('visible_from')));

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

        $this->discardEditorScratchDraft();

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
            $this->rememberStoredForm();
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

        foreach ($pipeline->pagePreviewActions() as $action) {
            $actions[] = $this->place($action, self::SLOT_PREVIEW);
        }

        foreach ($contributed as $action) {
            $actions[] = $this->place($this->prepareContributedAction($action), $this->contributedActionSlot($action, $contributed->all()));
        }

        $actions[] = $this->place($this->visualEditorAction(), self::SLOT_MENU_PAGE);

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

        foreach ([$this->sendForReviewAction(), $restore] as $action) {
            $actions[] = $this->place($action, self::SLOT_PRIMARY);
        }

        // What waits for its date is saved for that date, and publishing it now is the other way.
        $actions[] = $this->place($this->getPageSaveFormAction(), $this->saving()->keepsItsDate() ? self::SLOT_PUBLISH_MENU : self::SLOT_PRIMARY);

        // First behind the arrow: whoever works in an open workspace saves there more often than anywhere else.
        $actions[] = $this->place($this->saveToOpenWorkspaceAction(), self::SLOT_PUBLISH_MENU);
        $actions[] = $this->place($this->saveDraftAction(), $this->savesDraftFromMenu() ? self::SLOT_PUBLISH_MENU : self::SLOT_PRIMARY);

        // Once there is a date, Change on the line above the form opens it, and it is in no menu.
        $actions[] = $this->place(
            $this->schedulePageAction()->visible(fn (): bool => $this->saving()->offers(SaveMenuEnum::Schedule) || $this->saving()->line?->canChangeSchedule === true),
            $this->saving()->offers(SaveMenuEnum::Schedule) ? self::SLOT_PUBLISH_MENU : self::SLOT_UNLISTED,
        );
        $actions[] = $this->place($this->unpublishPageAction(), self::SLOT_PUBLISH_MENU);

        return $actions;
    }

    /**
     * The one header layout: a single button with its arrow, and nothing beside it. Of the primary buttons, the first
     * visible one in {@see PRIMARY_PRIORITY} order is that button. Everything else is in its menu: the other ways of
     * saving, then what can be done with the page, also by an extension, then the developer tools.
     *
     * @param  array<Action|ActionGroup>  $actions
     * @return list<Action|ActionGroup>
     */
    protected function arrangeHeaderActions(array $actions): array
    {
        $this->arrangedFor = $this->saving();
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

        // Preview is a badge beside the page's name: {@see previewBadge()}.
        $this->unlistedHeaderActions = array_values(array_filter(
            [...$slots[self::SLOT_PREVIEW] ?? [], ...$slots[self::SLOT_UNLISTED] ?? []],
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

        // One main button with its arrow joined to it. A package's other button waits behind the arrow.
        $mainName = $this->primaryHeaderActionName(array_values($saveSlot->all()));
        $mainButton = $saveSlot->filter(fn (Action $action): bool => $action->getName() === $mainName);
        $otherButtons = $saveSlot->reject(fn (Action $action): bool => $action->getName() === $mainName);

        $menu = array_values(array_filter([
            [...$slots[self::SLOT_PUBLISH_MENU] ?? [], ...$otherButtons->values()->all()],
            [...$slots[self::SLOT_MENU_PAGE] ?? [], ...$slots[self::SLOT_MENU_DANGER] ?? [], ...$slots[self::SLOT_MENU_CONTRIBUTED] ?? []],
            $slots[self::SLOT_MENU_DIAGNOSTICS] ?? [],
        ]));
        $menuLabel = (string) __('capell-admin::button.more');

        return [
            ...$mainButton->values()->all(),
            ActionGroup::make(array_map(static fn (array $group): ActionGroup => ActionGroup::make($group)->dropdown(false), $menu))
                ->label($menuLabel)
                ->tooltip($menuLabel)
                ->icon('heroicon-m-chevron-down')
                ->button()
                ->hiddenLabel()
                ->color('primary')
                ->dropdownPlacement('bottom-end')
                ->dropdownMaxHeight(ArrangeHeaderActions::MENU_MAX_HEIGHT)
                ->extraAttributes(['data-publish-menu' => true]),
        ];
    }

    /**
     * The main button, "Save" on a page visitors see and "Publish" on anything they do not see yet: a page that is not
     * live, or the draft of one that is. {@see ResolvePageSavingAction} says which. For what has a date it is "Publish now"
     * behind the arrow. A workspace copy has the workspace's own buttons.
     */
    protected function getPageSaveFormAction(): Action
    {
        return $this->withImpactConfirmation(Action::make('save'), confirmsPublish: true)
            ->label($this->publishLabel(...))
            ->icon(fn (): ?string => $this->saving()->keepsItsDate() ? 'heroicon-m-rocket-launch' : null)
            // Cmd/Ctrl+S never puts something live that was not live before.
            ->keyBindings(fn (): ?array => $this->saving()->shortcut() === SaveButtonEnum::Save ? ['mod+s'] : null)
            ->visible(fn (): bool => ($this->saving()->offers(SaveButtonEnum::Save) || $this->saving()->offers(SaveButtonEnum::Publish))
                && (! $this->isDraftRecord() || ! $this->isHeaderActionVisible('publish')))
            ->extraModalFooterActions(fn (Action $action): array => $this->asksForOpenWorkspace()
                ? [$action->makeModalSubmitAction('saveToOpenWorkspaceInstead', ['toOpenWorkspace' => true])
                    ->label($this->saveToOpenWorkspaceLabel())
                    ->color('gray')]
                : [])
            ->action(function (array $arguments): void {
                if (($arguments['toOpenWorkspace'] ?? false) === true) {
                    $this->saveToOpenWorkspace();

                    return;
                }

                if ($this->standing() !== PageStandingEnum::Live) {
                    $this->saveAndPublish();

                    return;
                }

                $this->save();
            });
    }

    /** "Save to Spring campaign", while this person has that workspace open and the page can wait in it. */
    protected function saveToOpenWorkspaceAction(): Action
    {
        return Action::make('saveToOpenWorkspace')
            ->label(fn (): string => $this->saveToOpenWorkspaceLabel())
            ->icon('heroicon-m-briefcase')
            ->visible(fn (): bool => $this->openWorkspace() !== null)
            ->action(fn () => $this->saveToOpenWorkspace());
    }

    /**
     * "Save draft", or "Save as draft" behind the arrow of Save. Where visitors see the page it goes into the draft that
     * everybody who may edit the page shares. Where they do not, it saves the page itself and leaves its dates alone.
     * It is the main button, and says "Save", while what it saves goes live on its date.
     * Changes that are held in a copy for review go there.
     */
    protected function saveDraftAction(): Action
    {
        return $this->withImpactConfirmation(Action::make('saveDraft'), unless: fn (): bool => $this->keepsDraftBesidePage())
            ->label($this->saveDraftLabel(...))
            ->icon(fn (): ?string => $this->savesDraftFromMenu() ? SaveMenuEnum::SaveDraft->getIcon() : null)
            ->keyBindings(fn (): ?array => $this->saving()->shortcut() === SaveButtonEnum::SaveDraft || $this->isWorkspaceRow() ? ['mod+s'] : null)
            ->visible(fn (): bool => $this->saving()->offers(SaveButtonEnum::SaveDraft)
                || $this->saving()->offers(SaveMenuEnum::SaveAsDraft)
                || ($this->isWorkspaceRow() && ! $this->isTrashedRecord() && $this->canSaveWorkspaceRow()))
            ->action(function (): void {
                if ($this->stagesEdits()) {
                    $this->stageEditsForReview(submit: false);

                    return;
                }

                $this->saveDraft(notify: true);
            });
    }

    /**
     * "Send for review", for somebody who may not publish a page on a site that works with approvals. It saves the draft,
     * then hands it to the extension that asks for approval. A package that holds the changes in a copy has its own button.
     */
    protected function sendForReviewAction(): Action
    {
        return $this->withImpactConfirmation(Action::make('sendForReview'), unless: fn (): bool => $this->keepsDraftBesidePage())
            ->label(SaveButtonEnum::SendForReview->getLabel())
            ->visible(fn (): bool => $this->saving()->main === SaveButtonEnum::SendForReview
                && app()->bound(PageApprovals::class)
                && ! $this->stagesEdits()
                && ! $this->isHeaderActionVisible('submitPageForReview'))
            ->action(function (): void {
                $sender = $this->currentUser();

                if ($sender instanceof Authenticatable && $this->saveDraft(notify: false)) {
                    resolve(PageApprovals::class)->sendForReview($this->record, $sender);
                    $this->letGoOfPage($sender);
                }
            });
    }

    /** One small window: when it goes live and, if it should, when it comes down. On a live page it is about the draft. */
    protected function schedulePageAction(): Action
    {
        $zone = fn (): string => ScheduleTime::zoneFor($this->record);
        $dates = fn (): array => [
            'goes_live' => ($this->standing() === PageStandingEnum::Live ? $this->pageDraft()?->goes_live_at : $this->record->getAttribute('visible_from'))?->toDateTimeString(),
            'comes_down' => $this->record->getAttribute('visible_until')?->toDateTimeString(),
        ];

        return Action::make('schedulePage')
            ->label(SaveMenuEnum::Schedule->getLabel())
            ->icon(SaveMenuEnum::Schedule->getIcon())
            ->visible(fn (): bool => $this->canChangePublication())
            ->modalWidth(Width::Medium)
            ->modalDescription(fn (): ?string => $this->standing() === PageStandingEnum::Live ? $this->beforeDraftIsScheduled() : $this->setupAdviceWarning())
            ->fillForm(fn (): array => array_map(
                static fn (?string $date): ?string => $date !== null && CarbonImmutable::parse($date)->isFuture() && ! PagePublishSentinel::isDraftValue(CarbonImmutable::parse($date)) ? $date : null,
                $dates(),
            ))
            ->schema([
                ScheduleDateTimePicker::make('goes_live')
                    ->label(__('capell-admin::page_saving.goes_live_on'))
                    ->zone($zone)
                    // A live page can get only a date to come down.
                    ->required(fn (): bool => $this->standing() !== PageStandingEnum::Live),
                ScheduleDateTimePicker::make('comes_down')
                    ->label(__('capell-admin::page_saving.comes_down_on'))
                    ->hint(__('capell-admin::page_saving.optional'))
                    ->zone($zone)
                    ->required(false),
            ])
            ->modalSubmitActionLabel(SaveMenuEnum::Schedule->getLabel())
            ->action(function (array $data, Action $action): void {
                if (! $this->scheduleAsOneVersion($data)) {
                    $action->halt();
                }
            });
    }

    /** Behind Cancel on the line above the form. */
    protected function cancelPageScheduleAction(): Action
    {
        return Action::make('cancelPageSchedule')
            ->label(__('capell-admin::page_saving.cancel'))
            ->visible(fn (): bool => $this->canChangePublication())
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::page_saving.cancel_schedule_title'))
            // The dates in full, with their time zone: the line above the form has them only in a tip for the mouse.
            ->modalDescription(fn (): HtmlString => new HtmlString(nl2br(e(trim($this->saving()->line?->hint . "\n" . __('capell-admin::page_saving.cancel_schedule_body'))))))
            ->modalSubmitActionLabel(__('capell-admin::page_saving.cancel_schedule'))
            ->action(fn (): bool => $this->changeDates(
                fn (Model&Publishable $record, User $actor) => CancelPageScheduleAction::run($record, $actor),
                (string) __('capell-admin::page_saving.schedule_cancelled'),
            ));
    }

    /** Behind Discard on the line above the form. */
    protected function discardPageDraftAction(): Action
    {
        return Action::make('discardPageDraft')
            ->label(__('capell-admin::page_saving.discard'))
            ->visible(fn (): bool => $this->saving()->line?->canDiscard === true)
            ->requiresConfirmation()
            ->color('danger')
            ->modalHeading(__('capell-admin::page_saving.discard_title'))
            ->modalDescription(fn (): string => $this->standing() === PageStandingEnum::Live
                ? (string) __('capell-admin::page_saving.discard_body')
                : (string) __('capell-admin::page_saving.discard_body_not_live'))
            ->modalSubmitActionLabel(__('capell-admin::page_saving.discard'))
            ->action(function (): void {
                if ($this->isSaveBlockedByContentLock() || ! $this->discardPageDraft()) {
                    return;
                }

                $this->discardEditorScratchDraft();
                Notification::make('page-draft-discarded')->success()->title(__('capell-admin::page_saving.discarded'))->send();

                // A text editor keeps its own copy of the words, so the form starts again.
                $this->redirect(static::getResource()::getUrl('edit', ['record' => $this->record]));
            });
    }

    /** Takes a live page off the site and makes it a draft again. Nothing in it is lost. */
    protected function unpublishPageAction(): Action
    {
        return Action::make('unpublishPage')
            ->label(SaveMenuEnum::Unpublish->getLabel())
            ->icon(SaveMenuEnum::Unpublish->getIcon())
            ->visible(fn (): bool => $this->saving()->offers(SaveMenuEnum::Unpublish))
            ->requiresConfirmation()
            ->color('danger')
            ->modalHeading(SaveMenuEnum::Unpublish->getLabel())
            ->modalDescription(__('capell-admin::page_saving.unpublish_body'))
            ->modalSubmitActionLabel(SaveMenuEnum::Unpublish->getLabel())
            ->action(fn (): bool => $this->changeDates(
                function (Model&Publishable $record, User $actor): void {
                    throw_unless(RevertRecordToDraftAction::run($record, $actor)->changed(), PageDraftNotPublishedException::class, (string) __('capell-admin::message.publication_change_refused'));
                    PageDraft::of($record, lock: true)?->fill(['goes_live_at' => null, 'scheduled_by' => null])->save();
                },
                (string) __('capell-admin::message.unpublished_notification'),
            ));
    }

    /** The way into the editor of its own that a package offers for this page, for who may open it there. */
    protected function visualEditorAction(): Action
    {
        $address = fn (): ?string => $this->record instanceof Page ? resolve(ResolvePageEditorProviderAction::class)->editorUrl($this->record) : null;

        return Action::make('visualEditor')
            ->label(__('capell-admin::button.visual_editor'))
            ->icon('heroicon-o-window')
            ->url($address)
            ->visible(fn (): bool => $address() !== null);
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
            // Focus the panel itself. Left alone it takes the first control in the list, and a
            // heading off to the right on a phone scrolls Restore out of sight.
            ->extraModalWindowAttributes(['autofocus' => true, 'tabindex' => '-1'])
            ->modalHeading(__('capell-admin::event-sourcing.version_history'))
            ->modalDescription(fn (): string => resolve(EventSourcedRestoreAccess::class)->allowsRestore($this->record)
                ? (string) __('capell-admin::event-sourcing.version_history_description')
                : (string) __('capell-admin::event-sourcing.version_history_read_only'))
            ->modalContent(function (): ViewContract {
                /** @var view-string $view */
                $view = 'capell-admin::filament.actions.version-history';

                return view($view, [
                    'record' => $this->record,
                    'pageClass' => static::class,
                    'showsActivity' => ActivityHistoryRelationManager::canViewForRecord($this->record, static::class),
                    'draftBy' => $this->saving()->line?->draftBy,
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

    /** Puts a stored form in this one, with its photos and files, and says whether the form could take it. */
    protected function showKeptForm(KeptPageForm $kept): bool
    {
        $this->useDraftImages($kept->payload[self::AUTOSAVE_IMAGES_KEY] ?? null, $kept->listsFilesOfEverybody());

        if (! $this->restoreRecoveredFormState($this->withUploadsBack($this->withLanguagesOfRecord($this->withoutAutosaveMeta($kept->payload)), $this->data, $kept->listsFilesOfEverybody()))) {
            return false;
        }

        $this->leaveOutDeletedFiles();

        return true;
    }

    private function rememberWhetherSaved(): bool
    {
        if ($this->wasSavedInThisRequest) {
            // The words are in the record now. Keeping them again would make a draft of what is saved.
            $this->wordsAreNotKept = false;
        }

        return $this->formWasSaved = $this->wasSavedInThisRequest;
    }

    private function publishLabel(): string
    {
        return $this->saving()->keepsItsDate()
            ? (string) __('capell-admin::publish_panel.publish_now')
            : ($this->saving()->main ?? SaveButtonEnum::Publish)->getLabel();
    }

    private function saveDraftLabel(): string
    {
        return match (true) {
            $this->saving()->keepsItsDate() => SaveButtonEnum::Save->getLabel(),
            $this->saving()->offers(SaveMenuEnum::SaveAsDraft) => SaveMenuEnum::SaveAsDraft->getLabel(),
            default => SaveButtonEnum::SaveDraft->getLabel(),
        };
    }

    /** What is said after a save that visitors do not see: when they will, if that is known. */
    private function savedForLaterTitle(mixed $goesLive): string
    {
        // A page without a date has one that is too far away to mean anything.
        return $goesLive instanceof CarbonInterface && $goesLive->isFuture() && ! PagePublishSentinel::isDraftValue($goesLive)
            ? (string) __('capell-admin::page_saving.dated_draft_saved', ['date' => SavingMoment::say($goesLive, ScheduleTime::zoneFor($this->record))])
            : (string) __('capell-admin::page_saving.draft_saved');
    }

    /** Keeps the form where visitors do not see it, and says whether it did. */
    private function saveDraft(bool $notify): bool
    {
        if (! $this->keepsDraftBesidePage()) {
            return $this->saveWithoutPublishing($notify);
        }

        $isSaved = $this->keepFormInPageDraft();

        if ($isSaved && $notify) {
            $goesLive = $this->pageDraft()?->goes_live_at;
            $notification = Notification::make()
                ->success()
                ->title($this->savedForLaterTitle($goesLive))
                ->send();
            $this->publishedMessageId = $notification->getId();
        }

        return $isSaved;
    }

    /** @param  array<string, mixed>  $data  the dates somebody chose */
    private function scheduleAsOneVersion(array $data): bool
    {
        $schedule = fn (): bool => $this->schedulePage($data['goes_live'] ?? null, $data['comes_down'] ?? null);

        if ($this->standing() === PageStandingEnum::Live) {
            return $schedule();
        }

        // Asked before the save starts, so that the answer still knows the dates.
        if ($this->canChangePublication() && ! $this->isFormRefused() && $this->isNewerSaveAskedAbout('schedule', $data)) {
            return false;
        }

        // It saves the page as well: the words and the dates are one version. The form's own look comes after this save
        // has started its transaction.
        $this->rememberStored();

        return $this->recordingOneVersion($schedule);
    }

    /** Saves the form, then sets the dates. When they are refused, nothing of it stands. */
    private function schedulePage(?string $goesLive, ?string $comesDown): bool
    {
        if (! $this->canChangePublication()) {
            return false;
        }

        $dates = array_map(static fn (?string $date): ?CarbonImmutable => blank($date) ? null : CarbonImmutable::parse($date), [$goesLive, $comesDown]);
        $isLive = $this->standing() === PageStandingEnum::Live;
        $wasSaved = true;

        // What is typed goes with the page, or with the draft of a live one. A date to come down needs neither.
        if (! $isLive) {
            $wasSaved = $this->saveWithoutPublishing(notify: false);
        } elseif ($dates[0] instanceof CarbonImmutable) {
            $wasSaved = $this->keepFormInPageDraft() && ! $this->hasUnseenParts();
        }

        return $wasSaved && $this->changeDates(
            fn (Model&Publishable $record, User $actor) => SchedulePageAction::run($record, $actor, $dates[0], $dates[1], $this->pageDraftRevision),
            (string) __('capell-admin::page_saving.scheduled'),
        );
    }

    /** What nobody can be asked when the date comes: which other pages change too, and whether anything runs at that time. */
    private function beforeDraftIsScheduled(): ?string
    {
        $pages = $this->pagesPublishedWithDraft();
        $heartbeat = resolve(SchedulerHeartbeat::class);
        $lastRun = $heartbeat->lastBeatAt();
        $sentences = array_filter([
            $pages === [] ? null : (string) __('capell-admin::page_drafts.other_pages', ['pages' => implode(', ', $pages)]),
            ! $lastRun instanceof CarbonImmutable || $heartbeat->isStale($lastRun) ? (string) __('capell-admin::page_saving.scheduler_stopped') : null,
        ]);

        return $sentences === [] ? null : implode(' ', $sentences);
    }

    /** @param  Closure(Model&Publishable, User): void  $change */
    private function changeDates(Closure $change, string $message): bool
    {
        $actor = Auth::user();
        $record = $this->record;

        if (! $actor instanceof User || ! $record instanceof Publishable || ! $this->canChangePublication() || $this->isSaveBlockedByContentLock()) {
            return false;
        }

        try {
            $record->getConnection()->transaction(static fn () => $change($record, $actor));
        } catch (PageDraftNotPublishedException $pageDraftNotPublishedException) {
            $record->refresh();
            Notification::make('page-publication-change-refused')->warning()->title($pageDraftNotPublishedException->getMessage())->persistent()->send();

            return false;
        } catch (PageDraftSavedMeanwhileException $pageDraftSavedMeanwhileException) {
            $record->refresh();
            $this->keepWords();
            $this->tellWhoChangedTheDraft($pageDraftSavedMeanwhileException->draft);

            return false;
        }

        $record->refresh();

        if ($this->usesPageDraft()) {
            $this->showPageDraftAfterDates();
        }

        Notification::make()->success()->title($message)->send();
        $this->dispatch('page-publish-state-changed', pageId: (int) $record->getKey());
        $this->dispatch('page-editor-saved', pageId: (int) $record->getKey(), recordClass: $record::class);
        $this->dispatch('refresh-alerts');

        return true;
    }

    /** Whether Save draft is in the menu of another button, and not the button itself. */
    private function savesDraftFromMenu(): bool
    {
        if ($this->saving()->offers(SaveMenuEnum::SaveDraft)) {
            return true;
        }

        return $this->saving()->offers(SaveMenuEnum::SaveAsDraft);
    }

    /** What this person can press, decided in one place for every editor of the page. */
    private function saving(): PageSavingData
    {
        if ($this->savingWhileDrawing instanceof PageSavingData) {
            return $this->savingWhileDrawing;
        }

        $record = $this->record;
        $saving = $record instanceof Publishable ? ResolvePageSavingAction::run($record, $this->currentUser()) : new PageSavingData(PageStandingEnum::Live);

        // Outside drawing, a save in this request can change the answer.
        return $this->answersWhileDrawing === null ? $saving : $this->savingWhileDrawing = $saving;
    }

    private function contextOfThisTab(): string
    {
        return self::AUTOSAVE_CONTEXT . ':' . hash('xxh128', (string) $this->getId());
    }

    /** Whether an installed package holds this person's changes in a copy, for somebody else to look at. */
    private function stagesEdits(): bool
    {
        return $this->editsNeedReview() && PageReviewGuard::canStage($this->record);
    }

    /**
     * The workspace this person has open and can keep this page in, as the installed extension says. Null without one,
     * and nobody reads a word about workspaces then.
     *
     * @return array{id: int, name: string}|null
     */
    private function openWorkspace(): ?array
    {
        if ($this->answersWhileDrawing !== null && $this->openWorkspaceWhileDrawing !== null) {
            return $this->openWorkspaceWhileDrawing[0];
        }

        $handler = $this->draftHandler();
        $open = $handler !== null && ! $this->isWorkspaceRow() && ! $this->isTrashedRecord() && is_callable([$handler, 'openWorkspaceFor'])
            ? $handler->openWorkspaceFor($this->record)
            : null;
        $open = is_array($open) && is_int($open['id'] ?? null) && is_string($open['name'] ?? null)
            ? ['id' => $open['id'], 'name' => $open['name']]
            : null;

        if ($this->answersWhileDrawing !== null) {
            $this->openWorkspaceWhileDrawing = [$open];
        }

        return $open;
    }

    /** Whether Save asks first: visitors would see the change at once, while this person has a workspace open for it. */
    private function asksForOpenWorkspace(): bool
    {
        return $this->saving()->main === SaveButtonEnum::Save && $this->openWorkspace() !== null;
    }

    private function saveToOpenWorkspaceLabel(): string
    {
        return (string) __('capell-admin::page_saving.save_to', ['name' => $this->openWorkspace()['name'] ?? '']);
    }

    /** It can have been closed or published since the button was drawn. Then nothing is saved, least of all for visitors. */
    private function saveToOpenWorkspace(): void
    {
        $open = $this->openWorkspace();

        if ($open === null) {
            Notification::make('workspace-not-open')
                ->warning()
                ->title(__('capell-admin::page_saving.workspace_not_open'))
                ->persistent()
                ->send();

            return;
        }

        $this->saveAsDraftWithLocation(['location' => 'other', 'workspace_id' => $open['id']]);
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

    private function lookForWordsLeft(): void
    {
        $words = $this->wordsOfOwnTabs()->latest('saved_at')->latest('id')->first();

        // Autosaves keep their time in UTC, whatever the site's own time zone is.
        $this->wordsLeftAt = $words instanceof EditorScratchDraft ? CarbonImmutable::parse((string) $words->getRawOriginal('saved_at'), 'UTC')->getTimestampMs() : null;
        $print = $words?->payload[self::AUTOSAVE_PRINT_KEY] ?? null;
        $this->wordsLeftPrint = is_string($print) ? $print : null;
        $this->wordsLeftTab = $words?->context;
    }

    /** @return Builder<EditorScratchDraft> what this person has kept of this page, in any tab */
    private function wordsOfOwnTabs(): Builder
    {
        return SiteAccess::current()->query(EditorScratchDraft::class)
            ->where('user_id', $this->currentUser()?->getAuthIdentifier())->where('site_id', $this->record->site_id)
            ->where('record_type', $this->record->getMorphClass())->where('record_id', $this->record->getKey())
            ->where('locale', app()->getLocale())
            ->where('context', 'like', self::AUTOSAVE_CONTEXT . '%')->where('expires_at', '>', now());
    }

    /** The browser's copy of a tab's last words was answered for, so the earlier ones the server has of that tab are not asked about too. */
    private function dropEarlierWordsOf(?string $tab): void
    {
        if ($tab === null || $tab === $this->scratchDraftContext) {
            return;
        }

        $this->withAutosavesLocked(fn () => $this->wordsOfOwnTabs()->where('context', $tab)->lockForUpdate()->get()->each->delete());
        $this->dispatch('page-scratch-draft-updated', pageId: (int) $this->record->getKey());
    }

    /** The browser's own copy names an upload that has gone since. The words kept here say where its file is. */
    private function knowFilesOfOwnWords(): void
    {
        $user = $this->currentUser();

        if (! $user instanceof Authenticatable) {
            return;
        }

        SiteAccess::current()->query(EditorScratchDraft::class)
            ->where('user_id', $user->getAuthIdentifier())->where('site_id', $this->record->site_id)
            ->where('record_type', $this->record->getMorphClass())->where('record_id', $this->record->getKey())
            ->where('context', 'like', 'page-editor%')->where('expires_at', '>', now())
            ->oldest('id')->get()
            ->each(function (EditorScratchDraft $draft): void {
                $this->useDraftImages($draft->payload[self::AUTOSAVE_IMAGES_KEY] ?? null);
                $this->knowDraftUploads($draft->payload[self::DRAFT_UPLOADS_KEY] ?? null);
            });
    }

    /**
     * Keeps what was typed. When a busy database refuses, StoppedSave tries again, and in the end tells the person:
     * the words are in the browser then, and the editor goes on trying to keep them.
     *
     * @param  bool  $onlyUnsaved  a form that equals what is stored is not kept beside it, and earlier words of this tab go
     */
    private function keepWords(bool $onlyUnsaved = false): void
    {
        if ($this->wereWordsRefused) {
            return;
        }

        try {
            // A staged copy's row is only found inside its workspace.
            $this->runInRecordContext(fn () => $onlyUnsaved && $this->isFormStored() ? $this->dropOutdatedWords() : $this->saveScratchDraft());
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

    /** Remembers the form as it is stored now, once that is certain: a save around it can still be undone. */
    private function rememberStoredForm(): void
    {
        $hash = $this->hashOfContent();

        DB::afterCommit(function () use ($hash): void {
            $this->storedFormHash = $hash;
        });
    }

    /**
     * Whether the page, or its draft, holds exactly what is in the form. Once it was saved elsewhere it no longer does,
     * and a form that was refused is kept, also when nothing in it was changed here.
     */
    private function isFormStored(): bool
    {
        return $this->storedFormHash !== null
            && $this->refusedByCopy === null
            && ! $this->replacesColleaguesWords
            && $this->storedFormHash === $this->hashOfContent()
            && $this->savesSinceOpen() === []
            && (! $this->usesPageDraft() || PageDraft::of($this->record)?->revision === $this->pageDraftRevision);
    }

    /** This tab's earlier words were taken back or saved since, so they are not offered to anybody who comes back. */
    private function dropOutdatedWords(): void
    {
        if ($this->ownWords() instanceof EditorScratchDraft) {
            $this->discardEditorScratchDraft();
        }

        $this->autosavedAt = null;
        $this->keptFormHash = null;
        $this->notSavedBecauseOf = null;
        $this->isTooLargeToKeep = false;
    }

    /** Read again only when the form has changed since: PHP sees at once that two copies of an array are the same one. */
    private function hashOfContent(): string
    {
        if ($this->hashedForm === null || $this->hashedForm[0] !== $this->data) {
            $this->hashedForm = [$this->data, $this->readForm($this->data)];
        }

        return $this->hashedForm[1];
    }

    /** Remembers where the form is kept once that is certain: a save around it can still be undone. */
    private function rememberWhereWordsAre(): void
    {
        $kept = [
            'autosavedAt' => $this->autosavedAt,
            'pageDraftRevision' => $this->pageDraftRevision,
            'pageDraftFormHash' => $this->pageDraftFormHash,
            'replacesColleaguesWords' => $this->replacesColleaguesWords,
            // They belong to the draft named above.
            'otherPartsSeen' => $this->otherPartsSeen,
            'unseenParts' => $this->unseenParts,
            'unseenPartsBy' => $this->unseenPartsBy,
            'keptFormHash' => $this->hashOfContent(),
        ];

        DB::afterCommit(function () use ($kept): void {
            $this->keptBesideSave = $kept;
            $this->keptFormHash = $kept['keptFormHash'];
        });
    }

    /** Keeps what is typed in this tab for this person alone, in case they leave without saving. */
    private function saveScratchDraft(): void
    {
        if (! is_array($this->data) || $this->isTrashedRecord()) {
            return;
        }

        $payload = [...$this->formToKeep(), ...($this->printOfWords === null ? [] : [self::AUTOSAVE_PRINT_KEY => $this->printOfWords])];

        $result = $this->withAutosavesLocked(fn (): PageEditorScratchDraftResultData => SavePageEditorScratchDraftAction::run(new PageEditorScratchDraftInputData(
            page: $this->record,
            user: $this->currentUser(),
            locale: app()->getLocale(),
            payload: $payload,
            context: $this->scratchDraftContext,
            // No other tab writes here, so what is stored are earlier words of this one.
            expectedRevision: $this->ownWords(locked: true)?->revision,
        )));

        if ($result->status === PageEditorScratchDraftStatus::Locked) {
            $this->notSavedBecauseOf = ResolveContentLockHolderNameAction::run($this->conflictingContentLock()->owner());

            return;
        }

        $this->isTooLargeToKeep = $result->status === PageEditorScratchDraftStatus::TooLarge;

        if (! $result->wasSaved()) {
            return;
        }

        $this->notSavedBecauseOf = null;
        $this->autosavedAt = now()->toIso8601String();
        $this->rememberWhereWordsAre();
        $this->dispatch('page-scratch-draft-updated', pageId: (int) $this->record->getKey());
    }

    /** @return array<string, mixed> the form as it is stored, with the photos and files that were added to it */
    private function formToKeep(): array
    {
        // The browser holds the form, so a list of files that is in it already is not one this server made.
        $form = SecretFields::leftOut(Arr::except($this->withoutAutosaveMeta($this->data ?? []), [self::DRAFT_UPLOADS_KEY]), $this->getSchema('form'));

        return [
            ...$this->withKeptUploads($this->withKeptImages($form)),
            ...($this->draftImages !== [] ? [self::AUTOSAVE_IMAGES_KEY => $this->draftImages] : []),
            ...$this->autosaveBase(),
            // Left again, they still say who has saved the page since they were typed.
            ...$this->continuedFrom,
        ];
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
            $this->runInRecordContext(fn () => $this->saveScratchDraft());

            Notification::make('page-changes-need-review')
                ->warning()
                ->title(__('capell-admin::message.page_changes_need_review'))
                ->body(__('capell-admin::message.page_changes_need_review_body'))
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

        if ($handler === null || ! is_callable([$handler, 'stageForReview']) || ! PageReviewGuard::canStage($this->record) || $this->isSaveBlockedByContentLock() || $this->isSaveBlockedByNewerSave() || $this->isNewerSaveAskedAbout('saveAsDraft')) {
            return false;
        }

        $staged = $this->stagedByPackage(fn (): bool => (bool) $handler->stageForReview($this, $submit));

        // Staging saves the copy, not the page, so the page's addresses did not change.
        $this->urlChanges = [];
        $this->descendantUrlChanges = [];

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

    /** @param  bool  $reviews  false for a save that leaves the page as visitors see it */
    private function isFormRefused(bool $reviews = true): bool
    {
        // A page in the bin is for reading: it is restored first, and no button offers a save.
        if ($this->isTrashedRecord()) {
            return true;
        }

        $isRefused = $this->isDraftNotShown() || $this->isSaveBlockedByContentLock() || $this->isSaveBlockedByNewerSave() || ($reviews && $this->isSaveRefusedForReview());

        if ($isRefused && $this->isStandInRecord()) {
            $this->refusedByCopy = RecordSaves::workspaceOf($this->record);
        }

        return $isRefused;
    }

    /** Saving would put this form in the place of a draft that nobody has seen here. */
    private function isDraftNotShown(): bool
    {
        if ($this->cannotShowDraft) {
            Notification::make('page-draft-not-shown')->warning()->title(__('capell-admin::page_saving.draft_not_shown'))->persistent()->send();
        }

        return $this->cannotShowDraft;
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
     * and the reloaded editor offers to restore it.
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

    /**
     * Whether this save waits for an answer first: the form holds words that were continued, and somebody else has saved
     * the page since they were typed. The line that offered them said so, but that can be long ago.
     *
     * @param  array<string, mixed>  $data
     */
    private function isNewerSaveAskedAbout(string $save, array $data = []): bool
    {
        if ($this->replacesNewerSave || $this->editorSinceContinued() === null) {
            return false;
        }

        $this->runInRecordContext(fn () => $this->saveScratchDraft());
        $this->waitingSave = ['save' => $save, 'data' => $data];
        $this->dispatch('close-notification', id: 'editor-scratch-draft-older');
        // In place of the button that was pressed: beneath it the question would not be found, and nobody would be asked.
        $this->mountedActions === [] ? $this->mountAction('replaceNewerSave') : $this->replaceMountedAction('replaceNewerSave');

        return true;
    }

    /** The name of somebody else who saved the page after the words that were continued here were typed. */
    private function editorSinceContinued(): ?string
    {
        // A package has put its copy in the page's place, to hold this form: that was asked before it did.
        if ($this->continuedFrom === [] || $this->isStandInRecord() || $this->stillHolds($this->continuedFrom[self::AUTOSAVE_SAVED_STATE_KEY] ?? null)) {
            return null;
        }

        $version = $this->continuedFrom[self::AUTOSAVE_PAGE_VERSION_KEY] ?? null;
        $savedAt = $this->continuedFrom[self::AUTOSAVE_RECORD_SAVED_AT_KEY] ?? null;

        return is_int($version) && ($version > 0 || is_int($savedAt))
            ? $this->runInRecordContext(fn (): ?string => $this->otherEditorAmong($this->savesSince($version, is_int($savedAt) ? $savedAt : 0)))
            : null;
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
        return $this->otherEditorAmong($this->runInRecordContext(fn (): array => $this->savesSinceOpen()));
    }

    /** @param  list<array{editor: int|string|null, at: DateTimeInterface}>  $saves */
    private function otherEditorAmong(array $saves): ?string
    {
        foreach ($saves as ['editor' => $editor]) {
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

        // Saved again, or deleted and restored, with the words it had: nothing of the page is newer than the draft.
        if ($this->stillHolds($payload[self::AUTOSAVE_SAVED_STATE_KEY] ?? null)) {
            return [];
        }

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
        // A package made this copy a moment ago, to hold this form. Its time says nothing about the record itself.
        if ($this->isStandInRecord() && RecordSaves::version($this->record) === 0) {
            return [];
        }

        return RecordSaves::since($this->record, $version, $savedAt, array_values(array_filter([$this->workspaceOpen, $refusedByCopy], is_int(...))));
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
            return $action;
        }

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

        return $this->askingOnceWhileDrawing($action);
    }

    /**
     * A button stands in groups within groups, and each of them asks every button whether it is shown, dozens of
     * times for one page. What a package's button answers is kept while the editor is drawn, as for Core's own.
     */
    private function askingOnceWhileDrawing(Action $action): Action
    {
        $asked = clone $action;
        $question = 'button ' . spl_object_id($action);

        return $action
            ->hidden(false)
            ->visible(fn (Action $action): bool => $this->answerWhileDrawing(
                $question,
                fn (): bool => ! $asked->livewire($this)->record($action->getRecord())->arguments($action->getArguments())->isHiddenInGroup(),
            ));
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
            // edits elsewhere (a workspace) offers that among the page's other actions.
            'saveAsDraft' => self::SLOT_MENU_CONTRIBUTED,
            'publish' => self::SLOT_PRIMARY,
            // An approver's other answer to Publish: the first line behind the arrow.
            'sendBack' => self::SLOT_PUBLISH_MENU,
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
            if (isset($byName[$name]) && $byName[$name]->isVisible()) {
                return $name;
            }
        }

        return null;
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
     * unpublished, has reached its end date, or waits for its date.
     */
    private function needsPublishing(): bool
    {
        return $this->hasVisibilityState(PublishVisibilityStateEnum::draft, PublishVisibilityStateEnum::expired, PublishVisibilityStateEnum::scheduled);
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
     * @param  (Closure(): bool)|null  $unless  when the save changes nothing that visitors see
     * @return TAction
     */
    private function withImpactConfirmation(Action $action, bool $confirmsPublish = false, ?Closure $unless = null): Action
    {
        $action
            ->modalHidden(fn (): bool => ($unless instanceof Closure && $unless()) || ((! $confirmsPublish || ! $this->asksForOpenWorkspace()) && ! $this->saveAffectsOtherContent() && $this->pagesPublishedWithDraft() === [] && (! $confirmsPublish || ! $this->needsPublishing())))
            ->modalHeading(fn (): string => match (true) {
                $this->saveAffectsOtherContent() || $this->pagesPublishedWithDraft() !== [] => (string) __('capell-admin::impact.heading'),
                $confirmsPublish && $this->asksForOpenWorkspace() => (string) __('capell-admin::page_saving.save_live_title'),
                default => (string) __('capell-admin::impact.publish_heading'),
            })
            ->modalDescription(function () use ($confirmsPublish): string {
                $pages = $this->pagesPublishedWithDraft();

                if ($confirmsPublish && $this->asksForOpenWorkspace()) {
                    // One window for all there is to know, so nobody is asked twice.
                    return implode(' ', array_filter([
                        $this->saveAffectsOtherContent() ? (string) __('capell-admin::impact.description') : null,
                        (string) __('capell-admin::page_saving.save_to_instead', ['name' => $this->openWorkspace()['name'] ?? '']),
                    ]));
                }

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
            ->modalSubmitActionLabel(fn (): string => match (true) {
                $this->saveAffectsOtherContent() => (string) __('capell-admin::impact.confirm'),
                $confirmsPublish => $this->publishLabel(),
                default => $this->saving()->mainLabel() ?? SaveButtonEnum::Publish->getLabel(),
            });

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

    /** Above the form: who else is editing the page, and the one line about what is waiting. */
    private function editingNoticeComponent(): Component
    {
        return Group::make([
            $this->contentLockHeartbeatComponent(),
            View::make('capell-admin::components.page-saving-line')
                ->viewData(fn (): array => ['line' => $this->saving()->line])
                ->visible(fn (): bool => $this->saving()->line instanceof PageSavingLineData),
        ])->gap(false);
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
                    'localDraftSession' => self::AUTOSAVE_CONTEXT,
                    'offersOwnCopy' => true,
                    'keptOnServerAt' => $this->wordsLeftAt,
                    'keptOnServerPrint' => $this->wordsLeftPrint,
                    'keptOnServerTab' => $this->wordsLeftTab,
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
                    'localDraftRestoreConfirm' => (string) __('capell-admin::page_saving.restore_body'),
                    'localDraftRestoreAlwaysAsks' => false,
                    'localDraftAvailableMessage' => (string) __('capell-admin::scratch_drafts.local_available'),
                    'localDraftRestoreLabel' => (string) __('capell-admin::page_saving.restore'),
                    'localDraftDiscardLabel' => (string) __('capell-admin::page_saving.discard'),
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

    /** Whoever looks at it next can publish it while this tab is still open. Typing here again takes the page back. */
    private function letGoOfPage(Authenticatable $sender): void
    {
        ReleaseContentLockAction::run($this->record, $sender);
        $this->dispatch('content-lock-let-go', pageId: (int) $this->record->getKey());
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
            ->visible(fn (): bool => $this->conflictingContentLock()->isBlocked())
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
        $this->rememberStoredForm();
        $this->dispatch('page-editor-saved', pageId: (int) $this->record->getKey(), recordClass: $this->record::class, publishedRevision: $this->publishedDraftRevision);
        $this->dispatch('page-editor-save-acknowledged', pageId: (int) $this->record->getKey(), data: is_array($this->data) ? $this->data : null);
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
            KeptPageForm::MADE_HERE_KEY => $this->getId(),
            ...($this->refusedByCopy !== null ? [self::AUTOSAVE_REFUSED_COPY_KEY => $this->refusedByCopy] : []),
            self::AUTOSAVE_PAGE_DRAFT_KEY => $this->pageDraftRevision,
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

        return (int) $versions->first(fn (object $version): bool => ! $this->isCurrentUser(RecordSaves::editorOf($version->meta_data)))?->aggregate_version;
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
            $payload[self::AUTOSAVE_PRINT_KEY],
            $payload[self::AUTOSAVE_REFUSED_KEY],
            $payload[self::AUTOSAVE_REFUSED_COPY_KEY],
            $payload[self::AUTOSAVE_RESTORED_KEY],
            $payload[self::AUTOSAVE_PAGE_DRAFT_KEY],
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

        if ($this->ownWords() instanceof EditorScratchDraft) {
            $this->saveScratchDraft();
        }

        $this->catchUpPageDraft();
    }

    /** Whether these words were typed on another draft of the page than the one it has now. */
    private function beganOnAnotherDraft(KeptPageForm $kept): bool
    {
        return array_key_exists(self::AUTOSAVE_PAGE_DRAFT_KEY, $kept->payload)
            && $this->usesPageDraft()
            && $kept->payload[self::AUTOSAVE_PAGE_DRAFT_KEY] !== PageDraft::of($this->record)?->revision;
    }

    /**
     * The languages and photos the page has now and words that were typed earlier have not. The next save
     * takes them off the page, so whoever restores those words is told.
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

    private function ownWords(bool $locked = false): ?EditorScratchDraft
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
            ->where('context', $this->scratchDraftContext)
            ->where('expires_at', '>', now())
            ->when($locked, fn (Builder $query) => $query->lockForUpdate())
            ->first();

        return $draft instanceof EditorScratchDraft ? $draft : null;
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

    /** What was typed in this tab is saved or dropped now, so it is not offered again. */
    private function discardEditorScratchDraft(): void
    {
        // A page sent for review keeps its draft, and what is saved in the copy from then on still counts for it.
        if (! $this->isStandInRecord()) {
            $this->refusedByCopy = null;
        }

        $result = $this->withAutosavesLocked(fn (): PageEditorScratchDraftResultData => DiscardPageEditorScratchDraftAction::run(
            page: $this->record,
            user: $this->currentUser(),
            locale: app()->getLocale(),
            context: $this->scratchDraftContext,
            expectedRevision: $this->ownWords(locked: true)?->revision,
        ));

        if (! $result->hasUser()) {
            return;
        }

        $this->autosavedAt = null;
        $this->notSavedBecauseOf = null;
        $this->isTooLargeToKeep = false;
        // The save around it can still be undone, and then the words are kept as before.
        DB::afterCommit(function (): void {
            if ($this->continuedFrom !== []) {
                // It says what the next save will replace, and that save is done.
                $this->dispatch('close-notification', id: 'editor-scratch-draft-older');
            }

            $this->continuedFrom = [];
            $this->replacesNewerSave = false;
            $this->keptFormHash = null;
        });

        $this->dispatch('page-scratch-draft-updated', pageId: (int) $this->record->getKey());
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
