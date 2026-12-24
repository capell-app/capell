<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Livewire;

use Capell\Admin\Exceptions\SavedMeanwhileException;
use Capell\Admin\Filament\Concerns\SavesAllOrNothing;
use Capell\Core\Support\Database\ConcurrencyErrors;
use Closure;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * When two people save at the same moment, the database can stop one of the saves. A form that saves all or
 * nothing is then sent through again, from the screen as it was. If that does not help, or the form cannot
 * safely be sent again, the person is told in plain words, with what they wrote still on the screen.
 */
final class StoppedSave
{
    private const int RETRIES = 2;

    private static bool $isListening = false;

    /** Held only while a request runs in handle(). */
    private static mixed $component = null;

    /** What was stored before the save that is now done again. */
    private static ?string $storedBefore = null;

    /** Livewire's exception hook, which is the only place that knows the component the error came from. */
    public static function note(mixed $component, Throwable $throwable): void
    {
        if (self::$isListening) {
            self::$component = self::isStopped($throwable) ? $component : null;
        }
    }

    /**
     * @template TResult
     *
     * @param  Closure(array<int, mixed>): TResult  $update  Runs the request from its start, with these calls.
     * @param  array<int, mixed>  $calls
     * @return TResult
     */
    public static function handle(Closure $update, array $calls): mixed
    {
        $storedBefore = null;
        $notifications = clone resolve(NotificationMailbox::class);

        for ($retries = 0; ; $retries++) {
            self::$isListening = true;
            self::$storedBefore = $storedBefore;

            try {
                return $update($calls);
            } catch (Throwable $throwable) {
                $component = self::$component;

                throw_unless(self::isStopped($throwable) && self::isForm($component), $throwable);

                // It is saved, and only what came after it failed: "not saved" would be untrue.
                throw_if(self::answers($component, 'hasCommittedSave'), $throwable);

                // What the stopped save had to say, such as "Saved", is not true.
                app()->instance(NotificationMailbox::class, clone $notifications);

                $isUndone = self::answers($component, 'canSaveAgain');

                // Whoever held the rows for that long may hold them longer: do not make the person wait again.
                // And whether this version may replace one saved a moment ago is for the person to say.
                if ($isUndone && $retries < self::RETRIES && count($calls) === 1
                    && ! $throwable instanceof SavedMeanwhileException
                    && ! ConcurrencyErrors::waitedTooLong($throwable) && ! self::answers($component, 'isSavedElsewhere')) {
                    // The next save looks once more inside its own transaction, where nobody can come in between.
                    $storedBefore = method_exists($component, 'storedBeforeUndoneSave') ? $component->storedBeforeUndoneSave() : null;
                    Sleep::for(random_int(50, 200))->milliseconds();

                    continue;
                }
            } finally {
                self::$isListening = false;
                self::$component = null;
                self::$storedBefore = null;
            }

            report($throwable);

            // The screen as it was, with what the person wrote, but without the save.
            $result = $update([]);
            self::tell($isUndone);

            return $result;
        }
    }

    /** For a form that is sent through again: what was stored when it was sent the first time. */
    public static function storedBefore(): ?string
    {
        return self::$storedBefore;
    }

    private static function isStopped(Throwable $throwable): bool
    {
        return $throwable instanceof SavedMeanwhileException || ConcurrencyErrors::caused($throwable);
    }

    /** @phpstan-assert-if-true HasActions|HasSchemas $component */
    private static function isForm(mixed $component): bool
    {
        return $component instanceof HasActions || $component instanceof HasSchemas;
    }

    /** Whether the form saves all or nothing, and answers yes. */
    private static function answers(object $component, string $question): bool
    {
        return in_array(SavesAllOrNothing::class, class_uses_recursive($component), true)
            && $component->{$question}() === true;
    }

    private static function tell(bool $isUndone): void
    {
        Notification::make('save-stopped')
            ->title($isUndone ? __('capell-admin::message.save_stopped') : __('capell-admin::message.save_may_be_incomplete'))
            ->body($isUndone ? __('capell-admin::message.save_stopped_body') : __('capell-admin::message.save_may_be_incomplete_body'))
            ->warning()
            ->persistent()
            ->send();
    }
}
