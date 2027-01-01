<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Pages\Pages;

use Capell\Admin\Actions\BuildDefaultTranslationsAction;
use Capell\Admin\Actions\Pages\ResolvePageCreationSiteAction;
use Capell\Admin\Actions\Pages\SavePageAuthoringAction;
use Capell\Admin\Actions\Pages\ValidatePageAuthoringAction;
use Capell\Admin\Data\Configurators\ConfiguratorContextData;
use Capell\Admin\Data\Pages\PageAuthoringInputData;
use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\SaveButtonEnum;
use Capell\Admin\Enums\SaveMenuEnum;
use Capell\Admin\Filament\Components\Forms\Page\TranslationsRepeater;
use Capell\Admin\Filament\Concerns\HoldsSavesDuringUploads;
use Capell\Admin\Filament\Concerns\KeepsImagesInDrafts;
use Capell\Admin\Filament\Concerns\KeepsUploadsInDrafts;
use Capell\Admin\Filament\Concerns\RestoresRecoveredFormState;
use Capell\Admin\Filament\Concerns\SavesAllOrNothing;
use Capell\Admin\Filament\Contracts\HasPageResource;
use Capell\Admin\Filament\Resources\Languages\LanguageResource;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Pages\NewPageReview;
use Capell\Admin\Support\Pages\PageCreationRecovery;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Admin\Support\Pages\PageTypeAccess;
use Capell\Admin\Support\Publishing\SavingMoment;
use Capell\Admin\Support\Publishing\ScheduleTime;
use Capell\Admin\Support\TypedWork\SecretFields;
use Capell\Core\Actions\EditorScratchDrafts\SaveEditorScratchDraftAction;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Override;

/**
 * @property Page $record
 * @property-read ?EditorScratchDraft $creationRecovery
 */
class CreatePage extends CreateRecord implements HasPageResource
{
    use HoldsSavesDuringUploads;
    use KeepsImagesInDrafts;
    use KeepsUploadsInDrafts;
    use RestoresRecoveredFormState;
    use SavesAllOrNothing;

    #[Url]
    public ?string $type = null;

    #[Locked]
    public string $creationRecoveryContext = '';

    #[Locked]
    public ?string $creationRecoveryRevision = null;

    #[Locked]
    public ?int $creationRecoverySite = null;

    #[Locked]
    public bool $creationRecoveryConflict = false;

    /** The time at which this form was last kept for this person alone. */
    #[Locked]
    public ?string $creationKeptAt = null;

    /** Why this form was not kept, as a sentence. */
    #[Locked]
    public ?string $creationNotKept = null;

    /** A host's panel need not ask before somebody leaves with unsaved words; the page editor always does. */
    protected ?bool $hasUnsavedDataChangesAlert = true;

    protected static bool $canCreateAnother = false;

    protected bool $createdAsDraft = false;

    /** Whether the buttons were arranged for somebody whose new page goes to review first. */
    private bool $arrangedForReview = false;

    /** @return class-string<PageResource> */
    #[Override]
    public static function getResource(): string
    {
        /** @var class-string<PageResource> $resource */
        $resource = AdminSurfaceLookup::resource(ResourceEnum::Page);

        return $resource;
    }

    public function createAsDraft(): void
    {
        $this->createdAsDraft = true;

        try {
            $this->create(another: false);
        } finally {
            $this->createdAsDraft = false;
        }
    }

    #[Override]
    public function mount(?Page $record = null): void
    {
        $this->creationRecoveryContext = 'page-create:' . Str::uuid();
        parent::mount();

        if (Language::query()->count() === 0) {
            $this->redirect(LanguageResource::getUrl());

            return;
        }

        if (! Site::query()->exists()) {
            $this->redirect(SiteResource::getUrl('create'));
        }
    }

