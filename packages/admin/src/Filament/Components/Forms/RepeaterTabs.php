<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Capell\Admin\Actions\TranslateTextAction;
use Capell\Admin\Enums\TranslationTabsOrientation;
use Capell\Admin\Filament\Components\Forms\Editor\RichEditor;
use Capell\Admin\Support\Editor\StoredHtml\StoredHtmlDocument;
use Capell\Admin\Support\Filament\RenderedStateBindings;
use Capell\Admin\Support\Pages\AutomaticPageAddress;
use Capell\Core\Models\Language;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Concerns\CanBeCompact;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\ExposedLivewireMethod;
use Filament\Support\Concerns\CanBeContained;
use Filament\Support\Concerns\HasExtraAlpineAttributes;
use Filament\Support\Enums\Size;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use Override;
use RuntimeException;

class RepeaterTabs extends Repeater
{
    use CanBeCompact;
    use CanBeContained;
    use HasExtraAlpineAttributes;

    public null|int|Closure $activeTab = null;

    /** @var array<int, mixed>|Closure */
    protected array|Closure $createItems = [];

    protected string|int|Closure|null $itemBadge = null;

    protected string|int|Closure|null $itemIcon = null;

    protected string|Closure|null $itemDirection = null;

    protected string|int|Closure|null $tabQueryStringKey = null;

    protected string $view = 'capell-admin::components.schemas.repeater-tabs';

    private bool $syncActiveTab = false;

    private ?Closure $beforeAddAction = null;

    private Closure|bool $minimal = false;

