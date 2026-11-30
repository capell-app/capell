<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Livewire;

use Capell\Admin\Support\Pages\ResourcePageViewRegistry;
use Filament\Facades\Filament;
use Filament\Pages\BasePage;

/**
 * Gives a Filament page the view a host registered for it, on the first request and on every
 * Livewire update. It runs after every mount and hydrate listener, including the page's own
 * mount() and hydrate(), and before the page renders. Nothing else about the page changes.
 *
 * A missing view is not checked here: the page mounts and authorises first, then fails to
 * render with Laravel's "View not found" error, so a typo never turns a 403 or 404 into a 500.
 */
final class ReplaceResourcePageView
{
    public static function apply(mixed $component): void
    {
        if (! $component instanceof BasePage) {
            return;
        }

        $view = resolve(ResourcePageViewRegistry::class)->viewFor($component, Filament::getCurrentPanel()?->getId());

        if ($view === null) {
            return;
        }

        // The page's view is a protected property Filament reads in render().
        (function (string $view): void {
            $this->view = $view;
        })->call($component, $view);
    }
}
