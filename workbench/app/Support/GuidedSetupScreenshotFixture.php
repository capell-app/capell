<?php

declare(strict_types=1);

namespace Workbench\App\Support;

use Capell\Core\Actions\FirstRun\CompleteGuidedSetupAction;
use Capell\Core\Actions\FirstRun\PublishGuidedSetupSiteAction;
use Capell\Core\Actions\FirstRun\ResolveGuidedSetupStateAction;
use Capell\Core\Actions\FirstRun\ResolveGuidedSetupTryItStateAction;
use Capell\Core\Data\FirstRun\GuidedSetupInputData;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use RuntimeException;

/**
 * Puts the prepared install back into the state a site is in straight after a first install, before guided setup has
 * run, so the setup page offers its form. The demo install publishes the site, so this undoes that: it changes shared
 * data, and the capture hook only runs it for a run made up solely of the guided-setup entry.
 */
final class GuidedSetupScreenshotFixture
{
    /** The states of the last step, each reached by the same actions the setup page runs. */
    public const array LAST_STEP_STATES = ['created', 'published', 'edited', 'restored'];

    /**
     * @param  string|null  $state  One of LAST_STEP_STATES to carry setup on to that point of its last step as the
     *                              signed-in capture user, or null to leave the site at the start of setup.
     */
    public static function initialize(?string $state = null): void
    {
        throw_if($state !== null && ! in_array($state, self::LAST_STEP_STATES, true), RuntimeException::class, 'Unknown guided setup state: ' . $state . '.');

        $site = Site::query()->orderBy('id')->first();
        throw_unless($site instanceof Site, RuntimeException::class, 'The guided setup capture needs a prepared install with a site.');

        $home = Page::query()->where('site_id', $site->getKey())->homePage()->first();
        throw_unless($home instanceof Page, RuntimeException::class, 'The guided setup capture needs a prepared install with a home page.');

        $home->forceFill(['visible_from' => PublishSentinel::draftValue(CarbonImmutable::now())])->saveQuietly();

        $meta = is_array($site->meta) ? $site->meta : [];
        unset($meta['first_run']['published_at'], $meta['guided_setup'], $meta['site_spec_hash'], $meta['site_spec_applied_hash']);
        data_set($meta, ResolveGuidedSetupStateAction::FRESH_INSTALL_META_KEY, [
            'home_uuid' => (string) $home->uuid,
            'home_copy' => ResolveGuidedSetupStateAction::homeCopyStamp($home),
        ]);
        $site->forceFill(['meta' => $meta])->saveQuietly();

        $refusal = ResolveGuidedSetupStateAction::refusalFor($site->refresh());
        throw_if($refusal !== null, RuntimeException::class, 'The guided setup capture could not put the site into its owed state: ' . $refusal . '.');

        if ($state !== null) {
            self::advance($site->refresh(), $state);
        }
    }

    private static function advance(Site $site, string $state): void
    {
        $model = config()->string('auth.providers.users.model');
        $actor = $model::query()->where('email', 'admin@example.com')->first();
        throw_unless($actor instanceof Authenticatable, RuntimeException::class, 'The guided setup capture needs the capture admin account.');
        auth()->login($actor);

        CompleteGuidedSetupAction::run(new GuidedSetupInputData(
            presetKey: 'service-business',
            siteName: 'Hartley Bookings',
            pageSlugs: ['about'],
        ), $site);

        if ($state === 'created') {
            return;
        }

        PublishGuidedSetupSiteAction::run($site->refresh(), $actor);

        if ($state === 'published') {
            return;
        }

        $site->refresh();
        $page = ResolveGuidedSetupTryItStateAction::page($site);
        throw_unless($page instanceof Page, RuntimeException::class, 'The guided setup capture found no page for the last step.');

        // Setup records its publish to the second, and a save counts from the next whole second.
        $publishedAt = CarbonImmutable::parse((string) data_get($site->meta, 'guided_setup.published_at'))->addSeconds(2);
        self::revision($page, $actor, $publishedAt, rollback: false);

        if ($state === 'restored') {
            self::revision($page, $actor, $publishedAt->addSecond(), rollback: true);
        }
    }

    private static function revision(Page $page, Authenticatable $actor, CarbonImmutable $at, bool $rollback): void
    {
        PageRevision::query()->create([
            'page_uuid' => $page->uuid,
            'version' => (int) PageRevision::query()->where('page_uuid', $page->uuid)->max('version') + 1,
            'actor_id' => $actor->getAuthIdentifier(),
            'summary' => $rollback ? 'Rolled back' : 'Edited',
            'is_rollback' => $rollback,
            'source' => $rollback ? 'rollback' : 'edit',
            'occurred_at' => $at,
        ]);
    }
}
