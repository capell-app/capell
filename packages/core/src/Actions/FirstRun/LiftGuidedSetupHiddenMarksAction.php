<?php

declare(strict_types=1);

namespace Capell\Core\Actions\FirstRun;

use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Support\PageVersionContext;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Setup used to mark each page it made as hidden from search engines and lift the mark only when it published
 * the page itself. The pages are now published by hand, so the mark is lifted from the pages setup recorded as
 * its own. Only the exact words setup wrote are lifted: a choice a person or an extension stored stays.
 */
final class LiftGuidedSetupHiddenMarksAction
{
    use AsFake;
    use AsObject;

    /** What setup wrote, and nothing else in Capell writes for a person's choice. */
    private const string MARK = 'noindex,nofollow';

    /** @return int how many pages were changed */
    public function handle(Site $site): int
    {
        $pages = Page::query()
            ->where('site_id', $site->getKey())
            ->whereIn('uuid', ResolveGuidedSetupStateAction::setupPageUuids($site))
            ->with('translations')
            ->get()
            ->filter(fn (Page $page): bool => ($page->meta['robots'] ?? null) === self::MARK);

        // Setup's own mark, not the person's edit, so page history does not count it as one.
        resolve(PageVersionContext::class)->run(PageVersionSource::Import, null, fn () => DB::transaction(function () use ($pages): void {
            foreach ($pages as $page) {
                $meta = $page->meta ?? [];
                unset($meta['robots']);
                $page->forceFill(['meta' => [...$meta, 'noindex' => false]])->save();

                foreach ($page->translations as $translation) {
                    if (($translation->meta['robots'] ?? null) === self::MARK) {
                        $translation->forceFill(['meta' => [...$translation->meta, 'robots' => 'index,follow']])->save();
                    }
                }
            }
        }));

        return $pages->count();
    }
}
