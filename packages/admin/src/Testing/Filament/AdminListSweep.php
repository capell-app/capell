<?php

declare(strict_types=1);

namespace Capell\Admin\Testing\Filament;

use Capell\Admin\Enums\ActionOutcomeEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\PageRegistration;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\Column;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Component;
use Livewire\Features\SupportTesting\RequestBroker;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use LogicException;
use Throwable;

/**
 * Uses an admin list as a person would and reports every step that ends in an error.
 *
 * It opens the list with every column shown, sorts by each column offered as sortable, tries each
 * filter, searches, changes page and tab, saves each row action's form as it opens, checks that a
 * delete or restore that fails says why, and opens the edit screen of the records listed. Sign in and create the records first: a step that needs a
 * record is only tried on the records there are.
 *
 * Changes are sent as a browser sends them, with the widgets above the list in the same request.
 * Livewire's own test helper sends the list alone, which hides a widget that breaks on a change.
 *
 * Core and packages call it from their own tests with the lists their panels register.
 */
final class AdminListSweep
{
    /** Rows whose actions and edit screen are tried; enough for one of each kind of record in a list. */
    private const int ROWS = 5;

    /**
     * The list page of every resource, and every other page with a table, on every panel.
     *
     * @return list<class-string<Component&HasTable>>
     */
    public static function registeredLists(): array
    {
        $lists = [];

        foreach (Filament::getPanels() as $panel) {
            foreach ($panel->getResources() as $resource) {
                foreach ($resource::getPages() as $registration) {
                    if ($registration instanceof PageRegistration && is_subclass_of($registration->getPage(), ListRecords::class)) {
                        $lists[] = $registration->getPage();
                    }
                }
            }

            foreach ($panel->getPages() as $page) {
                if (is_subclass_of($page, HasTable::class) && is_subclass_of($page, Component::class)) {
                    $lists[] = $page;
                }
            }
        }

        return array_values(array_unique($lists));
    }

    /**
     * What went wrong on this list, by step. Empty when every step worked.
     *
     * @param  class-string<Component&HasTable>  $list
     * @return array<string, string>
     */
    public static function problems(string $list): array
    {
        $problems = [];
        $open = static fn (): Testable => Livewire::withoutLazyLoading()->test($list)->assertSuccessful();

        try {
            $page = $open();
            $page->toggleAllTableColumns()->assertSuccessful();
        } catch (Throwable $throwable) {
            return ['open with every column shown' => self::describe($throwable)];
        }

        $try = static function (string $step, Closure $attempt) use (&$problems): void {
            // MySQL and MariaDB end the test's transaction when the test makes a table, and then a step cannot be undone.
            $database = DB::connection()->getPdo();
            $reopened = DB::transactionLevel() > 0 && ! $database->inTransaction();
            if ($reopened) {
                $database->beginTransaction();
            }

            DB::beginTransaction();

            try {
                $problem = $attempt();
            } catch (Throwable $throwable) {
                $problem = self::describe($throwable);
            } finally {
                DB::rollBack();

                // Left as it was found: what the test does after the sweep is kept or undone as it was before it.
                if ($reopened && $database->inTransaction()) {
                    $database->rollBack();
                }
            }

            if (is_string($problem)) {
                $problems[$step] = $problem;
            }
        };

        self::tryQueries($page, $try);
        self::tryBrowserChanges($open, $try);
        self::tryRowActions($page, $open, $try);
        self::tryRefusals($page, $try);
        self::tryEditScreens($page, $try);

        return $problems;
    }

    /**
     * Sends a change on the page together with every widget on it that follows the page's state.
     *
     * @param  array<string, mixed>  $updates
     * @param  list<array{0: string, 1: list<mixed>}>  $calls
     */
    public static function sendAsBrowser(Testable $page, array $updates = [], array $calls = []): TestResponse
    {
        $components = [[
            'snapshot' => json_encode($page->__get('snapshot'), JSON_THROW_ON_ERROR),
            'updates' => $updates,
            'calls' => array_map(static fn (array $call): array => ['path' => '', 'method' => $call[0], 'params' => $call[1]], $calls),
        ]];

        preg_match_all('/wire:snapshot="([^"]+)"/', $page->html(), $matches);

        foreach ($matches[1] as $encoded) {
            $snapshot = html_entity_decode($encoded, ENT_QUOTES);
            $memo = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR)['memo'];

            if ($memo['id'] !== $page->id() && ($memo['props'] ?? []) !== []) {
                $components[] = ['snapshot' => $snapshot, 'updates' => [], 'calls' => []];
            }
        }

