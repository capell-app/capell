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
            ->get();

        // Setup's own mark, not the person's edit, so page history does not count it as one.
        return resolve(PageVersionContext::class)->run(PageVersionSource::Import, null, fn (): int => DB::transaction(
            fn (): int => $pages->filter($this->lift(...))->count(),
        ));
    }

    /**
     * Lifts the mark on the page and on each of its texts by itself: no form shows the one on a text, so it
     * would stay when a person clears the page's own. A page they still hide stays hidden by its own choice.
     */
    private function lift(Page $page): bool
    {
        $lifted = false;

        if (($page->meta['robots'] ?? null) === self::MARK) {
            $meta = $page->meta ?? [];
            unset($meta['robots']);
            $page->forceFill(['meta' => [...$meta, 'noindex' => false]])->save();
            $lifted = true;
        }

        foreach ($page->translations as $translation) {
            if (($translation->meta['robots'] ?? null) === self::MARK) {
                $translation->forceFill(['meta' => [...$translation->meta, 'robots' => 'index,follow']])->save();
                $lifted = true;
            }
        }

        return $lifted;
    }
}
