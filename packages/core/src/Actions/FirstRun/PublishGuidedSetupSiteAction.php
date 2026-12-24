<?php

declare(strict_types=1);

namespace Capell\Core\Actions\FirstRun;

use Capell\Core\Actions\PlanSiteSpecAction;
use Capell\Core\Actions\PublishSiteSpecSiteAction;
use Capell\Core\Contracts\Publishing\AuthorizesPublicationTransition;
use Capell\Core\Data\Publishing\PublicationTransitionRequestData;
use Capell\Core\Data\SiteSpec\CapellSiteSpecData;
use Capell\Core\Enums\Publishing\PublicationTransition;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Support\PageVersionContext;
use Capell\Core\Exceptions\GuidedSetupLogoNotAttachedException;
use Capell\Core\Exceptions\GuidedSetupRefusedException;
use Capell\Core\Exceptions\SiteSpecPublishRefusedException;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\FirstRun\GuidedSetupStateMemo;
use Capell\Core\Support\Install\InstallSiteName;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Puts the home page guided setup prepared live, once and all or nothing. Its text is built again from the
 * person's answers, so a site set up before an update gets today's text; a preset removed since leaves the text
 * stored when the pages were created. The home page is written only while it still holds the install's own
 * words, and a home page a person took offline is never put back. The other pages hold advice to the owner, so they stay as they are until a person
 * publishes each one.
 * The site row is locked and re-checked inside the transaction, so a repeated or concurrent request
 * changes nothing. The logo held back since setup is attached after the transaction commits; a
 * failure to attach it leaves the site published and the logo file kept, and is reported.
 */
final class PublishGuidedSetupSiteAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly AuthorizesPublicationTransition $authorizer) {}

    /**
     * @throws SiteSpecPublishRefusedException when the person may not publish the home page, or it cannot be published; nothing is changed
     * @throws GuidedSetupRefusedException when the site has nothing waiting to be published, or its home page is offline; nothing is changed
     * @throws GuidedSetupLogoNotAttachedException when the site was published but the logo could not be attached
     */
    public function handle(Site $site, Authenticatable $actor): int
    {
        $published = DB::transaction(function () use ($site, $actor): int {
            $locked = Site::query()->lockForUpdate()->whereKey($site->getKey())->firstOrFail();

            throw_unless(ResolveGuidedSetupStateAction::awaitsPublication($locked), GuidedSetupRefusedException::alreadySetUp((int) $locked->getKey()));

            $spec = $this->spec($locked);
            $homeSlug = $this->homeSlug($spec, $locked);
            $this->ensureMayGoLive($locked, $actor);
            LiftGuidedSetupHiddenMarksAction::run($locked);
            $this->nameTitles($locked);

            // Setup writes this text, not the person, so page history does not count it as their edit.
            $published = resolve(PageVersionContext::class)->run(
                PageVersionSource::Import,
                null,
                fn (): int => PublishSiteSpecSiteAction::run($spec, $locked, $actor, $homeSlug),
            );

            $meta = is_array($locked->refresh()->meta) ? $locked->meta : [];
            data_set($meta, 'guided_setup.published_at', now()->toIso8601String());
            $locked->forceFill(['meta' => $meta])->save();

            // Setup's Publish is a go-live, also with a home page the person wrote.
            RecordSitePublishedAction::run((int) $locked->getKey(), CarbonImmutable::now());

            return $published;
        });

        resolve(GuidedSetupStateMemo::class)->flush();

        try {
            AttachGuidedSetupLogoAction::run($site->refresh());
        } catch (Throwable $throwable) {
            report($throwable);

            throw GuidedSetupLogoNotAttachedException::forSite((int) $site->getKey(), $throwable);
        }

        return $published;
    }

    /** The stored spec with its home page as setup writes it today. */
    private function spec(Site $site): CapellSiteSpecData
    {
        /** @var array<string, mixed> $stored */
        $stored = data_get($site->meta, 'guided_setup.spec');
        $home = BuildGuidedSetupSpecAction::make()->homePageFromAnswers($site)?->toArray();

        if ($home !== null) {
            $stored['pages'] = array_map(
                // The stored address is what finds the page, so it stays even if the site's language changed since.
                static fn (array $page): array => $page['slug'] === BuildGuidedSetupSpecAction::HOME_SLUG
                    ? [...$home, 'meta' => [...$home['meta'], ...Arr::only($page['meta'] ?? [], ['slug'])]]
                    : $page,
                $stored['pages'],
            );
        }

        return CapellSiteSpecData::from($stored);
    }

    /** Setup used to leave the installer's stand-in name in the browser tab and search results. */
    private function nameTitles(Site $site): void
    {
        foreach ($site->translations()->where('title', InstallSiteName::STAND_IN)->get() as $translation) {
            $translation->update(['title' => $site->name]);
        }
    }

    /** Whoever wrote the home page, only a person who may publish it opens the site, and only with a home page visitors can see. */
    private function ensureMayGoLive(Site $site, Authenticatable $actor): void
    {
        $home = Page::query()->where('site_id', $site->getKey())->homePage()->orderBy('id')->first();
        $offline = GuidedSetupRefusedException::homeOffline((int) $site->getKey());

        throw_unless($home instanceof Page, $offline);
        throw_unless(
            $this->authorizer->allows(new PublicationTransitionRequestData($home, PublicationTransition::PublishNow, $actor, CarbonImmutable::now())),
            SiteSpecPublishRefusedException::class,
            (string) __('capell-core::message.site_spec_publish_refused', ['pages' => sprintf('%s (you are not allowed to publish it)', $home->name)]),
            [(string) $home->name],
        );
        throw_unless(
            ResolveGuidedSetupStateAction::isPlaceholderHome($site, $home) || Page::query()->whereKey($home->getKey())->published()->exists(),
            $offline,
        );
    }

    /** @return list<string> the home page's address in the spec, or none once a person has changed the home page */
    private function homeSlug(CapellSiteSpecData $spec, Site $site): array
    {
        foreach (PlanSiteSpecAction::make()->existingPagesBySlug($spec, $site) as $slug => $found) {
            if (ResolveGuidedSetupStateAction::holdsInstallWords($site, $found['page'])) {
                return [(string) $slug];
            }
        }

        return [];
    }
}
