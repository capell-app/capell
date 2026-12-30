<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Notifications;

use Capell\Admin\Enums\ActionOutcomeEnum;
use Capell\Admin\Exceptions\RefusedWithoutReasonException;
use Capell\Admin\Support\Livewire\SayWhyItFailed;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Support\Components\Contracts\ScopedComponentManager;
use Filament\Support\Exceptions\Cancel;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Number;
use LogicException;
use Throwable;
use WeakMap;
use WeakReference;

/**
 * Does one thing to each record of a selection and tells the person which are done, which are not, and why.
 *
 * Every list has this for delete, restore and delete for good without asking for it. A list with work of its own
 * hands it over: `->using(fn (DeleteBulkAction $action, Collection $records) => SelectionOutcome::of($action)
 * ->each($records, fn (Site $site): bool => DeleteSiteAction::run($site)))`. The work answers false or throws when
 * the record stays as it was. Each record has a transaction of its own, so "Nothing was changed" is true.
 */
final class SelectionOutcome
{
    private const int NAMES_SHOWN = 5;

    /** @var WeakMap<Action, self>|null */
    private static ?WeakMap $outcomes = null;

    /** @var list<string> */
    private array $done = [];

    /** @var array<string, array{names: list<string>, html: string}> by reason, so one reason is said once */
    private array $refused = [];

    private bool $hasRun = false;

    /** @param  WeakReference<BulkAction>  $selectionAction */
    private function __construct(
        /** Weak, because the map would otherwise keep every action of a long-running server. */
        private readonly WeakReference $selectionAction,
    ) {}

    public static function of(BulkAction $action): self
    {
        self::$outcomes ??= new WeakMap;

        return self::$outcomes[$action] ??= new self(WeakReference::create($action));
    }

    /** Gives every bulk delete, restore and delete for good its reasons, in Capell and in installed packages. */
    public static function register(ScopedComponentManager $components): void
    {
        $work = [
            DeleteBulkAction::class => [static fn (Model $record): ?bool => $record->delete(), static fn (Builder $query): mixed => $query->delete()],
            RestoreBulkAction::class => [static fn (Model $record): mixed => method_exists($record, 'restore') ? $record->restore() : false, self::restoreAll(...)],
            ForceDeleteBulkAction::class => [static fn (Model $record): ?bool => $record->forceDelete(), static fn (Builder $query): mixed => $query->forceDelete()],
        ];

        foreach ($work as $class => [$one, $all]) {
            // Before a subclass sets itself up, so its own work stays its own.
            $components->configureUsing($class, static function (DeleteBulkAction|RestoreBulkAction|ForceDeleteBulkAction $action) use ($one, $all): void {
                if (! SayWhyItFailed::isOurs()) {
                    return;
                }

                $action->using(static function (BulkAction $action) use ($one, $all): void {
                    $action->shouldFetchSelectedRecords()
                        ? self::of($action)->each($action->getIndividuallyAuthorizedSelectedRecords(), $one)
                        : self::of($action)->inOneQuery($all);
                });
            });
            // After Filament has put its own sentences in place, and before the list adds words of its own.
            $components->configureUsing($class, static function (BulkAction $action): void {
                if (SayWhyItFailed::isOurs()) {
                    self::explain($action);
                }
            }, isImportant: true);
        }
    }

    /** For a bulk action that counts its own failures: the message names the reasons it was given. */
    public static function explain(BulkAction $action): void
    {
        $action
            ->failureNotificationTitle(static fn (BulkAction $action, int $successCount, int $totalCount): string => self::of($action)->title($successCount, $totalCount))
            ->failureNotificationBody(static fn (BulkAction $action, array $failureMessages, int $missingAuthorizationFailureMessageCount, int $missingProcessingFailureMessageCount): string => self::of($action)
                ->body($failureMessages, $missingAuthorizationFailureMessageCount, $missingProcessingFailureMessageCount));
    }

    /**
     * @template TRecord of Model
     *
     * @param  iterable<TRecord>  $records  the ones the person may change; the others are named as well
     * @param  Closure(TRecord): mixed  $work
     */
    public function each(iterable $records, Closure $work): void
    {
        $this->begin();

        foreach ($records as $record) {
            $name = $this->nameOf($record);
            $isCommitted = false;

            try {
                $connection = $record->getConnection();
                $connection->transaction(static function () use ($connection, $record, $work, &$isCommitted): void {
                    // In a transaction of its own, because what the innermost one waits with comes first after the commit.
                    $connection->transaction(static function () use ($connection, &$isCommitted): void {
                        $connection->afterCommit(static function () use (&$isCommitted): void {
                            $isCommitted = true;
                        });
                    });

                    // A refusal is undone too: something may have been written before it.
                    throw_unless($work($record), RefusedWithoutReasonException::class);
                });
                $this->done[] = $name;
            } catch (Cancel|Halt $stop) {
                throw $stop;
            } catch (Throwable $throwable) {
                // Work that waits for the commit, such as a queued job, can fail when the record is already done.
                if ($isCommitted) {
                    report($throwable);
                    $this->done[] = $name;

                    continue;
                }

                $this->refuse($name, $throwable);
                $this->action()->reportBulkProcessingFailure();
            }
        }
    }

