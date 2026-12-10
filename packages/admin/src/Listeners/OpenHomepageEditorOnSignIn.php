<?php

declare(strict_types=1);

namespace Capell\Admin\Listeners;

use Capell\Admin\Actions\Dashboard\ResolveFirstRunStateAction;
use Capell\Admin\Data\Dashboard\FirstRunTaskData;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * First run ends in the homepage editor: until someone has edited the new site's home page,
 * signing in to the admin opens that page's editor instead of the dashboard. A link the person
 * was already following (the session's intended URL) still wins.
 */
final class OpenHomepageEditorOnSignIn
{
    public function handle(Login $event): void
    {
        // Only a sign-in to the admin panel; a public or portal sign-in keeps its own destination.
        if (! Filament::getCurrentPanel() instanceof Panel || ! request()->hasSession() || request()->session()->has('url.intended')) {
            return;
        }

        // The Login event fires before the guard holds the user, and the checklist asks the
        // panel's policies what this person may edit, so hand the guard its user first.
        Auth::guard($event->guard)->setUser($event->user);

        try {
            $state = ResolveFirstRunStateAction::run($event->user);
        } catch (Throwable) {
            // A sign-in must never fail because the first-run checklist could not be read.
            return;
        }

        $homepage = array_find($state->tasks, static fn (FirstRunTaskData $task): bool => $task->key === 'homepage');

        if ($state->isFirstRun && $homepage instanceof FirstRunTaskData && ! $homepage->complete && $homepage->url !== null) {
            request()->session()->put('url.intended', $homepage->url);
        }
    }
}
