<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Livewire;

use Capell\Core\Exceptions\PageTreeBusyException;
use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Throwable;

/**
 * When another change to the pages takes too long, the person is told in one sentence that theirs was not
 * saved. A form that saves all or nothing is asked again first; see StoppedSave. The screen stays as it is, so nothing they wrote is lost and they can try again.
 */
final class SayPagesAreBusy
{
    /** Livewire's exception hook. Returns whether the exception was this one, and so has been dealt with. */
    public static function handle(mixed $component, Throwable $throwable, callable $stopPropagation): bool
    {
        if (! $throwable instanceof PageTreeBusyException || StoppedSave::savesAllOrNothing($component)) {
            return false;
        }

        $stopPropagation();

        // As when an action halts: a window stays open with what was typed, a button can be pressed again.
        if ($component instanceof HasActions
            && method_exists($component, 'getMountedAction')
            && method_exists($component, 'mountedActionShouldOpenModal')
            && method_exists($component, 'unmountAction')
            && $component->getMountedAction() instanceof Action
            && ! $component->mountedActionShouldOpenModal()) {
            $component->unmountAction(false);
        }

        Notification::make()
            ->title($throwable->getMessage())
            ->warning()
            ->persistent()
            ->send();

        return true;
    }
}
