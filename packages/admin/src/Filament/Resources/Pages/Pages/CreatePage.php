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
use Capell\Admin\Filament\Components\Forms\Page\TranslationsRepeater;
use Capell\Admin\Filament\Concerns\HasConfigurableFormActionPosition;
use Capell\Admin\Filament\Concerns\KeepsImagesInDrafts;
use Capell\Admin\Filament\Concerns\KeepsUploadsInDrafts;
use Capell\Admin\Filament\Concerns\RestoresRecoveredFormState;
use Capell\Admin\Filament\Contracts\HasPageResource;
use Capell\Admin\Filament\Resources\Languages\LanguageResource;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Pages\NewPageReview;
use Capell\Admin\Support\Pages\PageCreationRecovery;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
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
    use HasConfigurableFormActionPosition;
    use KeepsImagesInDrafts;
    use KeepsUploadsInDrafts;
    use RestoresRecoveredFormState;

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

    /** A host's panel need not ask before somebody leaves with unsaved words; the page editor always does. */
    protected ?bool $hasUnsavedDataChangesAlert = true;

    protected bool $createdAsDraft = false;

    /** @return class-string<PageResource> */
    #[Override]
    public static function getResource(): string
    {
        /** @var class-string<PageResource> $resource */
        $resource = AdminSurfaceLookup::resource(ResourceEnum::Page);

        return $resource;
    }

    /**
     * Deliberately overrides the trait method rather than setting the
     * $hasDatabaseTransactions property, so page creation is always atomic
     * regardless of the panel default and cannot be turned off with
     * ->databaseTransaction(false). Filament opens the transaction in
     * CreateRecord::create() and calls afterCreate() inside it, so the whole
     * SavePageAuthoringAction/PageSaved listener chain commits or rolls back
     * with the pages row. Do not "fix" this into an opt-out.
     */
    #[Override]
    public function hasDatabaseTransactions(): bool
    {
        return true;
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

        $data = $this->withKeptUploads($this->withKeptImages($this->data));
        $revision = resolve(PageCreationRecovery::class)->save(
            $this->recoveryUser(),
            $site,
            app()->getLocale(),
            $this->creationRecoveryContext,
            $this->creationRecoveryRevision,
            $data,
        );
        if ($revision === null) {
            $newContext = 'page-create:' . Str::uuid();
            $revision = resolve(PageCreationRecovery::class)->save(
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
        }

        unset($this->creationRecovery);
    }

    #[Computed]
    public function creationRecovery(): ?EditorScratchDraft
    {
        $site = $this->recoverySiteId();

        return $site === null ? null : resolve(PageCreationRecovery::class)->find($this->recoveryUser(), $site, app()->getLocale(), $this->creationRecoveryContext);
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

        $this->restoreRecoveredFormState($this->withUploadsBack($draft->payload, $this->data));
    }

    public function discardCreationRecovery(int $id, ?string $revision, string $hash): void
    {
        $site = $this->recoverySiteId();
        $discarded = $site !== null && resolve(PageCreationRecovery::class)->discard($this->recoveryUser(), $site, app()->getLocale(), $id, $revision === '' ? null : $revision, $hash);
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

    protected function getPositionedFormActions(): array
    {
        return [
            $this->getCreateFormAction(),
            $this->getCreateAsDraftFormAction(),
            $this->getCreateAnotherFormAction(),
            $this->getCancelFormAction(),
        ];
    }

    /** @return list<Action> */
    protected function getPositionedHeaderFormActions(): array
    {
        return [
            $this->getCreateFormAction()
                ->submit(null)
                ->action(function (): void {
                    $this->create();
                }),
            $this->getCreateAsDraftFormAction(),
            $this->getCreateAnotherFormAction(),
            $this->getCancelFormAction(),
        ];
    }

    protected function getCreateAsDraftFormAction(): Action
    {
        return Action::make('createAsDraft')
            ->label(__('capell-admin::button.save_as_draft'))
            ->tooltip(__('capell-admin::button.save_as_draft_tooltip'))
            ->icon('heroicon-o-document-text')
            ->color('gray')
            ->action('createAsDraft');
    }

    #[Override]
    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()
            ->label(__('capell-admin::button.save_and_publish'))
            ->hidden(fn (): bool => $this->newPageNeedsReview());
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

    #[Override]
    protected function getCreatedNotificationTitle(): ?string
    {
        if ($this->createdAsDraft) {
            return __('capell-admin::message.saved_as_draft');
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
            resolve(PageCreationRecovery::class)->discardSession($this->recoveryUser(), $this->creationRecoverySite, app()->getLocale(), $this->creationRecoveryContext, $this->creationRecoveryRevision);
            $this->creationRecoveryRevision = null;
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