    /**
     * Soft deletes add this to the query while the application runs, so it is asked for by name.
     *
     * @param  Builder<Model>  $query
     */
    private static function restoreAll(Builder $query): mixed
    {
        $restore = $query->getMacro('restore');
        throw_unless($restore instanceof Closure, LogicException::class, 'These records cannot be restored.');

        return $restore($query);
    }

    private function number(int $count): string
    {
        return (string) Number::format($count);
    }

    private function unchanged(Throwable $throwable): string
    {
        $reason = FailureReason::of($throwable);

        return $reason->reference === null
            ? $reason->toHtml()
            : e(__('capell-admin::outcome.nothing_changed')) . ' ' . $reason->toHtml();
    }

    /** @param  list<string>  $lines */
    private function paragraphs(array $lines): string
    {
        return implode('', array_map(static fn (string $line): string => '<p>' . $line . '</p>', $lines));
    }

    /** @param  list<string>  $names */
    private function list(array $names): string
    {
        $shown = implode(', ', array_map(
            static fn (string $name): string => (string) __('capell-admin::outcome.name', ['name' => $name]),
            array_slice($names, 0, self::NAMES_SHOWN),
        ));
        $more = count($names) - self::NAMES_SHOWN;

        return $more > 0 ? trans_choice('capell-admin::outcome.and_more', $more, ['names' => $shown, 'count' => $this->number($more)]) : $shown;
    }

    /** @param  Closure(Builder<Model>): mixed  $work */
    private function inOneQuery(Closure $work): void
    {
        $this->begin();

        try {
            $query = $this->action()->getSelectedRecordsQuery();
            $this->action()->reportBulkProcessingSuccessfulRecordsCount((int) $query->getConnection()->transaction(static fn (): mixed => $work($query)));
        } catch (Throwable $throwable) {
            $this->refused['all'] = ['names' => [], 'html' => $this->unchanged($throwable)];
            $this->action()->reportCompleteBulkProcessingFailure();
        }
    }

    private function begin(): void
    {
        $this->hasRun = true;
        $this->done = [];
        $this->refused = [];

        if (! $this->action()->shouldAuthorizeIndividualRecords()) {
            return;
        }

        // Filament leaves out the records a person may not change and counts them; here they get their names.
        $selected = $this->action()->getTable()?->getLivewire()->getSelectedTableRecords($this->action()->shouldFetchSelectedRecords(), $this->action()->getSelectedRecordsChunkSize());

        if ($selected === null || $selected instanceof LazyCollection) {
            return;
        }

        foreach ($selected as $record) {
            $response = $this->action()->getIndividualRecordAuthorizationResponse($record);

            if (! $response->allowed()) {
                $this->add($this->nameOf($record), e(FailureReason::denied($response->message())));
            }
        }
    }

    private function refuse(string $name, Throwable $throwable): void
    {
        // One fault often stops the whole selection. It is logged once, under one reference.
        $key = $throwable::class . '|' . $throwable->getFile() . ':' . $throwable->getLine();

        if (! FailureReason::isExpected($throwable) && isset($this->refused[$key])) {
            $this->refused[$key]['names'][] = $name;

            return;
        }

        $this->add($name, $this->unchanged($throwable), FailureReason::isExpected($throwable) ? null : $key);
    }

    private function add(string $name, string $html, ?string $key = null): void
    {
        $key ??= $html;
        $this->refused[$key] ??= ['names' => [], 'html' => $html];
        $this->refused[$key]['names'][] = $name;
    }

    private function title(int $successCount, int $totalCount): string
    {
        $outcome = ActionOutcomeEnum::of($this->action());
        $names = array_merge(...array_column($this->refused, 'names'));

        return match (true) {
            $successCount > 0 => $outcome->says('some', ['count' => $this->number($successCount), 'total' => $this->number($totalCount)]),
            count($names) === 1 && $totalCount === 1 => $outcome->says('not', ['name' => e($names[0])]),
            $totalCount === 1 => $outcome->says('not_unnamed'),
            default => $outcome->says('none', ['total' => $this->number($totalCount)]),
        };
    }

    /** @param  array<int, string>  $messages  what a list with work of its own said */
    private function body(array $messages, int $deniedCount, int $unexplainedCount): string
    {
        $outcome = ActionOutcomeEnum::of($this->action());

        if (! $this->hasRun) {
            $lines = [
                ...$messages,
                ...($deniedCount > 0 ? [e(trans_choice('capell-admin::outcome.denied_count', $deniedCount, ['count' => $this->number($deniedCount)]))] : []),
                ...($unexplainedCount > 0 ? [e(FailureReason::unexplained())] : []),
            ];

            return $this->paragraphs($lines);
        }

        $isAboutOne = $this->done === [] && count($this->refused) === 1 && count(Arr::first($this->refused)['names'] ?? []) <= 1;
        $lines = $this->done === [] ? [] : [e($outcome->says('done', ['names' => $this->list($this->done)]))];

        foreach ($this->refused as $refusal) {
            $lines[] = $isAboutOne || $refusal['names'] === []
                ? $refusal['html']
                : e($outcome->says('left', ['names' => $this->list($refusal['names'])])) . ' ' . $refusal['html'];
        }

        return $this->paragraphs($lines);
    }

    private function action(): BulkAction
    {
        return $this->selectionAction->get() ?? throw new LogicException('The action whose outcome is told no longer exists.');
    }

    private function nameOf(Model $record): string
    {
        return RecordName::of($record, $this->action());
    }
}
