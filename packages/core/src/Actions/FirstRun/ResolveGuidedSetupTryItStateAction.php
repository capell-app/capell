<?php

declare(strict_types=1);

namespace Capell\Core\Actions\FirstRun;

use Capell\Core\Data\FirstRun\GuidedSetupTryItStateData;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Reads how far the person has got through guided setup's last step from what already happened,
 * with nothing stored for it: setup's Publish recorded its time, a person's save after that is a
 * revision of the page, and bringing an earlier version back is a rollback revision after that save.
 * Each step counts only once the one before it is done, so the list ticks in order.
 */
final class ResolveGuidedSetupTryItStateAction
{
    use AsFake;
    use AsObject;

    /**
     * The page the last step is about, as setup recorded it when it created the pages: the sample page
     * on the developer track, the home page otherwise. A site set up before the step existed has none,
     * so it is never sent back to a step it never had.
     */
    public static function page(Site $site): ?Page
    {
        $uuid = data_get($site->meta, 'guided_setup.try_it_page_uuid');

        if (! is_string($uuid) || $uuid === '' || blank(data_get($site->meta, 'guided_setup.completed_at'))) {
            return null;
        }

        $page = Page::query()->where('site_id', $site->getKey())->where('uuid', $uuid)->first();

        return $page instanceof Page ? $page : null;
    }

    /**
     * Whether the last step is still open: setup published the site and the person has not finished
     * or put the step aside.
     */
    public static function isOpen(Site $site): bool
    {
        return filled(data_get($site->meta, 'guided_setup.completed_at'))
            && filled(data_get($site->meta, 'guided_setup.published_at'))
            && blank(data_get($site->meta, 'guided_setup.try_it_closed_at'))
            && self::page($site) instanceof Page;
    }

    /** @param  Page|null  $page  The step's page when the caller has already looked it up; it is read from the site otherwise. */
    public function handle(Site $site, ?Authenticatable $actor = null, ?Page $page = null): GuidedSetupTryItStateData
    {
        $page ??= self::page($site);

        if (! $page instanceof Page) {
            return new GuidedSetupTryItStateData;
        }

        $pageUuid = (string) $page->uuid;
        $publishedAt = $this->publishedAt($site);

        if (! $publishedAt instanceof CarbonImmutable) {
            return new GuidedSetupTryItStateData(pageUuid: $pageUuid);
        }

        $edit = PageRevision::query()
            ->where('page_uuid', $pageUuid)
            ->where('is_rollback', false)
            ->where(fn (Builder $query): Builder => $query->whereNull('source')->orWhere('source', PageVersionSource::Edit->value))
            ->when(
                $actor instanceof Authenticatable,
                fn (Builder $query): Builder => $query->where('actor_id', $actor?->getAuthIdentifier()),
                fn (Builder $query): Builder => $query->whereNotNull('actor_id'),
            )
            // From the next whole second: setup's own Publish saves the pages it writes, as the signed-in person,
            // in the same second it records its time, which is kept to the second.
            ->where('occurred_at', '>=', $publishedAt->addSecond())
            ->orderBy('version')
            ->first();

        if (! $edit instanceof PageRevision) {
            return new GuidedSetupTryItStateData(published: true, pageUuid: $pageUuid);
        }

        $restored = PageRevision::query()
            ->where('page_uuid', $pageUuid)
            ->where('is_rollback', true)
            ->where('version', '>', $edit->version)
            ->exists();

        return new GuidedSetupTryItStateData(published: true, edited: true, restored: $restored, pageUuid: $pageUuid);
    }

    private function publishedAt(Site $site): ?CarbonImmutable
    {
        $value = data_get($site->meta, 'guided_setup.published_at');

        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
