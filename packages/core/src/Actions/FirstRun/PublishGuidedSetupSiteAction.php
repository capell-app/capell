<?php

declare(strict_types=1);

namespace Capell\Core\Actions\FirstRun;

use Capell\Core\Actions\PlanSiteSpecAction;
use Capell\Core\Actions\PublishSiteSpecSiteAction;
use Capell\Core\Data\SiteSpec\CapellSiteSpecData;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Support\PageVersionContext;
use Capell\Core\Exceptions\GuidedSetupLogoNotAttachedException;
use Capell\Core\Exceptions\GuidedSetupRefusedException;
use Capell\Core\Exceptions\SiteSpecPublishRefusedException;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\FirstRun\GuidedSetupStateMemo;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Puts the home page guided setup prepared live, once and all or nothing, from the spec stored when
 * the pages were created, so a preset changed or removed since makes no difference. The home page is
 * written and published only while it is still the install's placeholder. The other pages hold advice
 * to the owner, so they stay as they are until a person publishes each one.
 * The site row is locked and re-checked inside the transaction, so a repeated or concurrent request
 * changes nothing. The logo held back since setup is attached after the transaction commits; a
 * failure to attach it leaves the site published and the logo file kept, and is reported.
 */
final class PublishGuidedSetupSiteAction
{
    use AsFake;
    use AsObject;

    /**
     * @throws SiteSpecPublishRefusedException when a page cannot be published; nothing is changed
     * @throws GuidedSetupRefusedException when the site has nothing waiting to be published
     * @throws GuidedSetupLogoNotAttachedException when the site was published but the logo could not be attached
     */
    public function handle(Site $site, Authenticatable $actor): int
    {
        $published = DB::transaction(function () use ($site, $actor): int {
            $locked = Site::query()->lockForUpdate()->whereKey($site->getKey())->firstOrFail();

            throw_unless(ResolveGuidedSetupStateAction::awaitsPublication($locked), GuidedSetupRefusedException::alreadySetUp((int) $locked->getKey()));

            /** @var array<string, mixed> $stored */
            $stored = data_get($locked->meta, 'guided_setup.spec');
            $spec = CapellSiteSpecData::from($stored);

            // Setup writes this text, not the person, so page history does not count it as their edit.
            $published = resolve(PageVersionContext::class)->run(
                PageVersionSource::Import,
                null,
                fn (): int => PublishSiteSpecSiteAction::run($spec, $locked, $actor, $this->homeSlug($spec, $locked)),
            );

            $meta = is_array($locked->refresh()->meta) ? $locked->meta : [];
            data_set($meta, 'guided_setup.published_at', now()->toIso8601String());
            $locked->forceFill(['meta' => $meta])->save();

            // Setup's Publish is a go-live whenever it leaves a public home page, even one the person wrote.
            if (Page::query()->where('site_id', $locked->getKey())->homePage()->published()->exists()) {
                RecordSitePublishedAction::run((int) $locked->getKey(), CarbonImmutable::now());
            }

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

    /** @return list<string> the home page's address in the spec, or none once a person has changed the home page */
    private function homeSlug(CapellSiteSpecData $spec, Site $site): array
    {
        $home = ResolveGuidedSetupStateAction::placeholderHome($site);

        foreach (PlanSiteSpecAction::make()->existingPagesBySlug($spec, $site) as $slug => $found) {
            if ($home instanceof Page && $found['page']->is($home)) {
                return [(string) $slug];
            }
        }

        return [];
    }
}
