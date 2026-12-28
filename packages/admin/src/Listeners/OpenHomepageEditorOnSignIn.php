<?php

declare(strict_types=1);

namespace Capell\Admin\Listeners;

use Capell\Admin\Actions\Dashboard\ResolveFirstRunStateAction;
use Capell\Admin\Data\Dashboard\FirstRunTaskData;
use Capell\Admin\Filament\Pages\GuidedSetup;
use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\Core\Enums\Install\InstallMode;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Signing in to a site nobody has set up opens guided setup. After that, first run ends in the
 * homepage editor: until someone has edited the new site's home page, signing in to the admin
 * opens that page's editor instead of the dashboard. A link the person
 * was already following (the session's intended URL) still wins.
 *
 * Somebody who left setup before its Publish is told so wherever the sign-in leads: visitors
 * still see the page the install made.
 */
final class OpenHomepageEditorOnSignIn
{
    public function handle(Login $event): void
    {
        $panel = Filament::getCurrentPanel();

        // Only a sign-in to the admin panel, on its own guard; a public or portal sign-in keeps its
        // own destination. A remembered session being restored is not a sign-in.
        $guard = Auth::guard($event->guard);
        // In a host's panel the sign-in, and where it leads, are the host's.
        if (InstallMode::isEmbedded()
            || ! $panel instanceof Panel
            || $panel->getId() !== AdminPanelEntrypoint::PANEL
            || $event->guard !== $panel->getAuthGuard()
            || ($guard instanceof SessionGuard && $guard->viaRemember())
        ) {
            return;
        }

        // The Login event fires before the guard holds the user, and the checklist asks the
        // panel's policies what this person may edit, so hand the guard its user first.
        $guard->setUser($event->user);

        try {
            if (GuidedSetup::mayPublishAwaitingSite()) {
                GuidedSetup::awaitingPublicationNotice()->persistent()->send();
            }
        } catch (Throwable) {
            // A sign-in must never fail because this could not be read. The dashboard says it as well.
        }

        // A signed-out visit to the admin stores the admin home as the intended URL, which only
        // means "the admin", so it does not count as a page the person was heading to.
        $intended = session()->get('url.intended');
        if (is_string($intended) && rtrim($intended, '/') !== rtrim((string) $panel->getUrl(), '/')) {
            return;
        }

        try {
            if (config('capell-admin.dashboard.guided_setup.redirect', true) && GuidedSetup::isOwed()) {
                session()->put('url.intended', GuidedSetup::getUrl());

                return;
            }

            $state = ResolveFirstRunStateAction::run($event->user);
        } catch (Throwable) {
            // A sign-in must never fail because the first-run checklist could not be read.
            return;
        }

        $homepage = array_find($state->tasks, static fn (FirstRunTaskData $task): bool => $task->key === 'homepage');

        if ($state->isFirstRun && $homepage instanceof FirstRunTaskData && ! $homepage->complete && $homepage->url !== null) {
            session()->put('url.intended', $homepage->url);
        }
    }
}
