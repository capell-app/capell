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
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\Support\Components\Contracts\ScopedComponentManager;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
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

    /** Gives a single delete, restore and delete for good a reason when it ends without one, and undoes a half-done one. */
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

        return static function () use ($component): void {
            unset(self::$calling[$component]);
        };
    }

    /** Livewire's flush-state hook. */
    public static function flush(): void
    {
        self::$calling = null;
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
        $reason = FailureReason::of($throwable);
        $notification = Notification::make()
            ->title(match (true) {
                $action instanceof Action => self::title($action),
                (bool) preg_match('/^(save|create|update|publish)/i', $method) => (string) __('capell-admin::outcome.not_saved'),
                default => (string) __('capell-admin::outcome.not_done'),
            })
            ->body('<p>' . e(self::whatChanged($component, $action)) . ' ' . $reason->toHtml() . '</p>')
            ->persistent();

        ($reason->reference === null ? $notification->warning() : $notification->danger())->send();

        // A window with fields stays open with what was typed. One that only asked "are you sure" has nothing to keep.
        if ($action instanceof Action && method_exists($component, 'mountedActionHasSchema') && method_exists($component, 'unmountAction') && ! $component->mountedActionHasSchema()) {
            $component->unmountAction(false);
        }

        return true;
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
        $isUndone = $action instanceof Action
            ? $action->hasDatabaseTransactions()
            : method_exists($component, 'canSaveAgain') && $component->canSaveAgain() === true;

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
            || FailureReason::isExpected($throwable);
    }
}
