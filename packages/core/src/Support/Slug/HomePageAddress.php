<?php

declare(strict_types=1);

namespace Capell\Core\Support\Slug;

use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Illuminate\Database\Eloquent\Builder;

/** The home page is at the start of each language's own address, not at an address made from its title. */
final class HomePageAddress
{
    public const string SLUG = '/';

    /** Whether a new translation of this page belongs there: it does in another language, and no page has the place yet. */
    public static function isFor(Page $page, int $languageId): bool
    {
        if ($page->parent_id !== null) {
            return false;
        }

        $isHomeElsewhere = $page->translations()
            ->where('language_id', '!=', $languageId)
            ->where('meta->slug', self::SLUG)
            ->exists();

        return $isHomeElsewhere && Translation::query()
            ->where('language_id', $languageId)
            ->where('meta->slug', self::SLUG)
            ->whereHasMorph('translatable', [Page::class], static fn (Builder $pages): Builder => $pages
                ->where('site_id', $page->site_id)
                ->whereKeyNot($page->getKey()))
            ->doesntExist();
    }
}