    #[Override]
    public function hydrate(): void
    {
        parent::hydrate();

        if ($this->creationRecoveryContext === '') {
            $this->creationRecoveryContext = 'page-create:' . Str::uuid();
        }
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('capell-admin::livewire.page-creation-recovery'),
            $this->getFormContentComponent(),
        ]);
    }

    public function updatedData(mixed $value = null, ?string $key = null): void
    {
        $site = $this->recoverySiteId();
        if ($site === null || ! is_array($this->data)) {
            Notification::make('creation-recovery-site-required')->warning()->title(__('capell-admin::scratch_drafts.creation_site_required'))->send();

            return;
        }

        if ($this->creationRecoverySite !== $site) {
            $this->creationRecoveryContext = 'page-create:' . Str::uuid();
            $this->creationRecoveryRevision = null;
            $this->creationRecoveryConflict = false;
            $this->creationRecoverySite = $site;
        }

        $data = $this->withKeptUploads($this->withKeptImages(SecretFields::leftOut($this->data, $this->getSchema('form'))));
        $recovery = $this->creationRecoveries();

        if (SaveEditorScratchDraftAction::isTooLarge($data)) {
            $this->creationNotKept = (string) __('capell-admin::page_saving.not_kept_too_large');

            return;
        }

        $revision = $recovery->save(
            $this->recoveryUser(),
            $site,
            app()->getLocale(),
            $this->creationRecoveryContext,
            $this->creationRecoveryRevision,
            $data,
        );
        if ($revision === null) {
            $newContext = 'page-create:' . Str::uuid();
            $revision = $recovery->save(
                $this->recoveryUser(),
                $site,
                app()->getLocale(),
                $newContext,
                null,
                $data,
            );
            if ($revision !== null) {
                $this->creationRecoveryContext = $newContext;
                $this->creationRecoveryConflict = true;
                Notification::make('creation-recovery-conflict')->warning()->title(__('capell-admin::scratch_drafts.conflict_preserved'))->send();
            } else {
                Notification::make('creation-recovery-unavailable')->warning()->title(__('capell-admin::scratch_drafts.conflict'))->send();
            }
        }

        if ($revision !== null) {
            $this->creationRecoveryRevision = $revision;
            $this->creationKeptAt = SavingMoment::brief(CarbonImmutable::now(), $this->creationZone());
        }

        $this->creationNotKept = $revision === null ? (string) __('capell-admin::page_saving.not_kept') : null;

        unset($this->creationRecovery);
    }

    #[Computed]
    public function creationRecovery(): ?EditorScratchDraft
    {
        $site = $this->recoverySiteId();

        return $site === null ? null : $this->creationRecoveries()->find($this->recoveryUser(), $site, app()->getLocale(), $this->creationRecoveryContext);
    }

    public function restoreCreationRecovery(int $id, ?string $revision, string $hash): void
    {
        $draft = $this->creationRecovery;
        $revision = $revision === '' ? null : $revision;
        if (! $draft instanceof EditorScratchDraft || $draft->id !== $id || $draft->revision !== $revision || $draft->content_hash !== $hash) {
            unset($this->creationRecovery);
            Notification::make('creation-recovery-changed')->warning()->title(__('capell-admin::scratch_drafts.recovery_changed'))->send();

            return;
        }

        if ($draft->context === $this->creationRecoveryContext) {
            $this->creationRecoveryRevision = $draft->revision;
            $this->creationRecoveryConflict = false;
        }

        $site = $draft->site_id;
        $this->useDraftImages($draft->payload['_capell_draft_images'] ?? null);

        if (! $this->restoreRecoveredFormState($this->withUploadsBack($draft->payload, $this->data))) {
            return;
        }

        // From here on it is what is typed in this tab, so it is not offered again and goes when the page is saved.
        if ($draft->context !== $this->creationRecoveryContext) {
            $this->creationRecoveries()->discardSession($this->recoveryUser(), $site, app()->getLocale(), $this->creationRecoveryContext, $this->creationRecoveryRevision);
            $this->creationRecoveryContext = $draft->context;
            $this->creationRecoveryRevision = $draft->revision;
            $this->creationRecoverySite = $site;
            $this->creationRecoveryConflict = false;
        }

        unset($this->creationRecovery);
    }

    /** The time zone of the site the page is for. */
    public function creationZone(): string
    {
        return ScheduleTime::zoneFor(new Page(['site_id' => $this->recoverySiteId()]));
    }

    public function discardCreationRecovery(int $id, ?string $revision, string $hash): void
    {
        $site = $this->recoverySiteId();
        $discarded = $site !== null && $this->creationRecoveries()->discard($this->recoveryUser(), $site, app()->getLocale(), $id, $revision === '' ? null : $revision, $hash);
        unset($this->creationRecovery);
        if (! $discarded) {
            Notification::make('creation-recovery-changed')->warning()->title(__('capell-admin::scratch_drafts.recovery_changed'))->send();
        }
    }

    #[Override]
    public function form(Schema $schema): Schema
    {
        $resource = static::getResource();

        return $resource::configuredForm($schema, ConfiguratorContextData::forCreate(
            ConfiguratorTypeEnum::Page,
            $this->type,
            $resource::getResourceName(),
        ));
    }

    /** The same one button at the top right as on the page's edit screen, which a phone keeps at the bottom. */
    #[Override]
    public function getPageClasses(): array
    {
        return [...parent::getPageClasses(), 'capell-record-editor', 'capell-page-editor'];
    }

    public function rendering(): void
    {
        // The site or page type chosen in this request can decide who may publish, and then the main button changes.
        if ($this->arrangedForReview !== $this->newPageNeedsReview()) {
            $this->cachedHeaderActions = [];
            $this->cacheInteractsWithHeaderActions();
        }
    }

    /**
     * Saving is in the header, whichever position the admin settings choose for other forms.
     *
     * @return array<Action | ActionGroup>
     */
    #[Override]
    protected function getFormActions(): array
    {
        return [];
    }

    /**
     * One main button, and the rest behind the arrow joined to it.
     *
     * @return array<Action | ActionGroup>
     */
    #[Override]
    protected function getHeaderActions(): array
    {
        $this->arrangedForReview = $this->newPageNeedsReview();
        $menuLabel = (string) __('capell-admin::button.more');
        $ways = $this->arrangedForReview ? [] : [$this->getCreateAsDraftFormAction()];

        return $this->holdSavesDuringUploads([
            $this->arrangedForReview ? $this->getCreateAsDraftFormAction() : $this->getCreateFormAction(),
            ActionGroup::make(array_map(
                static fn (array $group): ActionGroup => ActionGroup::make($group)->dropdown(false),
                array_values(array_filter([$ways, [$this->getCancelFormAction()]])),
            ))
                ->label($menuLabel)
                ->tooltip($menuLabel)
                ->icon('heroicon-m-chevron-down')
                ->button()
                ->hiddenLabel()
                ->color('primary')
                ->dropdownPlacement('bottom-end')
                ->extraAttributes(['data-publish-menu' => true]),
        ]);
    }

    protected function getCreateAsDraftFormAction(): Action
    {
        return Action::make('createAsDraft')
            ->label(SaveButtonEnum::SaveDraft->getLabel())
            ->icon($this->arrangedForReview ? null : SaveMenuEnum::SaveDraft->getIcon())
            ->color($this->arrangedForReview ? 'primary' : 'gray')
            // Cmd/Ctrl+S never puts a page live.
            ->keyBindings(['mod+s'])
            ->action(fn () => $this->createAsDraft());
    }

    #[Override]
    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()
            ->label(SaveButtonEnum::Publish->getLabel())
            ->keyBindings(null)
            ->hidden(fn (): bool => $this->newPageNeedsReview())
            // It stands outside the form, so it calls the save itself.
            ->submit(null)
            ->action(function (): void {
                $this->create();
            });
    }

    /**
     * Whether this person's new page must go to review before visitors see it, so it can
     * only be saved as a draft. See {@see NewPageReview}.
     */
    protected function newPageNeedsReview(): bool
    {
        return NewPageReview::required(
            auth()->user(),
            is_array($this->data) ? $this->data : [],
            static::getResource()::getModel(),
        );
    }

    /** The page form, or the editor this person chose for every page. */
    #[Override]
    protected function getRedirectUrl(): string
    {
        $page = $this->getRecord();
        $url = $page instanceof Page && static::getResource()::canEdit($page)
            ? GetEditPageResourceUrlAction::run($page)
            : null;

        return $url ?? parent::getRedirectUrl();
    }

    #[Override]
    protected function getCreatedNotificationTitle(): ?string
    {
        if ($this->createdAsDraft) {
            return __('capell-admin::page_saving.draft_saved');
        }

        return parent::getCreatedNotificationTitle();
    }

    protected function beforeFill(): void
    {
        $this->data['site_id'] ??= ResolvePageCreationSiteAction::run()?->id;

        $siteId = $this->data['site_id'];
        $translations = $this->data['translations'] ?? null;

        if (
            ($translations === null || $translations === [])
            && $siteId !== null && $siteId !== ''
        ) {
            $this->data['translations'] = BuildDefaultTranslationsAction::run($siteId);
        }
    }

    // Ideally wanted to do this beforeSave but the record instance is updated before then.
    protected function beforeValidate(): void
    {
        if (! $this->hasEveryUpload()) {
            $this->halt();
        }
    }

    protected function afterValidate(): void
    {
        $data = $this->authoringData();

        ValidatePageAuthoringAction::run(
            formData: $data,
            operation: $this->createdAsDraft ? 'create-draft' : 'create',
        );

        $parentId = $data['parent_id'] ?? null;
        $translations = $data['translations'] ?? null;

        // Check all description languages exist in parent
        if (
            $parentId !== null && $parentId !== ''
            && is_array($translations) && $translations !== []
        ) {
            /** @var class-string<Page> $model */
            $model = Page::class;

            /** @var ?Page $parent */
            $parent = SiteAccess::current()->query($model)->with(['blueprint', 'translations'])->firstWhere(
                'id',
                $parentId,
            );

            if ($parent === null) {
                return;
            }

            $langIds = $parent->translations->pluck('language_id')->toArray();

            foreach ($translations as $translation) {
                if (! isset($translation['language_id'])) {
                    continue;
                }

                if (in_array($translation['language_id'], $langIds, true)) {
                    continue;
                }

                /** @var class-string<Language> $model */
                $model = Language::class;

                $language = $model::query()->find($translation['language_id']);

                if (! $language instanceof Language) {
                    continue;
                }

                $canEditParent = Gate::allows('update', $parent);
                Notification::make('page_language_parent')
                    ->warning()
                    ->title(__('capell-admin::message.page_language_parent', ['name' => e($language->name)]))
                    ->body($canEditParent ? __('capell-admin::parent_languages.handoff') : __('capell-admin::parent_languages.ask_editor'))
                    ->actions($canEditParent ? [
                        Action::make('edit')
                            ->button()
                            ->label(__('capell-admin::generic.edit') . ' ' . Str::limit($parent->name, 30))
                            ->url(GetEditPageResourceUrlAction::run($parent))
                            ->openUrlInNewTab(),
                    ] : [])
                    ->send();

                $this->halt();
            }
        }
    }

    #[Override]
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data = parent::mutateFormDataBeforeCreate($data);

        $formData = $this->authoringData();

        static::getResource()::mutateFormDataBeforeCreate($data, $formData);

        /** @var class-string<Site> $model */
        $model = Site::class;

        $data['site_id'] ??= request('site_id')
            ?? SiteAccess::current()->query($model)->default()->first()?->id;

        // The form offers no choice of page type: it is the resource's own. Another one, named by the request, must
        // be open to this person.
        $typeId = (int) ($data['blueprint_id'] ?? 0);

        if (
            $typeId !== 0
            && $typeId !== (int) Page::getDefaultType(static::getResource()::getResourceName())?->getKey()
            && ! PageTypeAccess::allows($typeId, (int) $data['site_id'])
        ) {
            $attribute = (string) __('capell-admin::form.page_type');

            throw ValidationException::withMessages(['data.blueprint_id' => __('validation.in', ['attribute' => $attribute])]);
        }

        // Publishing on creation needs review for this person, so the page starts as a draft
        // whichever way the form was submitted.
        if (! $this->createdAsDraft && $this->newPageNeedsReview()) {
            $this->createdAsDraft = true;
        }

        if ($this->createdAsDraft) {
            // Sentinel: a far-future visible_from means "draft / not yet published".
            // pages.visible_from is DATETIME (not TIMESTAMP) so values beyond 2038 are safe.
            // Do NOT change this back to a TIMESTAMP column or MySQL will reject the insert.
            $data['visible_from'] = PagePublishSentinel::draftValue();
        }

        return $data;
    }

    protected function afterCreate(): void
    {
        /** @var Pageable<Model> $page */
        $page = $this->record;

        SavePageAuthoringAction::run(new PageAuthoringInputData(
            page: $page,
            formData: $this->authoringData(),
            notifyCache: true,
        ));
        if ($this->creationRecoverySite !== null) {
            $this->creationRecoveries()->discardSession($this->recoveryUser(), $this->creationRecoverySite, app()->getLocale(), $this->creationRecoveryContext, $this->creationRecoveryRevision);
            $this->creationRecoveryRevision = null;
            $this->creationKeptAt = null;
        }
    }

    /**
     * What the page is made of: a language nobody wrote is not part of it.
     *
     * @return array<string, mixed>
     */
    private function authoringData(): array
    {
        return TranslationsRepeater::withoutUnwritten($this->getSchema('form'), is_array($this->data) ? $this->data : []);
    }

    /** A new article is not offered where somebody makes a page. */
    private function creationRecoveries(): PageCreationRecovery
    {
        return resolve(PageCreationRecovery::class)->of(static::getResource()::getModel());
    }

    private function recoverySiteId(): ?int
    {
        if (! is_array($this->data) || ! array_key_exists('site_id', $this->data)) {
            return ResolvePageCreationSiteAction::run()?->id;
        }

        $selected = $this->data['site_id'];

        return is_numeric($selected) && (int) $selected > 0 ? (int) $selected : null;
    }

    private function recoveryUser(): ?Authenticatable
    {
        $user = auth()->user();
        $resource = static::getResource();

        return $user instanceof Authenticatable && $resource::canCreate() ? $user : null;
    }
}
