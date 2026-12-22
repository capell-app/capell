<?php

declare(strict_types=1);

namespace Capell\Core\Support\PublicRead;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\PublicRead\HidesPublicPageText;
use Capell\Core\Support\Registries\AbstractKeyedRegistry;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Collects the packages that can hide a page's own text from visitors.
 *
 * One package hiding it is enough. A package that throws hides it too, so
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

    /** @param  Pageable<Model>  $page */
    public function isHidden(Pageable $page): bool
    {
        foreach ($this->allItems() as $contributor) {
            try {
                if ($contributor->hidesPublicPageText($page)) {
                    return true;
                }
            } catch (Throwable $throwable) {
                report($throwable);

                return true;
            }
        }

        return false;
    }
}