    private TranslationTabsOrientation|Closure|null $orientation = null;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->setupActiveTabAfterStateHydrated()
            ->registerActions([
                fn (self $component): Action => $component->getAddAllAction(),
                fn (self $component): Action => $component->translateAction(),
                fn (self $component): Action => $component->cloneItemAction(),
                fn (self $component): Action => $component->deleteItemAction(),
            ]);
    }

    /**
     * @return array<Schema>
     */
    #[Override]
    public function getItems(): array
    {
        $items = parent::getItems();

        // A shared-state projection can reload rows without another editor's empty field paths.
        // Complete only missing bindings; stored metadata and existing form values stay intact.
        foreach ($items as $item) {
            RenderedStateBindings::complete($item);
        }

        return $items;
    }

    public function setupActiveTabAfterStateHydrated(): self
    {
        $afterStateHydrated = $this->getAfterStateHydrated();

        return $this->afterStateHydrated(function (RepeaterTabs $component) use ($afterStateHydrated): void {
            if ($afterStateHydrated instanceof Closure) {
                $component->evaluate($afterStateHydrated);
            }

            $livewire = $component->getLivewire();

            data_set($livewire, $component->getActiveTabStatePath(), $component->getActiveTab());
        });
    }

    /**
     * @param  array<int, mixed>|Closure|null  $items
     */
    public function createItems(array|Closure|null $items): static
    {
        $this->createItems = $items ?? [];

        return $this;
    }

    /**
     * @return array<int, mixed>
     */
    public function getCreateItems(): array
    {
        return (array) $this->evaluate($this->createItems);
    }

    /** @param array<string, mixed> $item */
    public function getCreateItemIcon(array $item): mixed
    {
        $icon = $item['icon'] ?? null;

        return is_string($icon) && str_starts_with($icon, 'flag-') ? null : $icon;
    }

    #[Override]
    public function getItemLabel(string $key, ?int $index = null): string|Htmlable|null
    {
        $schema = $this->getChildSchema($key);
        throw_if(! $schema instanceof Schema, RuntimeException::class, 'Repeater tab child schema could not be resolved.');

        // Labels must not dehydrate sibling editors: a mode switch can replace
        // their state before the old editor schema is rebuilt.
        return $this->evaluate($this->itemLabel, [
            'container' => $schema,
            'item' => $schema,
            'key' => $key,
            'schema' => $schema,
            'state' => $schema->getRawState(),
            'uuid' => $key,
            'index' => $index,
        ]);
    }

    /**
     * @return array{badge: mixed, badgeColor: mixed, badgeTooltip: ?string, missing: list<string>, icon: ?string, isFlagIcon: bool, label: mixed}
     */
    public function getTabPresentation(string|int $itemKey): array
    {
        $badge = $this->getItemBadge($itemKey);
        $badgeColor = null;
        $badgeTooltip = null;
        $missing = [];

        if (is_array($badge)) {
            $missing = array_values(array_filter((array) ($badge['missing'] ?? []), is_string(...)));
            $badgeColor = $badge['color'] ?? null;
            $tooltip = $badge['tooltip'] ?? null;
            $badgeTooltip = is_string($tooltip) ? $tooltip : null;
            $badge = $badge['label'];
        }

        $icon = $this->getItemIcon($itemKey);

        return [
            'badge' => $badge,
            'badgeColor' => $badgeColor,
            'badgeTooltip' => $badgeTooltip,
            'missing' => $missing,
            'icon' => $icon,
            'isFlagIcon' => is_string($icon) && str_starts_with($icon, 'flag-'),
            'label' => $this->getItemLabel((string) $itemKey),
        ];
    }

    /** A button beside the notice of one tab, for what that notice asks for. */
    public function getTabAction(string|int $itemKey): ?Action
    {
        return null;
    }

    /**
     * Tabs that are expected and not there yet, offered under the others.
     *
     * @return array<array-key, array<string, mixed>>
     */
    public function getMissingItems(): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function resolveAddActionData(array $arguments): array
    {
        if ($arguments !== []) {
            return $arguments;
        }

        $requestLanguageId = request()->query('language_id');

        if ($this->canCreateLanguage($requestLanguageId)) {
            return [
                'language_id' => (int) $requestLanguageId,
            ];
        }

        $createItems = $this->getCreateItems();

        if (count($createItems) !== 1) {
            return [];
        }

        $languageId = $createItems[array_key_first($createItems)]['id'] ?? null;

        if (! is_int($languageId) && (! is_string($languageId) || ! is_numeric($languageId))) {
            return [];
        }

        return [
            'language_id' => (int) $languageId,
        ];
    }

    /**
     * What a new tab starts with besides its language.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function withStartingValues(array $data): array
    {
        return $data;
    }

    public function getParentComponent(): ?Component
    {
        return $this->getContainer()->getParentComponent();
    }

    public function syncActiveTabWithServer(bool $condition = true): static
    {
        $this->syncActiveTab = $condition;

        return $this;
    }

    public function isActiveTabSyncedWithServer(): bool
    {
        return $this->syncActiveTab;
    }

    public function activeTab(int|Closure $activeTab): static
    {
        $this->activeTab = $activeTab;

        return $this;
    }

    public function beforeAddAction(Closure $beforeAddAction): static
    {
        $this->beforeAddAction = $beforeAddAction;

        return $this;
    }

    public function getDefaultTab(): ?int
    {
        if ($this->isTabPersistedInQueryString()) {
            $queryStringTab = request()->query($this->getTabQueryStringKey());

            $index = 0;
            foreach (array_keys($this->getChildSchemas()) as $uuid) {
                $index++;
                if ($uuid !== $queryStringTab) {
                    continue;
                }

                return $index;
            }
        }

        return 1;
    }

    public function getActiveTab(): int
    {
        if ($this->activeTab === null) {
            $this->activeTab = $this->getDefaultTab();
        }

        $livewireState = get_object_vars($this->getLivewire());
        $statePath = $this->getActiveTabStatePath();
        $root = explode('.', $this->getStatePath() ?? '', 2)[0];

        // Missing state must not invoke Filament's dynamic action/schema lookup while a modal is mounting.
        $activeTab = data_get($livewireState, $statePath);
        $selected = $activeTab ?? $this->evaluate($this->activeTab);
        $state = isset($livewireState[$root]) ? (array) $this->getState() : [];

        return max(1, min((int) $selected, max(1, count($state))));
    }

    public function getActiveTabStatePath(): string
    {
        $containerStatePath = $this->getContainer()->getStatePath();

        return filled($containerStatePath) ? $containerStatePath . '.activeTab' : 'activeTab';
    }

    #[Override]
    public function getAddAction(): Action
    {
        $action = parent::getAddAction()
            ->label(fn (array $arguments): string => $arguments['label'] ?? __('capell-admin::generic.add_tab'))
            ->visible(fn (): bool => $this->isAddable())
            ->color('gray')
            ->groupedIcon(fn (array $arguments): string => $arguments['icon'] ?? 'heroicon-s-plus')
            ->size(Size::Small)
            ->action(function (RepeaterTabs $component, array $arguments): void {
                $data = $component->withStartingValues($component->resolveAddActionData($arguments));

                $state = (array) $component->getState();

                if ($component->callBeforeAddAction($state, $data) === false) {
                    return;
                }

                $statePath = $component->getStatePath();

                $livewire = $component->getLivewire();

                $newUuid = $component->generateUuid();

                $state[$newUuid] = $data;

                $tabId = count($state);

                $component->state($state);

                $childContainer = $component->getChildSchema($newUuid ?? array_key_last($state));
                throw_if(! $childContainer instanceof Schema, RuntimeException::class, 'Repeater tab child schema could not be resolved.');

                $childContainer->fill();

                if ($data !== []) {
                    $childContainer->fill($data);
                    $component->writeGivenText($childContainer, $arguments);
                }

                $component->collapsed(false, shouldMakeComponentCollapsible: false);

                data_set($livewire, $component->getActiveTabStatePath(), $tabId);
                $livewire->dispatch('refresh-tabs', tabId: $tabId, statePath: $statePath);

                $component->callAfterStateUpdated();
            });

        if ($this->modifyAddActionUsing instanceof Closure) {
            return $this->evaluate($this->modifyAddActionUsing, [
                'action' => $action,
            ]) ?? $action;
        }

        return $action;
    }

    public function getAddAllAction(): Action
    {
        $action = Action::make('add-all')
            ->label(__('capell-admin::button.all_languages'))
            ->visible(
                fn (RepeaterTabs $component): bool => $component->isAddable()
                    && count($component->getCreateItems()) > 1,
            )
            ->color('gray')
            ->grouped()
            ->groupedIcon(fn (array $arguments): string => $arguments['icon'] ?? 'heroicon-s-plus')
            ->size(Size::Small)
            ->action(function (RepeaterTabs $component): void {
                $languages = $component->getCreateItems();

                $state = (array) $component->getState();
                $statePath = $component->getStatePath();
                $livewire = $component->getLivewire();

                foreach ($languages as $language) {
                    $data = $component->withStartingValues([
                        'language_id' => $language['id'],
                    ]);

                    if ($component->callBeforeAddAction($state, $data) === false) {
                        return;
                    }

                    $newUuid = $component->generateUuid();

                    $state[$newUuid] = $data;

                    $component->state($state);

                    $childContainer = $component->getChildSchema($newUuid ?? array_key_last($state));
                    throw_if(! $childContainer instanceof Schema, RuntimeException::class, 'Repeater tab child schema could not be resolved.');

                    $childContainer->fill();

                    $childContainer->fill($data);

                    $state = $component->getState();
                }

                $component->collapsed(false, shouldMakeComponentCollapsible: false);

                data_set($livewire, $component->getActiveTabStatePath(), 1);
                $livewire->dispatch('refresh-tabs', tabId: 1, statePath: $statePath);

                $component->callAfterStateUpdated();
            });

        if ($this->modifyAddActionUsing instanceof Closure) {
            return $this->evaluate($this->modifyAddActionUsing, [
                'action' => $action,
            ]) ?? $action;
        }

        return $action;
    }

    public function getItemBadge(string|int $uuid): mixed
    {
        $childSchema = $this->getChildSchema($uuid);
        throw_if(! $childSchema instanceof Schema, RuntimeException::class, 'Repeater tab child schema could not be resolved.');

        return $this->evaluate($this->itemBadge, [
            'container' => $childSchema,
            'item' => $childSchema,
            'schema' => $childSchema,
            'state' => $childSchema->getRawState(),
            'uuid' => $uuid,
        ]);
    }

    /** The writing direction of one item's fields, or null to inherit the page's. */
    public function getItemDirection(string|int $uuid): ?string
    {
        $direction = $this->evaluate($this->itemDirection, ['uuid' => $uuid]);

        return in_array($direction, ['ltr', 'rtl'], true) ? $direction : null;
    }

    public function getItemIcon(string|int $uuid): ?string
    {
        $childSchema = $this->getChildSchema($uuid);
        throw_if(! $childSchema instanceof Schema, RuntimeException::class, 'Repeater tab child schema could not be resolved.');

        return $this->evaluate($this->itemIcon, [
            'state' => $childSchema->getRawState(),
            'uuid' => $uuid,
        ]);
    }

    public function getTabQueryStringKey(): ?string
    {
        return $this->evaluate($this->tabQueryStringKey);
    }

    #[Override]
    public function getView(): string
    {
        if ($this->isMinimal()) {
            return 'capell-admin::components.schemas.repeater-tabs-minimal';
        }

        return parent::getView();
    }

    public function isMinimal(): bool
    {
        return $this->evaluate($this->minimal);
    }

    public function isTabPersistedInQueryString(): bool
    {
        return filled($this->getTabQueryStringKey());
    }

    public function itemBadge(string|int|Closure|null $badge): static
    {
        $this->itemBadge = $badge;

        return $this;
    }

    public function itemDirection(string|Closure|null $direction): static
    {
        $this->itemDirection = $direction;

        return $this;
    }

    public function itemIcon(string|int|Closure|null $icon): static
    {
        $this->itemIcon = $icon;

        return $this;
    }

    public function orientation(TranslationTabsOrientation|Closure|null $orientation): static
    {
        $this->orientation = $orientation;

        return $this;
    }

    public function verticalTabs(bool $condition = true): static
    {
        return $this->orientation($condition ? TranslationTabsOrientation::Vertical : TranslationTabsOrientation::Horizontal);
    }

    public function getOrientation(): TranslationTabsOrientation
    {
        $orientation = $this->evaluate($this->orientation);

        if (is_string($orientation)) {
            $orientation = TranslationTabsOrientation::tryFrom($orientation);
        }

        return $orientation instanceof TranslationTabsOrientation ? $orientation : TranslationTabsOrientation::Horizontal;
    }

    public function isVertical(): bool
    {
        return $this->getOrientation()->isVertical();
    }

    public function minimal(bool|Closure $minimal): static
    {
        $this->minimal = $minimal;

        return $this;
    }

    public function persistTabInQueryString(string|int|Closure|null $key = 'tab'): static
    {
        $this->tabQueryStringKey = $key;

        return $this;
    }

    /**
     * @param  array<int, mixed>|Closure  $tabs
     */
    public function tabs(array|Closure $tabs): static
    {
        $this->childComponents($tabs);

        return $this;
    }

    #[ExposedLivewireMethod]
    public function cloneRepeaterTab(?int $tab = null, ?int $languageId = null): void
    {
        $livewire = $this->getLivewire();
        $state = $this->getState();
        $statePath = $this->getStatePath();

        $stateKeys = array_keys($state);
        $statePosition = $tab - 1;
        $uuidToDuplicate = $stateKeys[$statePosition];

        $data = data_get($livewire, sprintf('%s.%s', $statePath, $uuidToDuplicate));
        if ($languageId !== null && $languageId !== 0) {
            $data['language_id'] = $languageId;
        }

        $newUuid = (string) Str::uuid();

        $state[$newUuid] = $data;

        $newTab = count($state);

        $this->state($state);

        $this->getChildSchemas()[$newUuid]->fill();

        if ($data !== []) {
            $this->getChildSchemas()[$newUuid]->fill($data);
        }

        $this->collapsed(false, shouldMakeComponentCollapsible: false);

        $this->callAfterStateUpdated();

        // Activate next tab
        data_set($livewire, $this->getActiveTabStatePath(), $newTab);
        $livewire->dispatch('refresh-tabs', tabId: $newTab, statePath: $statePath);
    }

    #[ExposedLivewireMethod]
    public function deleteRepeaterTab(?int $tab = null): void
    {
        $livewire = $this->getLivewire();
        $state = $this->getState();
        $statePath = $this->getStatePath();

        $stateKeys = array_keys($state);
        $statePosition = $tab - 1;

        unset($state[$stateKeys[$statePosition]]);

        $tabId = isset($stateKeys[$statePosition + 1]) ? $statePosition + 1 : count($state);

        $this->state($state);

        $this->callAfterStateUpdated();

        data_set($livewire, $this->getActiveTabStatePath(), max(1, $tabId));
        $livewire->dispatch('refresh-tabs', tabId: $tabId, statePath: $statePath);
    }

    /**
     * The auto-translate button wraps tanmuhittin/laravel-google-translate, which only
     * reaches a real translation API when one of its keys is configured. Without a key
     * the package falls back to an unauthenticated scraper that fails at request time,
     * so the button is disabled rather than left to error on click.
     */
    public function hasTranslationApiCredentials(): bool
    {
        $config = config('laravel_google_translate');

        if (! is_array($config)) {
            return false;
        }

        foreach (['google_translate_api_key', 'yandex_translate_api_key', 'custom_api_translator'] as $key) {
            $value = $config[$key] ?? null;

            if (is_string($value) && $value !== '') {
                return true;
            }
        }

        return false;
    }

    public function translateAction(): Action
    {
        $hasCredentials = $this->hasTranslationApiCredentials();

        return Action::make('translate')
            ->label(__('capell-admin::button.auto_translate'))
            ->tooltip(__($hasCredentials ? 'capell-admin::generic.auto_translate_info' : 'capell-admin::generic.auto_translate_unavailable_info'))
            ->color('gray')
            ->icon('heroicon-o-sparkles')
            ->size(Size::Small)
            ->requiresConfirmation()
            ->grouped()
            ->disabled(! $hasCredentials)
            ->visible(config('capell-admin.auto_translate_language_text', true))
            ->modalHeading(__('capell-admin::generic.auto_translate'))
            ->modalDescription(__('capell-admin::generic.auto_translate_confirm'))
            ->action(function (RepeaterTabs $component): void {
                $statePath = $component->getStatePath();
                $livewire = $component->getLivewire();
                $tab = $component->getActiveTab();

                $state = $component->getState();

                $stateKeys = array_keys($state);
                $statePosition = $tab - 1;
                $currentTab = $stateKeys[$statePosition];

                $currentData = $state[$currentTab];

                $currentLanguage = Language::query()->find($currentData['language_id'] ?? null);

                if (! $currentLanguage instanceof Language) {
                    return;
                }

                $currentLocale = $currentLanguage->code;

                foreach ($state as $uuid => $data) {
                    if ($uuid === $currentTab) {
                        continue;
                    }

                    $language = Language::query()->find($data['language_id'] ?? null);

                    if (! $language instanceof Language) {
                        continue;
                    }

                    $locale = $language->code;

                    foreach ($currentData as $name => $value) {
                        if ($name === 'language_id') {
                            continue;
                        }

                        if ($value === null) {
                            continue;
                        }

                        if ($value === '') {
                            continue;
                        }

                        if (is_array($value) && $value === []) {
                            continue;
                        }

                        if (is_array($value)) {
                            foreach ($value as $key => $meta) {
                                if (! is_string($meta)) {
                                    continue;
                                }

                                $data[$name][$key] = TranslateTextAction::run($meta, $locale, $currentLocale);
                            }

                            continue;
                        }

                        if (! is_string($value)) {
                            continue;
                        }

                        $data[$name] = TranslateTextAction::run($value, $locale, $currentLocale);
                    }

                    if ((! isset($data['meta']['slug']) || blank($data['meta']['slug'])) && isset($data['title']) && $data['title'] !== '') {
                        $data['meta']['slug'] = AutomaticPageAddress::make([$data['title'], $currentData['title'] ?? null], $language->id);
                    }

                    $state[$uuid] = $data;
                }

                $component->state($state);

                $component->callAfterStateUpdated();

                $livewire->dispatch('repeater::translate', statePath: $statePath, tab: $tab);
            });
    }

    public function cloneItemAction(): Action
    {
        return Action::make('cloneItem')
            ->label(__('capell-admin::button.clone'))
            ->color('gray')
            ->grouped()
            ->livewireClickHandlerEnabled(false)
            ->alpineClickHandler(
                function (array $arguments): string {
                    $languageId = $arguments['language_id'] ?? 'null';

                    return <<<JS
                \$wire.callSchemaComponentMethod(
                    '{$arguments['key']}',
                    'cloneRepeaterTab',
                    {
                        tab: tab,
                        languageId : {$languageId},
                    },
                )
                JS;
                },
            );
    }

    public function deleteItemAction(): Action
    {
        return Action::make('deleteItem')
            ->label(__('filament-forms::components.repeater.actions.delete.label'))
            ->icon('heroicon-m-trash')
            ->livewireClickHandlerEnabled(false)
            ->grouped()
            ->color('danger')
            ->alpineClickHandler(
                fn (array $arguments): string => <<<JS
                \$wire.callSchemaComponentMethod(
                    '{$arguments['key']}',
                    'deleteRepeaterTab',
                    {
                        tab: tab
                    },
                )
                JS
            );
    }

    public function getAfterStateHydrated(): ?Closure
    {
        return $this->afterStateHydrated;
    }

    /**
     * What an action is asked to add says which tab to make. Text that comes with it was not loaded from the
     * store, so a text box that takes it writes it by the rules of the editor.
     *
     * @param  array<array-key, mixed>  $given
     */
    protected function writeGivenText(Schema $item, array $given): void
    {
        $notes = StoredHtmlDocument::notesIn($given);
        $prefix = $item->getStatePath() . '.';

        foreach ($item->getFlatFields(withHidden: true) as $field) {
            $name = Str::before(Str::after((string) $field->getStatePath(), $prefix), '.');
            $document = $field instanceof RichEditor && array_key_exists($name, $given) ? $field->getRawState() : null;

            if (is_array($document)) {
                $field->rawState(StoredHtmlDocument::withOnlyNotes($document, $notes));
            }
        }
    }

    private function canCreateLanguage(mixed $languageId): bool
    {
        if (! is_int($languageId) && (! is_string($languageId) || ! is_numeric($languageId))) {
            return false;
        }

        return collect($this->getCreateItems())
            ->contains(fn (mixed $item): bool => is_array($item) && (int) ($item['id'] ?? 0) === (int) $languageId);
    }

    /**
     * @param  array<int|string, mixed>  $state
     * @param  array<string, mixed>  $data
     */
    private function callBeforeAddAction(array $state, array $data): bool
    {
        if (! $this->beforeAddAction instanceof Closure) {
            return true;
        }

        return $this->evaluate($this->beforeAddAction, [
            'data' => $data,
            'state' => $state,
        ]);
    }
}
