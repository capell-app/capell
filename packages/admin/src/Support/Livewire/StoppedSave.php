<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Livewire;

use Capell\Admin\Exceptions\SavedMeanwhileException;
use Capell\Admin\Filament\Concerns\SavesAllOrNothing;
use Capell\Core\Exceptions\PageTreeBusyException;
use Capell\Core\Support\Database\ConcurrencyErrors;
use Closure;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Livewire\Component;
use Throwable;

/**
 * When two people save at the same moment, the database can stop one of the saves. A form that saves all or
 * nothing is then sent through again, from the screen as it was. If that does not help, or the form cannot
 * safely be sent again, the person is told in plain words, with what they wrote still on the screen.
 */
final class StoppedSave
{
    /** The message that a save was stopped. The form takes it away once it is saved. */
    public const string MESSAGE = 'save-stopped';

    /** The message that what somebody typed is not kept. The page editor takes it away once it is. */
    private const string WORDS_MESSAGE = 'words-not-kept';

    private const int RETRIES = 2;

    /** What a form that keeps what is typed in it is asked to do for that. */
    private const string KEEP_WORDS = 'autosave';

    /** A person who has waited this long for one attempt is told, rather than made to wait again. */
    private const int LONG_WAIT_SECONDS = 10;

    private static bool $isListening = false;

    /** Held only while a request runs in handle(). */
    private static mixed $component = null;

    /** What was stored before the save that is now done again. */
    private static ?string $storedBefore = null;

    /**
     * What the stopped request had kept of the form beside its save, by component. That stays when the save is undone,
     * so the request goes on from it when it runs again: otherwise it would take its own words for somebody else's.
     *
     * @var array<string, array<string, mixed>>
     */
    private static array $kept = [];

    /** Whether the last run is on, which only shows the form as it was. */
    private static bool $isExplaining = false;

    /** Whether that last run kept the words after all, so nothing is left to say to somebody who only typed. */
    private static bool $hasKeptWords = false;

    /** @var array<string, string> The message of the last run by its kind, for the form to remember. */
    private static array $messageIds = [];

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
            $startedAt = now();

            try {
                $result = $update($calls);
                self::$kept = [];

                return $result;
            } catch (Throwable $throwable) {
                $component = self::$component;

                self::$kept = [];
                throw_unless(self::isStopped($throwable) && self::isForm($component), $throwable);

                // It is saved, and only what came after it failed: "not saved" would be untrue.
                throw_if(self::answers($component, 'hasCommittedSave'), $throwable);

                // What the stopped save had to say, such as "Saved", is not true.
                app()->instance(NotificationMailbox::class, clone $notifications);

                $isUndone = self::answers($component, 'canSaveAgain');
                self::$kept = $component instanceof Component && method_exists($component, 'keptBesideSave') ? [$component->getId() => $component->keptBesideSave()] : [];

                // Whoever held the rows for that long may hold them longer: do not make the person wait again. SQLite says the
                // same when it refuses at once, so the clock decides there.
                $waitedLong = ConcurrencyErrors::waitedTooLong($throwable)
                    && (! ConcurrencyErrors::mayHaveRefusedAtOnce($throwable) || $startedAt->diffInSeconds(now()) >= self::LONG_WAIT_SECONDS);

                // And whether this version may replace one saved a moment ago is for the person to say.
                if ($isUndone && $retries < self::RETRIES && self::isOneStep($component, $calls)
                    && ! $throwable instanceof SavedMeanwhileException
                    && ! $waitedLong && ! self::answers($component, 'isSavedElsewhere')) {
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
            $body = method_exists($component, 'stoppedSaveBody') ? $component->stoppedSaveBody() : null;
            $keepsWords = self::keepsWords($component) ? [['method' => self::KEEP_WORDS, 'params' => [], 'metadata' => []]] : [];
            $onlyKeptWords = self::onlyKeptWords($component, $calls);
            $messageId = self::nameMessage($component, $onlyKeptWords ? self::WORDS_MESSAGE : self::MESSAGE);
            self::$isExplaining = true;
            self::$hasKeptWords = false;

            try {
                // The screen as it was, with what the person wrote, but without the save.
                $result = $update($keepsWords);
            } finally {
                self::$isExplaining = false;
                self::$messageIds = [];
                self::$kept = [];
            }

            // The database let go in time for this run: the words are kept, and "not saved" would be untrue.
            if (! $onlyKeptWords || ! self::$hasKeptWords) {
                self::tell($isUndone, $body, $messageId, $throwable);
            }

            return $result;
        }
    }

