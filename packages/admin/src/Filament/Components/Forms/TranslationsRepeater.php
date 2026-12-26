<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Capell\Admin\Actions\CheckTranslationCompletenessAction;
use Capell\Admin\Actions\GetFlatComponentKeysAction;
use Capell\Admin\Actions\MutateContentPresenterAction;
use Capell\Admin\Actions\PrepareTranslationRelationshipDataForSaveAction;
use Capell\Admin\Actions\RestoreDeletedTranslationForLanguageAction;
use Capell\Admin\Enums\TranslationTabsOrientation;
use Capell\Admin\Filament\Components\Forms\Editor\ContentBuilder;
use Capell\Admin\Filament\Components\Forms\Editor\RichEditor;
use Capell\Admin\Support\Editor\StoredHtml\StoredHtmlDocument;
use Capell\Admin\Support\Filament\RawState;
use Capell\Admin\Support\Filament\RecoverableSchemaComponents;
use Capell\Admin\Support\Filament\RestoredUploads;
use Capell\Admin\Support\Loader\LanguageLoader;
use Capell\Core\Actions\Content\ExtractTextContentAction;
use Capell\Core\Actions\Translations\AcknowledgeTranslationSourceAction;
use Capell\Core\Actions\Translations\ResolveChangedSourceFieldsAction;
use Capell\Core\Actions\Translations\ResolveDefaultTranslationAction;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Contracts\Blueprintable;
use Capell\Core\Models\Contracts\Translatable as TranslatableContract;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\CapellCoreHelper;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Capell\Core\Support\Translations\ReferenceTranslation;
use Closure;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Size;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Override;
use RuntimeException;
use Throwable;

class TranslationsRepeater extends RepeaterTabs
{
    /** @var array<string, array<array-key, mixed>> */
    private array $restoredTranslationMetadata = [];

    /** @var list<TranslatedFields>|null */
    private ?array $translatedFieldsElsewhere = null;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $languages_total = LanguageLoader::getTotalLanguages();

