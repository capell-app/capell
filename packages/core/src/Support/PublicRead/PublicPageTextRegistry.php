<?php

declare(strict_types=1);

namespace Capell\Core\Support\PublicRead;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\PublicRead\HidesPublicPageText;
use Capell\Core\Support\Registries\AbstractKeyedRegistry;
use Illuminate\Database\Eloquent\Model;
use Throwable;
use UnexpectedValueException;

/**
 * Collects the packages that can hide a page's own text from visitors.
 *
 * One package hiding it is enough. A package that throws, or answers for the
 * wrong number of pages, hides the text of every page it was asked about, so
 * text is left out rather than published when nobody can say it is visible.
 *
 * @experimental
 *
 * @extends AbstractKeyedRegistry<HidesPublicPageText>
 */
final class PublicPageTextRegistry extends AbstractKeyedRegistry
{
    public function register(HidesPublicPageText $contributor): self
    {
        $this->setItem($contributor->key(), $contributor);

        return $this;
    }

    /** Whether nothing can hide a page's text. */
    public function isEmpty(): bool
    {
        return $this->allItems() === [];
    }

    /** @param  Pageable<Model>  $page */
    public function isHidden(Pageable $page): bool
    {
        return $this->areHidden([$page])[0];
    }

    /**
     * @param  list<Pageable<Model>>  $pages
     * @return list<bool> one answer per page, in order
     */
    public function areHidden(array $pages): array
    {
        $hidden = array_fill(0, count($pages), false);

        if ($pages === []) {
            return $hidden;
        }

        foreach ($this->allItems() as $contributor) {
            try {
                $answers = $contributor->hidesPublicPageText($pages);

                throw_if(
                    count($answers) !== count($pages),
                    UnexpectedValueException::class,
                    sprintf('%s answered for %d of %d pages.', $contributor->key(), count($answers), count($pages)),
                );
            } catch (Throwable $throwable) {
                resolve(PublicPageTextFailures::class)->report($contributor->key(), $throwable);

                return array_fill(0, count($pages), true);
            }

            $hidden = array_map(static fn (bool $already, bool $answer): bool => $already || $answer, $hidden, array_values($answers));
        }

        return $hidden;
    }
}