    /**
     * For a form that is run again: what the stopped run had kept of it beside its save.
     *
     * @return array<string, mixed>
     */
    public static function keptOf(string $componentId): array
    {
        return self::$kept[$componentId] ?? [];
    }

    /** Whether the person is about to be told, so that keeping the words must not fail this run too. */
    public static function isExplaining(): bool
    {
        return self::$isExplaining;
    }

    /** @return array<string, string> For the form in the last run: the message that the person is about to get. */
    public static function messageIds(): array
    {
        return self::$messageIds;
    }

    /** For the form in the last run: whether its words are kept now. The last answer of the run counts. */
    public static function keptWords(bool $areKept): void
    {
        if (self::$isExplaining) {
            self::$hasKeptWords = $areKept;
        }
    }

    /** For a form that is sent through again: what was stored when it was sent the first time. */
    public static function storedBefore(): ?string
    {
        return self::$storedBefore;
    }

    /** Whether a form is asked again, or told, about this error here. */
    public static function handles(mixed $component, Throwable $throwable): bool
    {
        return self::isStopped($throwable) && self::isForm($component);
    }

    /** Whether the form saves all or nothing, so that it is asked again, or told, here and nowhere else. */
    public static function savesAllOrNothing(mixed $component): bool
    {
        return is_object($component) && in_array(SavesAllOrNothing::class, class_uses_recursive($component), true);
    }

    private static function isStopped(Throwable $throwable): bool
    {
        return $throwable instanceof SavedMeanwhileException || $throwable instanceof PageTreeBusyException || ConcurrencyErrors::caused($throwable);
    }

    /** @phpstan-assert-if-true HasActions|HasSchemas $component */
    private static function isForm(mixed $component): bool
    {
        return $component instanceof HasActions || $component instanceof HasSchemas;
    }

    /** Whether the form keeps what is typed in it, beside saving it. */
    private static function keepsWords(object $component): bool
    {
        return method_exists($component, 'keptBesideSave') && method_exists($component, self::KEEP_WORDS);
    }

    /**
     * Whether doing the request again does nothing twice. Keeping the words again changes nothing, and the browser
     * sends that along with the button that was pressed.
     *
     * @param  array<int, mixed>  $calls
     */
    private static function isOneStep(object $component, array $calls): bool
    {
        $steps = self::keepsWords($component)
            ? array_filter($calls, static fn (mixed $call): bool => data_get($call, 'method') !== self::KEEP_WORDS)
            : $calls;

        return count($steps) <= 1;
    }

    /** Whether the form saves all or nothing, and answers yes. */
    private static function answers(object $component, string $question): bool
    {
        return self::savesAllOrNothing($component)
            && $component->{$question}() === true;
    }

    /**
     * Whether nothing was pressed: somebody typed, and that was to be kept. The page editor takes that message away
     * once the words are kept, while the message about a button stays until the page is saved.
     *
     * @param  array<int, mixed>  $calls
     */
    private static function onlyKeptWords(object $component, array $calls): bool
    {
        return self::keepsWords($component) && array_all($calls, static function (mixed $call): bool {
            $method = data_get($call, 'method');

            return $method === self::KEEP_WORDS || (is_string($method) && str_starts_with($method, '$'));
        });
    }

    /**
     * A form that takes its message away needs a new id for the next one, which would be hidden with the closed one.
     * On any other form the message only goes when somebody closes it, so there the next one replaces it.
     */
    private static function nameMessage(object $component, string $kind): string
    {
        if (! self::savesAllOrNothing($component)) {
            return $kind;
        }

        $earlier = data_get($component, 'notSavedMessages.' . $kind);
        // The editor tries refused words again by itself. Their message is still there then, and stays as it is.
        $isStillTrue = $kind === self::WORDS_MESSAGE && data_get($component, 'wordsAreNotKept') === true;
        $id = $isStillTrue && is_string($earlier) ? $earlier : $kind . '-' . Str::uuid();
        self::$messageIds = [$kind => $id];

        return $id;
    }

    private static function tell(bool $isUndone, ?string $body, string $id, Throwable $throwable): void
    {
        // It never got its turn, so nothing was saved, and its own sentence says all there is to say.
        if ($throwable instanceof PageTreeBusyException) {
            Notification::make($id)->title($throwable->whyForPeople())->warning()->persistent()->send();

            return;
        }

        Notification::make($id)
            ->title($isUndone ? __('capell-admin::message.save_stopped') : __('capell-admin::message.save_may_be_incomplete'))
            ->body($isUndone ? $body ?? __('capell-admin::message.save_stopped_body') : __('capell-admin::message.save_may_be_incomplete_body'))
            ->warning()
            ->persistent()
            ->send();
    }
}
