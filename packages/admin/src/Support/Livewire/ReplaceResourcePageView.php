<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Livewire;

use Capell\Admin\Exceptions\ResourcePageViewReplacementException;
use Capell\Admin\Support\Pages\ResourcePageViewRegistry;
use Filament\Pages\BasePage;
use Illuminate\Support\Facades\View;
use Livewire\ComponentHook;

/**
 * Gives a Filament page the view a host registered for it, on the first request and on every
 * Livewire update, before the page renders. Nothing else about the page changes.
 */
final class ReplaceResourcePageView extends ComponentHook
{
    public function boot(): void
    {
        $page = $this->component;

        if (! $page instanceof BasePage) {
            return;
        }

        $view = resolve(ResourcePageViewRegistry::class)->viewFor($page);

        if ($view === null) {
            return;
        }

        throw_unless(View::exists($view), ResourcePageViewReplacementException::missingView($page::class, $view));

        // The page's view is a protected property Filament reads in render().
        (function (string $view): void {
            $this->view = $view;
        })->call($page, $view);
    }
}
