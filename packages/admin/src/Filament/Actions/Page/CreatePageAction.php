<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions\Page;

use Capell\Admin\Actions\Pages\ResolvePageCreationSiteAction;
use Capell\Admin\Actions\Pages\ResolvePageEditorProviderAction;
use Capell\Admin\Actions\Pages\ResolvePageJourneyLanguageAction;
use Capell\Admin\Actions\Pages\ValidatePageAuthoringAction;
use Capell\Admin\Data\Configurators\ConfiguratorContextData;
use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Actions\CreateAction;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Pages\NewPageReview;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Page as PageModel;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Slug\SlugGenerator;
use DateTimeInterface;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Override;
use RuntimeException;

class CreatePageAction extends CreateAction
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->slideOver()
            ->databaseTransaction()
            ->modalWidth(Width::ScreenLarge)
            ->modalHeading(__('capell-admin::button.new_page'))
            // Someone whose new page needs review can only save it as a draft; see NewPageReview.
            ->modalSubmitActionLabel(fn (self $action): string => $action->newPageNeedsReview()
                ? __('capell-admin::button.save_as_draft')
                : __('capell-admin::button.save_and_publish'))
            ->schema(function (Schema $schema, self $action): Schema {
                /** @var class-string<PageResource> $resource */
                $resource = $action->getResource();
                $arguments = $action->getArguments();
                $type = $arguments['type'] ?? null;

                return $resource::configuredForm($schema->operation('createOption'), ConfiguratorContextData::forCreate(
                    ConfiguratorTypeEnum::Page,
                    is_string($type) ? $type : null,
                    $resource::getResourceName(),
                    $resource,
                ));
            })
            ->extraModalFooterActions(fn (self $action): array => $action->newPageNeedsReview() ? [] : [
                $action->makeModalSubmitAction('saveAsDraft', arguments: ['draft' => true])
                    ->label(__('capell-admin::button.save_as_draft'))
                    ->tooltip(__('capell-admin::button.save_as_draft_tooltip'))
                    ->icon('heroicon-o-document-text')
                    ->color('gray'),
            ])
            ->successNotification(function (Model $record, self $action): Notification {
                $arguments = $action->getArguments();

                if (($arguments['draft'] ?? false) === true || $this->isDraft($record)) {
                    return Notification::make()
                        ->title(__('capell-admin::message.saved_as_draft'))
                        ->success();
                }

                return Notification::make()
                    ->title(__('filament-actions::create.single.notifications.created.title'))
                    ->success();
            })
            ->successRedirectUrl(fn (Pageable $record): ?string => $record instanceof PageModel
                ? resolve(ResolvePageEditorProviderAction::class)->urlAfterCreating($record)
                : GetEditPageResourceUrlAction::run($record))
            ->preserveFormDataWhenCreatingAnother(
                /**
                 * @param  array<string, mixed>  $data
                 * @return array<string, mixed>
                 */
                function (self $action, array $data): array {
                    /** @var class-string<PageResource> $resource */
                    $resource = $action->getResource();

                    $group = $resource::getResourceName();

                    return $this->defaultFormData($group, []);
                },
            )
            ->mountUsing(function (Schema $schema, self $action): void {
                /** @var class-string<PageResource> $resource */
                $resource = $action->getResource();

                $group = $resource::getResourceName();

                $data = $this->defaultFormData($group, $this->arrayState($schema->getRawState()));

                $schema->fill($data);
            })
            ->beforeFormValidated(function (Page $livewire, self $action): void {
                $schemaName = $livewire->getMountedActionSchemaName();

                if ($schemaName === null) {
                    return;
                }

                $schema = $livewire->getSchema($schemaName);

                if (! $schema instanceof Schema) {
                    return;
                }

                /** @var class-string<PageResource> $resource */
                $resource = $action->getResource();

                $group = $resource::getResourceName();
                $formData = $this->arrayState($schema->getRawState());
                $data = $action->mutateFormDataBeforeCreate($group, $formData, $formData);

                $action->data($data, shouldMutate: false);
            })
            ->before(function (self $action): void {
                $formData = $action->getRawData() !== [] ? $action->getRawData() : $action->getData();

                ValidatePageAuthoringAction::run(
                    formData: $formData,
                    operation: ($action->getArguments()['draft'] ?? false) === true ? 'modal-create-draft' : 'modal-create',
                );
            })
            ->after(function (Pageable $record, self $action): void {
                PageSavedAction::run($record, $action->getRawData());
            })
            ->using(
                /**
                 * @param  array<string, mixed>  $data
                 */
                function (array $data, Page $livewire, self $action): Model {
                    $schemaName = $livewire->getMountedActionSchemaName();

                    throw_if($schemaName === null, RuntimeException::class, 'Unable to resolve mounted action schema.');

                    $schema = $livewire->getSchema($schemaName);

                    throw_unless($schema instanceof Schema, RuntimeException::class, 'Unable to resolve mounted action schema.');

                    $formData = $this->arrayState($schema->getRawState());

                    /** @var class-string<PageResource> $resource */
                    $resource = $action->getResource();
                    $group = $resource::getResourceName();

                    $data = $action->mutateFormDataBeforeCreate($group, $data, $formData);

                    if (($action->getArguments()['draft'] ?? false) === true || NewPageReview::required(auth()->user(), $data, $resource::getModel())) {
                        // Sentinel: a far-future visible_from means "draft / not yet published".
                        // pages.visible_from is DATETIME (not TIMESTAMP) so values beyond 2038 are safe.
                        // Do NOT change this back to a TIMESTAMP column or MySQL will reject the insert.
                        $data['visible_from'] = PagePublishSentinel::draftValue();
                    }

                    return self::saveActionUsing($data, $livewire);
                },
            );
    }

    protected function newPageNeedsReview(): bool
    {
        /** @var class-string<PageResource> $resource */
        $resource = $this->getResource();

        return NewPageReview::required(auth()->user(), $this->getRawData(), $resource::getModel());
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $formData
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(string $group, array $data, array $formData): array
    {
        if (! isset($data['name']) || $data['name'] === '') {
            $translations = $formData['translations'] ?? [];
            $firstTranslation = is_array($translations) ? reset($translations) : [];

            $data['name'] = is_array($firstTranslation) ? (string) ($firstTranslation['title'] ?? '') : '';
        }

        if (! array_key_exists('site_id', $data) || $data['site_id'] === null) {
            /** @var class-string<Site> $model */
            $model = Site::class;

            $data['site_id'] = SiteAccess::current()->query($model)->with('languages')->default()->value('id');
        }

        $this->getPageResource($group)::mutateFormDataBeforeCreate($data, $formData);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $formData
     * @return array<string, mixed>
     */
    protected function defaultFormData(string $group, array $formData): array
    {
        $data = [];

        $site = ResolvePageCreationSiteAction::run($this->creationSiteId());

        if ($site !== null) {
            $data['site_id'] = $site->id;
        }

        $this->getPageResource($group)::mutateFormDataBeforeCreate($data, $formData);

        // "Add sub-page" in the page editor passes the page it was opened from.
        $parentId = $this->getArguments()['parent_id'] ?? null;

        if (is_int($parentId) || (is_string($parentId) && ctype_digit($parentId))) {
            $data['parent_id'] = (int) $parentId;
        }

        if ($site !== null) {
            if (! isset($data['translations']) || (is_array($data['translations']) && $data['translations'] === [])) {
                $name = isset($data['name']) && is_string($data['name']) ? $data['name'] : '';
                $slug = $name !== '' ? SlugGenerator::slug($name) : '';

                $data['translations'] = [
                    (string) Str::uuid() => [
                        'language_id' => ResolvePageJourneyLanguageAction::run($site->id, $this->journeyLanguageId())->id ?? $site->language_id,
                        'title' => $name,
                        'meta' => ['slug' => $slug],
                    ],
                ];
            }
        }

        return $this->mutateFormData($data);
    }

    private function isDraft(Model $record): bool
    {
        $visibleFrom = $record->getAttribute('visible_from');

        return $visibleFrom instanceof DateTimeInterface && PagePublishSentinel::isDraftValue($visibleFrom);
    }

    private function journeyLanguageId(): mixed
    {
        $arguments = $this->getArguments();
        if (array_key_exists('language_id', $arguments)) {
            return $arguments['language_id'];
        }

        $livewire = $this->getLivewire();

        return $livewire instanceof ListRecords
            ? ($livewire->getTableFilterState('filter')['language_id'] ?? null)
            : request()->query('language_id');
    }

    private function creationSiteId(): int|string|null
    {
        $arguments = $this->getArguments();
        $siteId = $arguments['site_id'] ?? null;
        if (is_int($siteId) || is_string($siteId)) {
            return $siteId;
        }

        $livewire = $this->getLivewire();
        if ($livewire instanceof EditRecord) {
            $siteId = $livewire->getRecord()->getAttribute('site_id');

            return is_int($siteId) || is_string($siteId) ? $siteId : null;
        }

        if ($livewire instanceof ListRecords) {
            if (is_numeric($livewire->activeTab)) {
                return $livewire->activeTab;
            }

            $siteId = $livewire->getTableFilterState('site_id')['value'] ?? null;

            return is_int($siteId) || is_string($siteId) ? $siteId : null;
        }

        return null;
    }

    /**
     * @return class-string<PageResource>
     */
    private function getPageResource(string $group): string
    {
        $resource = AdminSurfaceLookup::resource(ResourceEnum::Page, $group);

        throw_if(! is_a($resource, PageResource::class, true), RuntimeException::class, 'Resolved resource is not a PageResource for group: ' . $group);

        return $resource;
    }
}
