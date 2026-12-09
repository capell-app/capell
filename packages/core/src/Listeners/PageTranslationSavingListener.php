<?php

declare(strict_types=1);

namespace Capell\Core\Listeners;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Illuminate\Database\Eloquent\Model;

/**
 * A new slug on a page rewrites the address of everything beneath it, so it is refused, before
 * the row is written, when someone whose changes need review would change a page visitors see
 * or one with such a page beneath it. See {@see PageReviewGuard}.
 */
final class PageTranslationSavingListener
{
    public function __invoke(Translation $translation): void
    {
        if (! $translation->exists || ! $translation->isPage() || ! $translation->isDirty('meta')) {
            return;
        }

        $original = $translation->getOriginal('meta');

        if (data_get($original, 'slug') === $translation->slug) {
            return;
        }

        $page = $translation->translatable()->first();

        if ($page instanceof Model && $page instanceof Pageable) {
            PageReviewGuard::refuseUnreviewedChange($page);
        }
    }
}
