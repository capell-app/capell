<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Dashboard;

use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\FirstRun\SitePublicationMilestones;
use Capell\Core\Support\Permissions\SiteAccess;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The first site a person put live here in the last weeks, for somebody who may manage it. Demo sites, sites
 * with a local address only and home pages that nobody but an install or import touched do not count. A site
 * that went live long ago is not asked about either, so an upgrade does not bring the question up.
 *
 * @method static Site|null run(Authenticatable $actor)
 */
final class ResolveFirstPublishedSiteAction
{
    use AsFake;
    use AsObject;

    private const int RECENT_DAYS = 30;

    /** Endings that never lead to a public site. */
    private const array LOCAL_ENDINGS = ['.localhost', '.test', '.local', '.example', '.invalid', '.internal', '.lan', '.home.arpa'];

    public function handle(Authenticatable $actor): ?Site
    {
        if (app()->isLocal()) {
            return null;
        }

        // Once the first site is old it stays old, so an install with many sites is not read at every opening of the dashboard.
        $isOldKey = 'capell-admin.first-published-site-is-old.' . hash('xxh128', $actor::class . '|' . $actor->getAuthIdentifier());

        if (Cache::has($isOldKey)) {
            return null;
        }

        $access = SiteAccess::forActor($actor, acrossAssignedSites: true);

        $first = $access->query(Site::class)->excludingPreview()
            ->whereNotNull('meta->first_run->published_at')
            ->with('siteDomains')
            ->get()
            ->reject(static fn (Site $site): bool => data_get($site->meta, 'demo_kit.provisioned') === true)
            ->filter(fn (Site $site): bool => $this->hasPublicAddress($site))
            ->sortBy(fn (Site $site): int => $this->publishedAt($site)->getTimestamp())
            ->first();

        if ($first instanceof Site && $this->publishedAt($first)->lessThanOrEqualTo(CarbonImmutable::now()->subDays(self::RECENT_DAYS))) {
            Cache::put($isOldKey, true, now()->addDay());

            return null;
        }

        return $first instanceof Site
            && SiteResource::canEdit($first)
            && ! $this->publicForLongWithoutDate($access, $first)
            && $this->publishedByPerson($access, $first)
                ? $first
                : null;
    }

    private function publishedAt(Site $site): CarbonImmutable
    {
        return CarbonImmutable::parse((string) data_get($site->meta, SitePublicationMilestones::META_KEY));
    }

    /**
     * A home page without a start of visibility has been public since it was made, and an upgrade records such a
     * site as live from the day of the upgrade.
     */
    private function publicForLongWithoutDate(SiteAccess $access, Site $site): bool
    {
        return blank(data_get($site->meta, 'guided_setup.published_at'))
            && $access->query(Page::class)
                ->where('site_id', $site->getKey())
                ->homePage()
                ->whereNull('visible_from')
                ->where('created_at', '<', CarbonImmutable::now()->subDays(self::RECENT_DAYS))
                ->exists();
    }

    private function hasPublicAddress(Site $site): bool
    {
        return $site->siteDomains->contains(
            fn (SiteDomain $domain): bool => (bool) $domain->status && ! $this->isLocalHost((string) parse_url($domain->full_url, PHP_URL_HOST)),
        );
    }

    private function isLocalHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]. '));

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }

        // A name without a dot is a machine on the same network.
        return ! str_contains($host, '.')
            || array_any(self::LOCAL_ENDINGS, static fn (string $ending): bool => str_ends_with($host, $ending));
    }

    /** Guided setup's Publish leaves no revision of a person, so its own mark counts too. */
    private function publishedByPerson(SiteAccess $access, Site $site): bool
    {
        return filled(data_get($site->meta, 'guided_setup.published_at'))
            || $access->query(PageRevision::class)
                ->whereIn('page_uuid', $access->query(Page::class)->where('site_id', $site->getKey())->homePage()->select('uuid'))
                ->whereNotNull('actor_id')
                ->where('is_rollback', false)
                ->where(static fn (Builder $query): Builder => $query->whereNull('source')
                    ->orWhereIn('source', [PageVersionSource::Edit->value, PageVersionSource::Publish->value]))
                ->exists();
    }
}
