<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Livewire;

use Capell\Admin\Enums\ActionOutcomeEnum;
use Capell\Admin\Support\Embedded\CapellScreen;
use Capell\Admin\Support\Notifications\FailureReason;
use Capell\Admin\Support\Notifications\RecordName;
use Capell\Core\Contracts\TellsPeopleWhy;
use Capell\Core\Enums\Install\InstallMode;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\DeleteAction;
use Filament\Actions\Enums\ActionStatus;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\Support\Components\Contracts\ScopedComponentManager;
use Filament\Widgets\Widget;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use WeakMap;

/**
 * A button or a save that breaks tells the person what was not done, whether anything was changed, and the
 * reference under which the log keeps the fault. Without this the screen is covered by the server's error page.
 *
 * What a person typed stays on the screen. Refusals the framework answers itself, such as a missing right or a
 * field that is not right, still go to Livewire. With debug on, the developer gets the exception.
 */
final class SayWhyItFailed
{
    /** @var WeakMap<HasActions, string>|null */
    private static ?WeakMap $calling = null;

    /** @var array<string, int> How deep each connection was when the running call opened its transaction */
    private static array $openedAt = [];

    /** Whether something of the running call stands in the database for good. */
    private static bool $isCommitted = false;

    /** Gives a single delete, restore and delete for good a reason when it ends without one, and undoes one that broke halfway. */
    public static function register(ScopedComponentManager $components): void
    {
        foreach ([DeleteAction::class, ForceDeleteAction::class, RestoreAction::class] as $class) {
            $components->configureUsing($class, static function (Action $action): void {
                if (! self::isOurs()) {
                    return;
                }

                $action
                    ->databaseTransaction()
                    ->failureNotificationTitle(static fn (Action $action): string => self::title($action))
                    ->failureNotificationBody(static fn (): string => '<p>' . e(FailureReason::unexplained()) . '</p>');
            });
        }
    }

    /** In a host's own panel only Capell's screens are Capell's to change. */
    public static function isOurs(): bool
    {
        if (! InstallMode::isEmbedded()) {
            return true;
        }

        return CapellScreen::isCurrent();
    }

    /** Livewire's call hook: remembers which method a screen is running while it runs. */
    public static function calling(mixed $component, mixed $method): ?Closure
    {
        if (! $component instanceof HasActions || ! is_string($method) || str_starts_with($method, '__')) {
            return null;
        }

        self::$calling ??= new WeakMap;
        self::$calling[$component] = $method;
        self::$openedAt = [];
        self::$isCommitted = false;

        return static function () use ($component): void {
            unset(self::$calling[$component]);
        };
    }

    /**
     * Work that waits for the commit, such as a queued job, can fail when everything is already done. This notes the
     * commit before that work begins.
     */
    public static function transactionBegan(TransactionBeginning $event): void
    {
        $connection = $event->connection;
        $name = (string) $connection->getName();
        $level = $connection->transactionLevel();

        if (! self::$calling instanceof WeakMap || count(self::$calling) === 0 || (isset(self::$openedAt[$name]) && self::$openedAt[$name] < $level)) {
            return;
        }

        self::$openedAt[$name] = $level;
        // In a transaction of its own, because what the innermost one waits with comes first after the commit.
        $connection->transaction(static function () use ($connection): void {
            $connection->afterCommit(static function (): void {
                self::$isCommitted = true;
            });
        });
    }

    /** Livewire's flush-state hook. */
    public static function flush(): void
    {
        self::$calling = null;
        self::$openedAt = [];
        self::$isCommitted = false;
    }

    /** Livewire's exception hook. Returns whether the person has been told, so that nothing else needs to. */
    public static function handle(mixed $component, Throwable $throwable, callable $stopPropagation): bool
    {
        $method = $component instanceof HasActions ? (self::$calling[$component] ?? null) : null;

        // Widgets say it in their own place, and a save that the database stopped is tried again first.
        if ($method === null
            || $component instanceof Widget
            || ! self::isOurs()
            || ! Filament::getCurrentPanel() instanceof Panel
            || self::belongsToLivewire($throwable)
            || StoppedSave::handles($component, $throwable)) {
            return false;
        }

        unset(self::$calling[$component]);
        $stopPropagation();

        $action = in_array($method, ['callMountedAction', 'mountAction'], true) && method_exists($component, 'getMountedAction') ? $component->getMountedAction() : null;

        // The message of an action in a transaction is written before the commit: the person reads that it is done, and so it is.
        if (self::$isCommitted && $action instanceof Action && $action->hasDatabaseTransactions() && $action->getStatus() === ActionStatus::Success) {
            report($throwable);
            self::close($component);

            return true;
        }

        $reason = FailureReason::of($throwable);
        // An action without a window runs as soon as it is mounted.
        $isOpening = $method === 'mountAction' && method_exists($component, 'mountedActionShouldOpenModal') && $component->mountedActionShouldOpenModal();
        $notification = Notification::make()
            ->title(match (true) {
                $isOpening && $action instanceof Action => (string) __('capell-admin::outcome.not_opened', ['action' => e(self::label($action))]),
                $action instanceof Action => self::title($action),
                (bool) preg_match('/^(save|create|update|publish)/i', $method) => (string) __('capell-admin::outcome.not_saved'),
                default => (string) __('capell-admin::outcome.not_done'),
            })
            ->body('<p>' . e($isOpening ? __('capell-admin::outcome.nothing_changed') : self::whatChanged($component, $action)) . ' ' . $reason->toHtml() . '</p>')
            ->persistent();

        ($reason->reference === null ? $notification->warning() : $notification->danger())->send();

        // A window with fields stays open with what was typed. One that only asked "are you sure" has nothing to keep,
        // and one that could not be filled would save its empty fields.
        if ($action instanceof Action && ($isOpening || (method_exists($component, 'mountedActionHasSchema') && ! $component->mountedActionHasSchema()))) {
            self::close($component);
        }

        return true;
    }

    private static function close(HasActions $component): void
    {
        if (method_exists($component, 'unmountAction')) {
            $component->unmountAction(false);
        }
    }

    private static function title(Action $action): string
    {
        $outcome = ActionOutcomeEnum::of($action);

        if ($outcome === ActionOutcomeEnum::Changed) {
            return (string) __('capell-admin::outcome.action_stopped', ['action' => e(self::label($action))]);
        }

        $record = $action->getRecord();

        return $record instanceof Model ? $outcome->says('not', ['name' => e(RecordName::of($record, $action))]) : $outcome->says('not_unnamed');
    }

    private static function label(Action $action): string
    {
        $label = $action->getLabel();

        return strip_tags($label instanceof Htmlable ? $label->toHtml() : (string) $label);
    }

    /** Said only as far as it is known: work outside a transaction may be half done. */
    private static function whatChanged(HasActions $component, ?Action $action): string
    {
        $isUndone = ! self::$isCommitted && ($action instanceof Action
            ? $action->hasDatabaseTransactions()
            : method_exists($component, 'canSaveAgain') && $component->canSaveAgain() === true);

        return $isUndone
            ? (string) __('capell-admin::outcome.nothing_changed')
            : (string) __('capell-admin::outcome.maybe_changed');
    }

    private static function belongsToLivewire(Throwable $throwable): bool
    {
        if ($throwable instanceof TellsPeopleWhy) {
            return false;
        }

        return config('app.debug') === true
            || $throwable instanceof HttpResponseException
            || $throwable instanceof ValidationException
            || $throwable instanceof AuthorizationException
            || $throwable instanceof RecordsNotFoundException
            || ($throwable instanceof HttpExceptionInterface && FailureReason::isExpected($throwable));
    }
}
