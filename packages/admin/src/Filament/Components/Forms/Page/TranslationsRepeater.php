<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Page;

use Capell\Admin\Actions\Pages\ResolvePageCreationSiteAction;
use Capell\Admin\Actions\Pages\ResolvePageJourneyLanguageAction;
use Capell\Admin\Filament\Components\Forms\TranslatedFields;
use Capell\Admin\Filament\Components\Forms\TranslationsRepeater as BaseTranslationsRepeater;
use Capell\Admin\Support\Filament\RawState;
use Capell\Admin\Support\Filament\WrittenContent;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\CapellCoreHelper;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Slug\HomePageAddress;
use Capell\Core\Support\TableName;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Override;
use Throwable;

class TranslationsRepeater extends BaseTranslationsRepeater
{
    /** @var array<string, list<int>> By site and page type, which the form may change. */
    private array $requiredLanguageIds = [];

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->relationship(
            name: 'translations',
            modifyQueryUsing: fn (Builder $query): Builder => $query
                ->with(['language', 'pageUrl.siteDomain'])
                ->select($query->getModel()->qualifyColumn('*'))
                ->join(TableName::resolve('languages'), $query->getModel()->qualifyColumn('language_id'), '=', TableName::resolve('languages') . '.id')
                ->whereNull(TableName::resolve('languages') . '.deleted_at')
                ->orderByDesc('default')
                ->orderBy(TableName::resolve('languages') . '.order')
                ->orderBy(TableName::resolve('languages') . '.name'),
        )
            ->setupActiveTabAfterStateHydrated()
            ->mutateRelationshipDataBeforeCreateUsing(function (array $data): array {
                if (is_array($data['meta'] ?? null)) {
                    $data['meta'] = array_filter($data['meta'], fn (mixed $value): bool => $value !== null);
                }

                return $data;
            })
            ->syncActiveTabWithServer()
            ->required()
            ->helperText(function (): ?string {
                $languageId = request()->query('language_id');
                if (! is_int($languageId) && ! is_string($languageId)) {
                    return null;
                }

                foreach ($this->getState() ?? [] as $row) {
                    if ((string) ($row['language_id'] ?? '') === (string) $languageId) {
                        return (string) __('capell-admin::page_journey.selected_language');
                    }
                }

                return (string) __('capell-admin::page_journey.missing_translation');
            })
            ->persistTabInQueryString()
            ->default(static function (Get $get, ?Model $record): array {
                $rows = [];

                foreach (self::startingLanguageIds($get('site_id'), $record) as $languageId) {
                    $rows[$languageId] = ['language_id' => $languageId];
                }

                return $rows;
            })
            ->minItems(1)
            ->collapsed(function (Schema $schema, ?Pageable $record): bool {
                $languages = CapellCoreHelper::getSiteLanguagesForRecord($record);

                $state = RawState::array($schema->getRawState());

                /** @var Language|null $language */
                $language = $languages->firstWhere('id', $state['language_id'] ?? null);

                if ($language instanceof Language) {
                    return ! $language->default;
                }

                return false;
            })
            ->addable(function (?Pageable $record, ?array $state, self $component): bool {
                $rootState = RawState::array($component->getRootContainer()->getRawState());
                $siteId = $rootState['site_id'] ?? null;
                $languages = CapellCoreHelper::getSiteLanguagesForRecord($record, $siteId);

                if ($state !== null && $languages->count() <= 1 && count($state) >= $languages->count()) {
                    return false;
                }

                $parentComponent = $component->getParentComponent();
                $rootContainer = $component->getContainer()->isRoot() || ! $parentComponent instanceof Component
                    ? $component->getContainer()
                    : $parentComponent->getContainer();

                $formData = RawState::array($rootContainer->getRawState());

                $translations = is_array($formData['translations'] ?? null) ? $formData['translations'] : [];

                $selected = [];
                foreach ($translations as $translation) {
                    if (! is_array($translation)) {
                        continue;
                    }

                    $selected[] = (int) $translation['language_id'];
                }

                $languageIds = $languages->pluck('id')->toArray();

                /** @var class-string<Language> $model */
                $model = Language::class;

                return $model::query()
                    ->when($selected, fn (Builder $query): Builder => $query->whereNotIn('id', $selected))
                    ->when($languageIds, fn (Builder $query): Builder => $query->whereIn('id', $languageIds))
                    ->exists();
            })
            ->addAction(fn (Action $action): Action => $action->color('primary')->icon('heroicon-m-plus'))
            ->addActionLabel(__('capell-admin::button.add_translation'))
            ->beforeAddAction(function (Action $action, array $data, array $state): bool {
                $languageId = (int) ($data['language_id'] ?? null);

                if ($languageId === 0) {
                    Notification::make('page_language_required')
                        ->warning()
                        ->title(__('capell-admin::message.page_language_required'))
                        ->send();

                    $action->halt();
                }

                $matchingData = collect($state)
                    ->filter(fn (array $item): bool => (int) $item['language_id'] === $languageId)
                    ->first();

                return ! $matchingData;
            })
            ->cloneable(fn (): bool => true)
            ->itemLabel(function (self $component, string $uuid, array $state, ?Pageable $record): string {
                $rootState = RawState::array($component->getRootContainer()->getRawState());
                $siteId = $rootState['site_id'] ?? null;
                $languages = CapellCoreHelper::getSiteLanguagesForRecord($record, $siteId);
                /** @var Language|null $language */
                $language = $languages->firstWhere('id', $state['language_id'] ?? null);

                if ($language instanceof Language) {
                    return $language->name;
                }

                return __('capell-admin::generic.tab');

            });
    }

    /**
     * Whether the language a field belongs to needs a title and address: somebody wrote something in it, it
     * is on the page already, or it is one the site requires. With nothing written yet, the open tab does.
     */
    public static function requiresTitleFor(Component $component): bool
    {
        $path = (string) $component->getStatePath();

        for ($parent = $component->getContainer()->getParentComponent(); $parent instanceof Component; $parent = $parent->getContainer()->getParentComponent()) {
            if ($parent instanceof self) {
                return $parent->requiresTitle(Str::before(Str::after($path, $parent->getStatePath() . '.'), '.'));
            }
        }

        return true;
    }

    /** The repeater in a page form, wherever the form shows it. */
    public static function inForm(?Schema $form): ?self
    {
        $repeater = $form?->getComponent(fn (Component $component): bool => $component instanceof self, withActions: false, withHidden: true);

        return $repeater instanceof self ? $repeater : null;
    }

    /**
     * The form's data without the languages nobody wrote, for what reads the submitted translations.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withoutUnwritten(?Schema $form, array $data): array
    {
        $repeater = self::inForm($form);

        if ($repeater instanceof self && is_array($data['translations'] ?? null)) {
            $data['translations'] = $repeater->written($data['translations']);
        }

        return $data;
    }

    /**
     * A language nobody wrote is not saved, so it gets no public address.
     */
    #[Override]
    public function saveToRelationship(): void
    {
        $state = RawState::array($this->getRawState());
        $written = $this->written($state);

        if (count($written) === count($state)) {
            parent::saveToRelationship();

            return;
        }

        $this->state($written);

        try {
            parent::saveToRelationship();
        } catch (Throwable $throwable) {
            $this->state($state);

            throw $throwable;
        }
    }

    public function requiresTitle(string $key): bool
    {
        $state = RawState::array($this->getRawState());

        if (! $this->isUnwritten($key, $state[$key] ?? null)) {
            return true;
        }

        return array_all($state, fn (mixed $row, int|string $rowKey): bool => $this->isUnwritten($rowKey, $row))
            && $key === (string) (array_keys($state)[$this->getActiveTab() - 1] ?? '');
    }

    /** The home page starts with the start of the new language's address, and no title changes that. */
    #[Override]
    public function withStartingValues(array $data): array
    {
        $page = $this->getRecord();
        $languageId = $data['language_id'] ?? null;

        if (! $page instanceof Page || ! is_numeric($languageId) || ! HomePageAddress::isFor($page, (int) $languageId)) {
            return $data;
        }

        return [...$data, 'meta' => ['slug' => HomePageAddress::SLUG], 'slug_auto_update_disabled' => true];
    }

    #[Override]
    public function getDefaultTab(): ?int
    {
        $requestedTab = request()->query($this->getTabQueryStringKey());
        if (is_string($requestedTab) && array_key_exists($requestedTab, $this->getChildSchemas())) {
            return parent::getDefaultTab();
        }

        $state = RawState::array($this->getRootContainer()->getRawState());
        $record = $this->getRecord();
        $siteId = $state['site_id'] ?? ($record instanceof Page ? $record->site_id : null);
        $language = ResolvePageJourneyLanguageAction::run(is_numeric($siteId) ? (int) $siteId : null, request()->query('language_id'));
        $index = 0;
        foreach ($this->getState() ?? [] as $row) {
            $index++;
            if ($language !== null && (int) ($row['language_id'] ?? 0) === $language->id) {
                return $index;
            }
        }

        return parent::getDefaultTab();
    }

    /** On a saved page, the languages of its site that the page does not have. */
    #[Override]
    public function getMissingItems(): array
    {
        return $this->getRecord() instanceof Model && $this->isAddable() ? array_values($this->getCreateItems()) : [];
    }

    /**
     * @param  Builder<Language>  $query
     * @return Builder<Language>
     */
    #[Override]
    protected function modifyCreateItemsQuery(Builder $query): Builder
    {
        parent::modifyCreateItemsQuery($query);

        $rootState = RawState::array($this->getRootContainer()->getRawState());
        $siteId = $rootState['site_id'] ?? null;

        if (in_array($siteId, [null, 0, ''], true)) {
            return $query;
        }

        /** @var class-string<Site> $model */
        $model = Site::class;

        /** @var Site $site */
        $site = SiteAccess::current()->query($model)
            ->with('translations:id,language_id,translatable_type,translatable_id')
            ->find($siteId, ['id']);

        $ids = $site->translations->pluck('language_id')->unique()->values()->toArray();

        return $query->whereIn('id', $ids);
    }

    /**
     * A new page starts with the languages of its site. The site field may not have its value yet, so the site the form
     * is about to choose counts then.
     *
     * @return array<int, int>
     */
    private static function startingLanguageIds(mixed $siteId, ?Model $record): array
    {
        $siteId = is_numeric($siteId) ? (int) $siteId : null;
        $siteId ??= $record instanceof Page ? $record->site_id : ResolvePageCreationSiteAction::run()?->id;
        $languageIds = CapellCoreHelper::getSiteLanguagesForRecord($record instanceof Pageable ? $record : null, $siteId)
            ->map(static fn (Language $language): int => $language->id)
            ->all();

        // A site without words of its own still has its main language.
        $siteLanguageId = $siteId === null ? null : SiteAccess::current()->query(Site::class)->whereKey($siteId)->value('language_id');

        if (is_numeric($siteLanguageId) && ! in_array((int) $siteLanguageId, $languageIds, true)) {
            array_unshift($languageIds, (int) $siteLanguageId);
        }

        return $languageIds;
    }

    /**
     * The rows somebody wrote something in, or the open tab's when nobody wrote any.
     *
     * @param  array<array-key, mixed>  $rows
     * @return array<array-key, mixed>
     */
    private function written(array $rows): array
    {
        return array_filter($rows, fn (int|string $key): bool => $this->requiresTitle((string) $key), ARRAY_FILTER_USE_KEY);
    }

    private function isUnwritten(int|string $key, mixed $row): bool
    {
        if (! is_array($row) || filled($row['title'] ?? null) || $this->getCachedExistingRecords()->has($key) || $this->isRequiredLanguage($row['language_id'] ?? null)) {
            return false;
        }

        $words = Arr::except($row, ['title', 'language_id', 'slug_auto_update_disabled', 'is_slug_changed_manually']);

        // An address the title gave by itself, or the start of a language, is nobody's words.
        if (! (bool) ($row['slug_auto_update_disabled'] ?? false) || data_get($words, 'meta.slug') === HomePageAddress::SLUG) {
            Arr::forget($words, 'meta.slug');
        }

        if (! WrittenContent::isIn($words)) {
            return true;
        }

        foreach ($this->defaultsFor($key) as $path => $default) {
            if (data_get($words, $path) === $default) {
                Arr::forget($words, $path);
            }
        }

        return ! WrittenContent::isIn($words);
    }

    /**
     * What a new language's fields start with, by their path inside the translation.
     *
     * @return array<string, mixed>
     */
    private function defaultsFor(int|string $key): array
    {
        $prefix = $this->getStatePath() . '.' . $key . '.';
        $schemas = [
            $this->getChildSchemas()[$key] ?? null,
            ...array_map(static fn (TranslatedFields $fields): ?Schema => $fields->getChildSchema(), $this->translatedFieldsElsewhere()),
        ];
        $defaults = [];

        foreach (array_filter($schemas) as $schema) {
            foreach ($schema->getFlatFields(withHidden: true) as $field) {
                $path = (string) $field->getStatePath();

                if (str_starts_with($path, $prefix) && ($default = $field->getDefaultState()) !== null) {
                    $defaults[substr($path, strlen($prefix))] = $default;
                }
            }
        }

        return $defaults;
    }

    /** Some page types need a translation in each language the site names. */
    private function isRequiredLanguage(mixed $languageId): bool
    {
        $form = RawState::array($this->getRootContainer()->getRawState());
        $choice = json_encode([$form['site_id'] ?? null, $form['blueprint_id'] ?? null], JSON_THROW_ON_ERROR);
        $this->requiredLanguageIds[$choice] ??= $this->resolveRequiredLanguageIds();

        return is_numeric($languageId) && in_array((int) $languageId, $this->requiredLanguageIds[$choice], true);
    }
}