        try {
            return new RequestBroker(app())->temporarilyDisableExceptionHandlingAndMiddleware(
                static fn (RequestBroker $broker): TestResponse => $broker
                    ->addHeaders(['X-Livewire' => 'true'])
                    ->post(resolve('livewire')->getUpdateUri(), ['components' => $components]),
            );
        } finally {
            resolve('livewire')->flushState();
        }
    }

    /** @param  Closure(string, Closure(): mixed): void  $try */
    private static function tryQueries(Testable $page, Closure $try): void
    {
        $list = $page->instance();
        throw_unless($list instanceof HasTable, LogicException::class, 'Expected a page with a table.');

        foreach ($list->getTable()->getVisibleColumns() as $column) {
            if (! $column->isSortable()) {
                continue;
            }

            $try('sort by ' . $column->getName(), static function () use ($list, $column): void {
                self::query($list, ['tableSort' => $column->getName() . ':asc']);
            });
        }

        $unfiltered = data_get($list, 'tableFilters');
        $unfiltered = is_array($unfiltered) ? $unfiltered : [];

        foreach (self::filterStates($list) as $filter => $state) {
            $try('filter by ' . $filter, static function () use ($list, $unfiltered, $filter, $state): void {
                self::query($list, ['tableSort' => null, 'tableFilters' => [...$unfiltered, $filter => $state]]);
            });
        }

        self::query($list, ['tableSort' => null, 'tableFilters' => $unfiltered]);
    }

    /** @param  array<string, mixed>  $state */
    private static function query(HasTable $list, array $state): void
    {
        $target = $list;

        foreach ($state as $property => $value) {
            data_set($target, $property, $value);
        }

        if (method_exists($list, 'flushCachedTableRecords')) {
            $list->flushCachedTableRecords();
        }

        $list->getTableRecords();
    }

    /**
     * @param  Closure(): Testable  $open
     * @param  Closure(string, Closure(): mixed): void  $try
     */
    private static function tryBrowserChanges(Closure $open, Closure $try): void
    {
        $page = $open();
        $list = $page->instance();
        throw_unless($list instanceof HasTable, LogicException::class, 'Expected a page with a table.');
        $table = $list->getTable();
        $sortable = array_key_first(array_filter($table->getVisibleColumns(), static fn (Column $column): bool => $column->isSortable()));
        $changes = [];

        if ($table->isSearchable()) {
            $changes['search'] = [['tableSearch' => 'a'], []];
        }

        if ($sortable !== null) {
            $changes['sort'] = [['tableSort' => $sortable . ':asc'], []];
        }

        if ($table->isPaginated()) {
            $changes['change page'] = [[], [['gotoPage', [2, method_exists($list, 'getTablePaginationPageName') ? $list->getTablePaginationPageName() : 'page']]]];
        }

        $filters = self::filterStates($list);

        if ($filters !== []) {
            $property = $table->hasDeferredFilters() ? 'tableDeferredFilters' : 'tableFilters';
            $updates = [];

            foreach ($filters as $filter => $state) {
                foreach ($state as $field => $value) {
                    $updates[sprintf('%s.%s.%s', $property, $filter, $field)] = $value;
                }
            }

            $changes['filter'] = [$updates, $table->hasDeferredFilters() ? [['applyTableFilters', []]] : []];
            $changes['clear the filters'] = [[], [['removeTableFilters', []]]];
        }

        if ($list instanceof ListRecords) {
            foreach (array_slice(array_diff(array_keys($list->getCachedTabs()), [$list->activeTab]), 0, 2) as $tab) {
                $changes['open tab ' . $tab] = [['activeTab' => (string) $tab], []];
            }
        }

        foreach ($changes as $step => [$updates, $calls]) {
            $try($step, static fn (): TestResponse => self::sendAsBrowser($page, $updates, $calls)->assertOk());
        }
    }

    /**
     * @param  Closure(): Testable  $open
     * @param  Closure(string, Closure(): mixed): void  $try
     */
    private static function tryRowActions(Testable $page, Closure $open, Closure $try): void
    {
        $list = $page->instance();
        throw_unless($list instanceof Component && $list instanceof HasTable, LogicException::class, 'Expected a page with a table.');

        foreach (self::rows($list) as $label => $record) {
            foreach ($list->getTable()->getFlatRecordActions() as $action) {
                // An action in a menu asks the menu for its record.
                $action->getRootGroup()?->record($record);
                $action->record($record);
                $step = sprintf('save %s on %s', $action->getName(), $label);

                $try($step, static function () use ($list, $action, $record, $open): ?string {
                    if ($action->isHidden() || $action->isDisabled() || filled($action->getUrl()) || ! self::hasForm($action, $list)) {
                        return null;
                    }

                    // Called as the button calls it: Filament's test helper first builds the page's own form, which no browser does.
                    $mounted = $open()->call('mountAction', $action->getName(), [], ['table' => true, 'recordKey' => $list->getTableRecordKey($record)]);

                    if ($mounted->instance()->mountedActions === []) {
                        return 'did not open';
                    }

                    // An action that creates or sends something may ask for more first, and so may one that
                    // opens empty. One that opens on a saved record must open with enough to save it again.
                    $opensFilled = array_filter(Arr::dot($mounted->instance()->mountedActions[0]['data'] ?? []), filled(...)) !== [];
                    $mounted->call('callMountedAction');
                    $errors = $mounted->errors();

                    return self::edits($action) && $opensFilled && $errors->isNotEmpty() ? 'refused: ' . implode(' ', $errors->all()) : null;
                });
            }
        }
    }

    /**
     * A delete, restore or delete for good that does not go through must say why; Filament's own sentences only count.
     *
     * @param  Closure(string, Closure(): mixed): void  $try
     */
    private static function tryRefusals(Testable $page, Closure $try): void
    {
        $list = $page->instance();
        throw_unless($list instanceof Component && $list instanceof HasTable, LogicException::class, 'Expected a page with a table.');
        $table = $list->getTable();

        foreach ([...array_values($table->getFlatBulkActions()), ...array_values($table->getFlatRecordActions())] as $action) {
            if (in_array(ActionOutcomeEnum::of($action), [ActionOutcomeEnum::Changed, ActionOutcomeEnum::Copied], true)) {
                continue;
            }

            $try(sprintf('say why %s failed', $action->getName()), static function () use ($action): ?string {
                $refused = clone $action;

                if ($refused->hasCanAccessSelectedRecords()) {
                    $refused->reportBulkProcessingFailure();
                }

                return match (true) {
                    blank($refused->getFailureNotificationTitle()) => 'says nothing',
                    blank(strip_tags((string) $refused->getFailureNotificationBody())),
                    str_contains((string) $refused->getFailureNotificationBody(), trans_choice('filament-actions::delete.multiple.notifications.deleted_none.missing_processing_failure_message', 1, ['count' => 1])) => 'gives no reason',
                    default => null,
                };
            });
        }
    }

    /** @param  Closure(string, Closure(): mixed): void  $try */
    private static function tryEditScreens(Testable $page, Closure $try): void
    {
        $list = $page->instance();

        if (! $list instanceof ListRecords || ! $list::getResource()::hasPage('edit')) {
            return;
        }

        $editPage = $list::getResource()::getPages()['edit']->getPage();

        if (! is_subclass_of($editPage, Component::class)) {
            return;
        }

        foreach (self::rows($list) as $label => $record) {
            $try('open the edit screen of ' . $label, static function () use ($list, $record, $editPage): void {
                if ($list::getResource()::canEdit($record)) {
                    Livewire::withoutLazyLoading()->test($editPage, ['record' => $record->getRouteKey()])->assertSuccessful();
                }
            });
        }
    }

    /**
     * A plausible choice in every field of every filter.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function filterStates(HasTable $list): array
    {
        $states = [];

        foreach ($list->getTableFiltersForm()->getFlatFields() as $path => $field) {
            [$filter, $name] = [...explode('.', (string) $path, 2), null];

            if ($name !== null) {
                $states[$filter][$name] = self::plausibleValue($field);
            }
        }

        return $states;
    }

    private static function plausibleValue(Field $field): mixed
    {
        if ($field instanceof Select) {
            $value = array_key_first($field->getOptions()) ?? '1';

            return $field->isMultiple() ? [$value] : (string) $value;
        }

        return match (true) {
            $field instanceof DateTimePicker => '2026-01-15',
            $field instanceof Toggle, $field instanceof Checkbox => true,
            default => '1',
        };
    }

    /** @return array<string, Model> */
    private static function rows(HasTable $list): array
    {
        $rows = [];

        $records = $list->getTableRecords();

        foreach ($records instanceof Collection ? $records : $records->items() as $record) {
            if ($record instanceof Model && count($rows) < self::ROWS) {
                $rows[class_basename($record) . ' ' . $record->getKey()] = $record;
            }
        }

        return $rows;
    }

    /** Whether pressing the action opens a form; one without a form would act at once. */
    private static function hasForm(Action $action, Component&HasTable $list): bool
    {
        return $action->getSchema(Schema::make($list instanceof HasSchemas ? $list : null)->model($action->getRecord())) instanceof Schema;
    }

    private static function edits(Action $action): bool
    {
        return $action instanceof EditAction || str_starts_with(strtolower((string) $action->getName()), 'edit');
    }

    private static function describe(Throwable $throwable): string
    {
        $cause = $throwable->getPrevious() ?? $throwable;

        return sprintf('%s: %s (%s:%d)', class_basename($cause), mb_substr($cause->getMessage(), 0, 300), basename($cause->getFile()), $cause->getLine());
    }
}
