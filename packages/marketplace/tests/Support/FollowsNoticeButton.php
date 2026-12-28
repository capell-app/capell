<?php

declare(strict_types=1);

namespace Capell\Marketplace\Tests\Support;

use Capell\Tests\Support\FilamentNotificationSnapshots;
use Filament\Actions\Action;
use Livewire\Features\SupportTesting\Testable;
use RuntimeException;

/** Presses the button of the only notice on screen, the way a browser does: the event goes to whatever the page has listening for it. */
final class FollowsNoticeButton
{
    /** @return string the words on the button */
    public static function press(Testable $page): string
    {
        $button = array_values(FilamentNotificationSnapshots::pull()->sole()->getActions())[0];
        throw_unless($button instanceof Action, RuntimeException::class, 'The notice has no button.');
        $listener = '/wire:' . preg_quote((string) $button->getEvent(), '/') . '\.window="(\w+)"/';

        throw_unless(preg_match($listener, $page->html(), $heard) === 1, RuntimeException::class, 'Nothing on the page listens to the button.');

        $page->call($heard[1]);

        return e($button->getLabel());
    }
}