        $this->label(__('capell-admin::generic.translations'))
            ->hiddenLabel()
            ->relationship(
                name: 'translations',
                modifyQueryUsing: fn (Builder $query): Builder => $this->modifyTranslationsQuery($query),
            )
            ->mutateRelationshipDataBeforeFillUsing(fn (array $data): array => $this->mutateTranslationRowBeforeFill($data))
            ->columnSpanFull()
            ->collapsible()
            // A site with one language has nothing to switch between, so it shows the fields without language tabs.
            ->minimal(fn (?array $state): bool => $languages_total <= 1 && count($state ?? []) <= 1)
            ->afterStateHydrated(function (self $component, mixed $state): void {
                if (! is_array($state)) {
                    $component->state([]);
                }
            })
            ->setupActiveTabAfterStateHydrated()
            ->defaultItems(0)
            ->required(
                function (self $component, ?Model $record): bool {
                    if ($record instanceof Model && $record->relationLoaded('blueprint')) {
                        $related = $record->getRelation('blueprint');

                        if ($related instanceof Blueprint) {
                            $admin = $related->getAttribute('admin');

                            return is_array($admin) && (bool) ($admin['require_translations'] ?? false);
                        }

                        return false;
                    }

                    $rawState = RawState::array($component->getRootContainer()->getRawState());
                    $type = CapellCoreHelper::getBlueprint(typeId: $rawState['blueprint_id'] ?? null);

                    if ($type instanceof Blueprint) {
                        $admin = $type->getAttribute('admin');

                        return is_array($admin) && (bool) ($admin['require_translations'] ?? false);
                    }

                    return false;
                },
            )
            ->orientation(fn (): TranslationTabsOrientation => TranslationTabsOrientation::configured())
            ->minItems($this->getMinItemsClosure())
            ->rules([
                $this->getRulesClosure(),
            ])
            // Avoid negating non-boolean; treat null/empty explicitly
            ->addable(fn (?array $state): bool => ($state === null || $state === []) || ($languages_total > count($state)))
            ->cloneable(fn (?array $state): bool => (is_array($state)) && count($state) < $languages_total)
            ->createItems($this->getCreateItemsClosure())
            ->addAction(fn (Action $action): Action => $action->icon('heroicon-m-plus'))
            ->addActionLabel(__('capell-admin::button.add_translation'))
            ->itemLabel(function (RepeaterTabs $component, string $uuid, array $state): string {
                $language = static::getLanguage($component, $uuid, $state);

                if ($language instanceof Language) {
                    return $language->name;
                }

                return __('capell-admin::generic.tab');
            })
            ->itemDirection(fn (RepeaterTabs $component, string $uuid): ?string => $component instanceof self
                ? $component->languageForItem($uuid)?->direction()
                : null)
            ->itemBadge(function (RepeaterTabs $component, Schema $item, string $uuid): ?array {
                if ($component->getRelationship() === null) {
                    return null;
                }

                $records = $component->getCachedExistingRecords();

                /** @var Translation|null $record */
                $record = $records->get($uuid);

                if (! $record instanceof Translation) {
                    return null;
                }

                /**
                 * Keys come from the item's own schema, bound to the Translation record, so
                 * relationship-bound fields never resolve against the parent model.
                 *
                 * @var array<string, mixed> $keys
                 */
                $keys = GetFlatComponentKeysAction::run($item);
                // Fields edited away from the tabs, such as the SEO tab's, count for each language too.
                foreach ($this->translatedFieldsElsewhere() as $fields) {
                    $keys = array_replace_recursive($keys, $fields->completenessKeys());
                }

                return $this->resolveItemBadge($record, $keys);
            })
            ->itemIcon(function (RepeaterTabs $component, string $uuid, array $state): ?string {
                $language = static::getLanguage($component, $uuid, $state);

                if (! $language instanceof Language) {
                    return null;
                }

                return $this->flagIcon($language);
            })
            ->contained()
            ->registerActions([
                fn (self $component): Action => $component->checkedAction(),
            ]);
    }

    #[Override]
    public function getTabAction(string|int $itemKey): ?Action
    {
        $record = $this->savedTranslation($itemKey);

        if (! $record instanceof Translation || $this->outdatedFieldsAgainstDefault($record, $this->resolveDefaultTranslation($record)) === []) {
            return null;
        }

        $action = $this->getAction('markChecked');

        return $action instanceof Action && $action->isVisible() ? $action(['item' => $itemKey]) : null;
    }

    /**
     * "I have checked it": shows what changed in the default language beside this language, and records that the
     * translation is right as it is. What the person confirms is the version shown when the box was opened.
     */
    public function checkedAction(): Action
    {
        return Action::make('markChecked')
            ->label(__('capell-admin::translation_review.open'))
            ->icon('heroicon-m-check')
            ->color('warning')
            ->size(Size::Small)
            ->outlined()
            ->visible(fn (self $component): bool => ! $component->isDisabled())
            ->authorize(static fn (self $component): bool => $component->getRecord() instanceof Model && Gate::allows('update', $component->getRecord()))
            ->modalHeading(fn (self $component, array $arguments): string => __('capell-admin::translation_review.heading', $component->reviewedLanguages($arguments)))
            ->modalDescription(fn (self $component, array $arguments): string => __('capell-admin::translation_review.description', $component->reviewedLanguages($arguments)))
            ->modalContent(fn (self $component, array $arguments): ?View => $component->changedSourceView($arguments))
            ->modalSubmitActionLabel(__('capell-admin::translation_review.confirm'))
            ->schema([Hidden::make('source_version')])
            ->fillForm(function (self $component, array $arguments): array {
                $record = $component->savedTranslation($arguments['item'] ?? '');
                $source = $record instanceof Translation ? $component->resolveDefaultTranslation($record) : null;

                return ['source_version' => $source instanceof Translation ? AcknowledgeTranslationSourceAction::version($source) : ''];
            })
            ->action(function (self $component, array $arguments, array $data): void {
                $record = $component->savedTranslation($arguments['item'] ?? '');
                $languages = $component->reviewedLanguages($arguments);

                if ($record instanceof Translation && AcknowledgeTranslationSourceAction::run($record, (string) ($data['source_version'] ?? ''))) {
                    Notification::make()->success()->title(__('capell-admin::translation_review.checked', $languages))->send();

                    return;
                }

                Notification::make()->warning()
                    ->title(__('capell-admin::translation_review.changed_meanwhile', $languages))
                    ->body(__('capell-admin::translation_review.changed_meanwhile_body'))
                    ->send();
            });
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>|null
     */
    #[Override]
    public function mutateRelationshipDataBeforeSave(array $data, Model $record): ?array
    {
        $data = parent::mutateRelationshipDataBeforeSave($this->withTranslatedFieldsElsewhere($data), $record);
        $storedMeta = $record->getAttribute('meta');
        if ($data !== null && is_array($data['meta'] ?? null)) {
            $data['meta'] = $this->mergeSubmittedMeta(is_array($storedMeta) ? $storedMeta : [], $data['meta']);
        }

        $key = 'record-' . $record->getKey();
        if (array_key_exists($key, $this->restoredTranslationMetadata)) {
            throw_if($data === null, RuntimeException::class, 'The restored translation save was cancelled.');
            $data['meta'] = array_replace(
                $this->restoredTranslationMetadata[$key],
                is_array($data['meta'] ?? null) ? $data['meta'] : [],
            );
        }

        return $record instanceof Translation && $data !== null
            ? PrepareTranslationRelationshipDataForSaveAction::run($record, $data)
            : $data;
    }

    #[Override]
    public function saveToRelationship(): void
    {
        $relationship = $this->getRelationship();
        if ($relationship === null || ! $relationship->getRelated() instanceof Translation) {
            parent::saveToRelationship();

            return;
        }

        $originalState = RawState::array($this->getRawState());

        try {
            $relationship->getRelated()->getConnection()->transaction(function () use ($relationship, $originalState): void {
                $existingRecords = $this->getCachedExistingRecords();
                $state = [];
                $restoredRecords = [];
                foreach ($originalState as $key => $itemData) {
                    $languageId = is_array($itemData) ? ($itemData['language_id'] ?? null) : null;
                    if (! $existingRecords->has($key) && is_numeric($languageId)) {
                        $translation = RestoreDeletedTranslationForLanguageAction::run($relationship->getQuery(), (int) $languageId);
                        if ($translation instanceof Translation) {
                            $key = 'record-' . $translation->getKey();
                            $restoredRecords[$key] = $translation;
                            $this->restoredTranslationMetadata[$key] = $translation->meta ?? [];
                        }
                    }

                    $state[$key] = $itemData;
                }

                if ($restoredRecords !== []) {
                    $this->state($state);
                    $this->clearCachedExistingRecords();
                }

                parent::saveToRelationship();

                // Existing-record saves do not repeat the child relationship pass
                // which ran while these newly added items had no persisted model.
                $items = $this->getItems();
                foreach (array_keys($restoredRecords) as $key) {
                    $item = $items[$key] ?? null;
                    throw_unless($item instanceof Schema, RuntimeException::class, 'The restored translation editor is missing.');
                    $savedTranslation = $this->getCachedExistingRecords()->get($key);
                    throw_unless($savedTranslation instanceof Translation, RuntimeException::class, 'The saved translation is missing.');
                    $this->saveRestoredTranslationRelationships($item, $savedTranslation);
                }

                $this->recordSourcesOfWrittenTranslations();
            });
        } catch (Throwable $throwable) {
            $this->state($originalState);
            $this->clearCachedExistingRecords();

            throw $throwable;
        } finally {
            $this->restoredTranslationMetadata = [];
        }
    }

    /**
     * Decodes a single translation row's stored content for the page's effective
     * content structure before it fills the repeater. Filament types
     * mutateRelationshipDataBeforeFill() as a list of rows, but this repeater
     * receives and rewrites one row at a time — this method names that single-row
     * contract so it can be type-checked and exercised directly in tests.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function mutateTranslationRowBeforeFill(array $data): array
    {
        $data['content'] = MutateContentPresenterAction::run(
            $data['content'] ?? [],
            $this->resolveContentStructure($this->getModelInstance()),
        );

        return $data;
    }

    /**
     * Restored state (a scratch draft or a creation recovery) can hold another
     * schema shape. Present each row's content for the editor the form renders
     * for it (blocks for the content builder, HTML otherwise), then hydrate those
     * content fields as a fresh fill does (builder items keyed by uuid, field
     * formatters run), without reloading the rows from the database.
     *
     * Returns false, leaving the content unhydrated, when an HTML editor cannot
     * hold a row's blocks: extraction keeps only content blocks, so restoring
     * would silently drop the text of every other block.
     *
     * Recovered text that is an editor's document keeps the note it carries. Recovered text that is plain text
     * was not loaded from the store, so the editor writes it, unless the form itself has just read it there.
     */
    public function hydrateRestoredContent(bool $isReadByThisForm = false): bool
    {
        $state = $this->getRawState();

        if (! is_array($state) || $state === []) {
            return true;
        }

        $notes = StoredHtmlDocument::notesIn($state);

        // Item schemas cannot be built over a rich editor document: a builder would
        // treat it as a list of blocks. HTML is valid for either editor.
        foreach ($state as $key => $row) {
            if (is_array($row) && is_array($row['content'] ?? null) && ($row['content']['type'] ?? null) === 'doc') {
                $row['content'] = MutateContentPresenterAction::run($row['content'], ContentStructure::Html);
                $state[$key] = $row;
            }
        }

        $this->rawState($state);

        $editors = [];

        foreach ($this->getItems() as $key => $item) {
            $row = $state[$key] ?? null;
            $path = sprintf('%s.%s.content', $this->getStatePath(), $key);
            $editor = $this->restoredContentEditor($item, $path);

            if (! is_array($row)) {
                continue;
            }

            if (! $editor instanceof Field) {
                continue;
            }

            if (! $editor instanceof ContentBuilder && $this->holdsBlocksHtmlCannotKeep($row['content'] ?? null)) {
                return false;
            }

            $row['content'] = MutateContentPresenterAction::run(
                $row['content'] ?? [],
                $editor instanceof ContentBuilder ? ContentStructure::Blocks : ContentStructure::Html,
            );
            $state[$key] = $row;
            $editors[$path] = [$editor, $row['content']];
        }

        if ($editors === []) {
            return true;
        }

        $this->rawState($state);
        $this->getRootContainer()->hydrateStatePartially(array_keys($editors));

        foreach ($editors as [$editor, $content]) {
            if (! $isReadByThisForm) {
                $this->keepOnlyNotes($editor, $notes);
            }

            RestoredUploads::putBack($editor, $content);
        }

        return true;
    }

    /**
     * Resolves the tab badge for a single translation row. The badge closure only
     * has the repeater item uuid, so this method names the record-level contract
     * it delegates to and keeps it directly testable.
     *
     * @param  array<string, mixed>  $keys
     * @return array{label: ?string, color: string, tooltip: string, missing?: list<string>}|null
     */
    public function resolveItemBadge(Translation $record, array $keys): ?array
    {
        $defaultTranslation = $this->resolveDefaultTranslation($record);

        // The language the others are measured against has nothing to catch up with.
        if ($defaultTranslation?->is($record) ?? $record->language->isDefault()) {
            return null;
        }

        $completeness = resolve(CheckTranslationCompletenessAction::class)->calculate($record, $keys);
        $percent = $completeness->percentage;

        if ($percent === null) {
            return null;
        }

        $outdatedFields = $this->outdatedFieldsAgainstDefault($record, $defaultTranslation);
        $isOutdated = $outdatedFields !== [];

        if ($percent === 100) {
            if ($isOutdated) {
                return [
                    'label' => __('capell-admin::generic.translation_outdated'),
                    'color' => 'warning',
                    'tooltip' => $this->outdatedTooltip($outdatedFields),
                ];
            }

            if ($defaultTranslation instanceof Translation && $this->mirrorsDefault($record, $defaultTranslation, $keys)) {
                // No visible badge: an untranslated language is the normal starting
                // state, so the explanation shows as the notice under the tabs, with no badge.
                return [
                    'label' => null,
                    'color' => 'gray',
                    'tooltip' => __('capell-admin::generic.translation_untranslated_info'),
                ];
            }

            // A complete translation needs no badge or notice: the tab stays quiet.
            return null;
        }

        $emptyInfo = $completeness->missingPaths === ['meta.title']
            ? __('capell-admin::generic.translation_incomplete_meta_title_info', ['percent' => $percent])
            : __('capell-admin::generic.translation_incomplete_info', ['percent' => $percent]);

        if ($isOutdated) {
            return [
                'label' => $percent . '% · ' . __('capell-admin::generic.translation_outdated'),
                'color' => $percent >= 50 ? 'warning' : 'danger',
                'tooltip' => $emptyInfo . ' ' . $this->outdatedTooltip($outdatedFields),
                'missing' => $this->missingFieldLabels($completeness->missingPaths),
            ];
        }

        return [
            'label' => $percent . '%',
            'color' => $percent >= 75 ? 'info' : ($percent >= 50 ? 'warning' : 'danger'),
            'tooltip' => $emptyInfo,
            'missing' => $this->missingFieldLabels($completeness->missingPaths),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>|null
     */
    #[Override]
    public function mutateRelationshipDataBeforeCreate(array $data): ?array
    {
        return parent::mutateRelationshipDataBeforeCreate($this->withTranslatedFieldsElsewhere($data));
    }

    public function languageForItem(string $uuid): ?Language
    {
        $state = $this->getRawState();
        $item = is_array($state) && is_array($state[$uuid] ?? null) ? $state[$uuid] : [];

        /** @var array<string, mixed> $item */
        return static::getLanguage($this, $uuid, $item);
    }

    /** @return list<TranslatedFields> */
    public function translatedFieldsElsewhere(): array
    {
        // Every badge and every saved item asks, so the form is walked once per request.
        if ($this->translatedFieldsElsewhere !== null) {
            return $this->translatedFieldsElsewhere;
        }

        $fields = [];
        foreach ($this->getRootContainer()->getFlatComponents(withHidden: true) as $component) {
            if ($component instanceof TranslatedFields && $component->getRepeater() === $this) {
                $fields[] = $component;
            }
        }

        return $this->translatedFieldsElsewhere = $fields;
    }

    public function withoutRelationship(): static
    {
        return $this->dehydrated()
            ->loadStateFromRelationshipsUsing(null)
            ->saveRelationshipsUsing(fn (): false => false);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    protected static function getLanguage(RepeaterTabs $component, string $uuid, array $state): ?Language
    {
        // Avoid empty(); check strictly for presence and null
        $languageId = $state['language_id'] ?? null;

        if (! is_int($languageId) && (! is_string($languageId) || ! is_numeric($languageId))) {
            return null;
        }

        $languageId = (int) $languageId;

        if ($component->getRelationship() !== null) {
            $records = $component->getCachedExistingRecords();
            $record = $records->get($uuid);

            if ($record instanceof Translation) {
                $language = $record->getRelation('language');

                if ($language instanceof Language && $language->id === $languageId) {
                    return $language;
                }
            }
        }

        /** @var class-string<Language> $model */
        $model = Language::class;

        return $model::query()->find($languageId);
    }

    /**
     * @param  Builder<Language>  $query
     * @return Builder<Language>
     */
    protected function modifyCreateItemsQuery(Builder $query): Builder
    {
        return $query->select(['id', 'name', 'flag'])
            ->enabled()
            ->ordered();
    }

    /** @return list<int> */
    protected function resolveRequiredLanguageIds(): array
    {
        $record = $this->getRecord();

        return array_values($this->resolveRequiredLanguages($record instanceof Model ? $record : null)
            ->map(static fn (Language $language): int => $language->id)
            ->all());
    }

    /**
     * @param  list<string>  $notes
     */
    private function keepOnlyNotes(Field $editor, array $notes): void
    {
        $textBoxes = [$editor];

        foreach ($editor->getChildSchemas(withHidden: true) as $schema) {
            $textBoxes = [...$textBoxes, ...array_values($schema->getFlatFields(withHidden: true))];
        }

        foreach ($textBoxes as $textBox) {
            $document = $textBox instanceof RichEditor ? $textBox->getRawState() : null;

            if (is_array($document)) {
                $textBox->rawState(StoredHtmlDocument::withOnlyNotes($document, $notes));
            }
        }
    }

    /**
     * Names the empty fields for the notice inside the tab, so an editor sees what is left to translate.
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    private function missingFieldLabels(array $paths): array
    {
        return array_values(array_unique(array_map(
            static fn (string $path): string => Str::headline(str_replace('.', ' ', $path)),
            $paths,
        )));
    }

    /**
     * The form submits only the meta keys it has fields for. Keys written elsewhere, such as an
     * extension's or imported content's, keep their stored values instead of being dropped. An empty
     * field leaves an empty or missing stored value as it was, so an unchanged save writes nothing new,
     * and clearing a stored value stores null.
     *
     * @param  array<array-key, mixed>  $stored
     * @param  array<array-key, mixed>  $submitted
     * @return array<array-key, mixed>
     */
    private function mergeSubmittedMeta(array $stored, array $submitted): array
    {
        $meta = $stored;
        foreach ($submitted as $key => $value) {
            if ($value !== null && $value !== '') {
                $meta[$key] = $value;

                continue;
            }

            $storedValue = $stored[$key] ?? null;
            if ($storedValue !== null && $storedValue !== '') {
                $meta[$key] = null;
            }
        }

        return $meta;
    }

    /**
     * The repeater saves only its items' own fields, so per-language fields edited elsewhere are
     * copied in from the same translation's state, found by its language.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function withTranslatedFieldsElsewhere(array $data): array
    {
        $languageId = $data['language_id'] ?? null;
        $state = $this->getRawState();
        if (! is_scalar($languageId) || ! is_array($state)) {
            return $data;
        }

        $item = array_find($state, fn ($candidate): bool => is_array($candidate) && (string) ($candidate['language_id'] ?? '') === (string) $languageId);

        if ($item === null) {
            return $data;
        }

        foreach ($this->translatedFieldsElsewhere() as $fields) {
            foreach ($fields->itemStatePaths() as $path) {
                if (Arr::has($item, $path)) {
                    data_set($data, $path, data_get($item, $path));
                }
            }
        }

        return $data;
    }

    /**
     * A language without a flag gets no icon. A renderer given an empty flag may
     * fall back to the language name, which the tab already shows.
     */
    private function flagIcon(Language $language): ?string
    {
        return blank($language->flag) ? null : 'flag-4x3-' . $language->flag;
    }

    private function holdsBlocksHtmlCannotKeep(mixed $content): bool
    {
        if (! is_array($content)) {
            return false;
        }

        return array_any($content, fn ($block): bool => is_array($block) && ($block['type'] ?? null) !== 'content');
    }

    /** The content field a repeater item renders at <path>, if any. */
    private function restoredContentEditor(Schema $item, string $path): ?Field
    {
        foreach (RecoverableSchemaComponents::in($item) as $component) {
            if ($component instanceof Field && $component->getStatePath() === $path) {
                return $component;
            }
        }

        return null;
    }

    private function saveRestoredTranslationRelationships(Schema $item, Translation $translation): void
    {
        $item->model($translation)->saveRelationships();
    }

    /**
     * The tabs are saved one after the other, and the source can come last. Languages written in one save belong
     * together, so each of them has caught up with the source as that save left it.
     */
    private function recordSourcesOfWrittenTranslations(): void
    {
        $record = $this->getRecord();
        $translations = $record instanceof Model ? ($record->getRelations()['translations'] ?? null) : null;

        foreach (is_iterable($translations) ? $translations : [] as $translation) {
            if (! $translation instanceof Translation) {
                continue;
            }

            if (! $translation->wasRecentlyCreated && ! $translation->wasChanged(['title', 'content', 'meta'])) {
                continue;
            }

            $source = ResolveDefaultTranslationAction::run($translation);

            if ($source instanceof Translation) {
                AcknowledgeTranslationSourceAction::run($translation, AcknowledgeTranslationSourceAction::version($source));
            }
        }
    }

    private function savedTranslation(string|int $itemKey): ?Translation
    {
        $record = $this->getRelationship() === null ? null : $this->getCachedExistingRecords()->get($itemKey);

        return $record instanceof Translation ? $record : null;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{language: string, source: string}
     */
    private function reviewedLanguages(array $arguments): array
    {
        $record = $this->savedTranslation($arguments['item'] ?? '');
        $source = $record instanceof Translation ? $this->resolveDefaultTranslation($record) : null;

        $source?->loadMissing('language');

        return ['language' => (string) $record?->language->name, 'source' => (string) $source?->language->name];
    }

    /** @param  array<string, mixed>  $arguments */
    private function changedSourceView(array $arguments): ?View
    {
        $record = $this->savedTranslation($arguments['item'] ?? '');
        $source = $record instanceof Translation ? $this->resolveDefaultTranslation($record) : null;

        if (! $record instanceof Translation || ! $source instanceof Translation) {
            return null;
        }

        $source->loadMissing('language');

        // A translation saved before single fields were tracked does not say what changed: show the words.
        $fields = $this->outdatedFieldsAgainstDefault($record, $source) ?? ['title', 'content'];

        return view('capell-admin::components.translations.changed-source', [
            'sourceName' => $source->language->name,
            'sourceDirection' => $source->language->direction(),
            'translationName' => $record->language->name,
            'translationDirection' => $record->language->direction(),
            'parts' => array_map(fn (string $field): array => [
                'label' => $this->fieldLabel($field),
                'source' => $this->fieldText($source, $field),
                'translation' => $this->fieldText($record, $field),
            ], $fields),
        ]);
    }

    private function fieldText(Translation $translation, string $field): string
    {
        $value = $translation->getAttribute(Str::before($field, '.'));

        if (str_contains($field, '.')) {
            $key = Str::after($field, '.');
            $value = is_string($value) ? json_decode($value, true) : $value;
            $value = is_array($value) ? ($value[$key] ?? null) : null;
        }

        return is_string($value) || is_array($value)
            ? ExtractTextContentAction::run($value, 600, decode: true, withoutSettings: is_array($value))
            : '';
    }

    private function fieldLabel(string $field): string
    {
        return $field === 'title'
            ? (string) __('capell-admin::generic.translation_field_title')
            : Str::headline(Str::after($field, '.'));
    }

    private function resolveDefaultTranslation(Translation $record): ?Translation
    {
        $record->loadMissing('translatable');

        $translatable = $record->getRelation('translatable');

        if (! $translatable instanceof Model || ! $translatable instanceof TranslatableContract) {
            return null;
        }

        return ReferenceTranslation::find(
            SiteAccess::current()->scope($translatable->translations()->getQuery()),
            ReferenceTranslation::siteLanguageId($translatable),
        );
    }

    /**
     * The default-language fields changed since this translation was last saved, or an empty list when it is up to
     * date. A translation saved before field tracking began falls back to comparing save times, reported as `[]`
     * (up to date) or `null` (changed, fields unknown).
     *
     * @return list<string>|null
     */
    private function outdatedFieldsAgainstDefault(Translation $record, ?Translation $defaultTranslation): ?array
    {
        if (! $defaultTranslation instanceof Translation || $defaultTranslation->is($record)) {
            return [];
        }

        $changedFields = ResolveChangedSourceFieldsAction::run($record, $defaultTranslation);

        if ($changedFields !== null) {
            return $changedFields;
        }

        $defaultUpdatedAt = $defaultTranslation->getAttribute('updated_at');
        $recordUpdatedAt = $record->getAttribute('updated_at');

        if (! $defaultUpdatedAt instanceof DateTimeInterface || ! $recordUpdatedAt instanceof DateTimeInterface) {
            return [];
        }

        return $defaultUpdatedAt > $recordUpdatedAt ? null : [];
    }

    /** @param  list<string>|null  $outdatedFields */
    private function outdatedTooltip(?array $outdatedFields): string
    {
        if ($outdatedFields === null) {
            return (string) __('capell-admin::generic.translation_outdated_info');
        }

        $labels = array_map($this->fieldLabel(...), $outdatedFields);

        return (string) __('capell-admin::generic.translation_outdated_fields_info', ['fields' => implode(', ', $labels)]);
    }

    /**
     * A language added to a site starts as a clone of the default-language row
     * (see SetupSiteLanguageAction), so a byte-identical row is untranslated
     * rather than complete.
     *
     * @param  array<string, mixed>  $keys
     */
    private function mirrorsDefault(Translation $record, Translation $defaultTranslation, array $keys): bool
    {
        if ($defaultTranslation->is($record)) {
            return false;
        }

        $defaultAttributes = $defaultTranslation->getAttributes();
        $recordAttributes = $record->getAttributes();

        $compared = 0;

        foreach (array_keys($keys) as $key) {
            if (! array_key_exists($key, $defaultAttributes)) {
                continue;
            }

            if (! array_key_exists($key, $recordAttributes)) {
                continue;
            }

            if ($defaultAttributes[$key] !== $recordAttributes[$key]) {
                return false;
            }

            $compared++;
        }

        return $compared > 0;
    }

    private function getMinItemsClosure(): Closure
    {
        return function (self $component, ?Model $record): int {
            $requiredTranslations = null;
            if ($record instanceof Model && $record->relationLoaded('blueprint')) {
                $related = $record->getRelation('blueprint');
                if ($related instanceof Blueprint) {
                    $admin = $related->getAttribute('admin');
                    $requiredTranslations = is_array($admin) ? ($admin['require_translations'] ?? null) : null;
                }
            } else {
                $rawState = RawState::array($component->getRootContainer()->getRawState());
                $type = CapellCoreHelper::getBlueprint(typeId: $rawState['blueprint_id'] ?? null);
                if ($type instanceof Blueprint) {
                    $admin = $type->getAttribute('admin');
                    $requiredTranslations = is_array($admin) ? ($admin['require_translations'] ?? null) : null;
                }
            }

            if (is_array($requiredTranslations) && $requiredTranslations !== []) {
                $rawState = RawState::array($component->getRootContainer()->getRawState());
                $siteId = $rawState['site_id'] ?? null;
                $site = SiteAccess::current()->site($siteId, true);
                if (! $site instanceof Site) {
                    return 0;
                }

                $siteAdmin = $site->getAttribute('admin');
                $siteRequired = is_array($siteAdmin) ? ($siteAdmin['require_translations'] ?? null) : null;
                if (is_array($siteRequired) && $siteRequired !== []) {
                    return count($siteRequired);
                }
            }

            return 0;
        };
    }

    private function getRulesClosure(): Closure
    {
        return fn (?Model $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
            $requiredLanguages = $this->resolveRequiredLanguages($record);

            if ($requiredLanguages->isEmpty()) {
                return;
            }

            $providedLanguageIds = array_map(
                fn (array $item): ?int => $item['language_id'] ?? null,
                is_array($value) ? $value : [],
            );

            $requiredLanguageIds = $requiredLanguages->pluck('id')->toArray();

            $missingLanguageIds = array_diff($requiredLanguageIds, $providedLanguageIds);

            if ($missingLanguageIds !== []) {
                $missingLanguages = $requiredLanguages->whereIn('id', $missingLanguageIds);
                $missingLanguageNames = $missingLanguages->pluck('name')->toArray();
                $fail(__('capell-admin::message.required_translation_languages_missing', [
                    'languages' => implode(', ', $missingLanguageNames),
                ]));
            }
        };
    }

    /**
     * The languages this kind of page must be written in, as the site names them.
     *
     * @return Collection<int, Language>
     */
    private function resolveRequiredLanguages(?Model $record): Collection
    {
        $typeAdmin = $this->resolveTypeRecord($record)?->getAttribute('admin');

        if (! is_array($typeAdmin) || ! (bool) ($typeAdmin['require_translations'] ?? false)) {
            return new Collection;
        }

        $rawState = RawState::array($this->getRootContainer()->getRawState());
        $siteAdmin = SiteAccess::current()->site($rawState['site_id'] ?? null, true)?->getAttribute('admin');
        $codes = is_array($siteAdmin) ? ($siteAdmin['require_translations'] ?? null) : null;

        return is_array($codes) && $codes !== [] ? CapellCoreHelper::languagesByCodes($codes) : new Collection;
    }

    private function getCreateItemsClosure(): Closure
    {
        return function (self $component, ?array $state): array {
            $items = [];

            $selected = [];
            if (is_array($state)) {
                foreach ($state as $translation) {
                    if (isset($translation['language_id']) && is_numeric($translation['language_id'])) {
                        $selected[] = (int) $translation['language_id'];
                    }
                }
            }

            /** @var class-string<Language> $model */
            $model = Language::class;

            /** @var Builder<Language> $query */
            $query = $component->modifyCreateItemsQuery($model::query());

            $query->each(function (Language $language) use (&$items, $selected): void {
                if (in_array($language->id, $selected, true)) {
                    return;
                }

                $items[] = [
                    'id' => $language->id,
                    'label' => $language->name,
                    'icon' => $this->flagIcon($language),
                ];
            });

            return $items;
        };
    }

    /**
     * @param  Builder<Translation>  $query
     * @return Builder<Translation>
     */
    private function modifyTranslationsQuery(Builder $query): Builder
    {
        return $query
            ->with(['language'])
            ->select($query->getModel()->qualifyColumn('*'))
            ->join(TableName::resolve('languages'), $query->getModel()->qualifyColumn('language_id'), '=', TableName::resolve('languages') . '.id')
            ->whereNull(TableName::resolve('languages') . '.deleted_at')
            ->orderByDesc(TableName::resolve('languages') . '.default')
            ->orderBy(TableName::resolve('languages') . '.order')
            ->orderBy(TableName::resolve('languages') . '.name');
    }

    private function resolveTypeRecord(?Model $record): ?Blueprint
    {
        if ($record instanceof Blueprintable) {
            $record->loadMissing('blueprint');

            $type = $record->getRelation('blueprint');

            if ($type instanceof Blueprint) {
                return $type;
            }
        }

        $rawState = RawState::array($this->getRootContainer()->getRawState());
        $typeId = $rawState['blueprint_id'] ?? null;

        if (! $typeId) {
            return null;
        }

        return CapellCoreHelper::getBlueprint(typeId: $typeId);
    }

    private function resolveContentStructure(?Model $record): ?ContentStructure
    {
        $rawState = RawState::array($this->getRootContainer()->getRawState());
        $override = $rawState['content_structure_override'] ?? null;

        if (is_string($override) && $override !== '') {
            $contentStructure = ContentStructure::tryFrom($override);

            if ($contentStructure instanceof ContentStructure) {
                return $contentStructure;
            }
        }

        if ($record instanceof Page) {
            return $record->content_structure;
        }

        return $this->resolveTypeRecord($record)?->content_structure;
    }
}
