<?php

declare(strict_types=1);

namespace Capell\Core\Listeners;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Slug\HomePageAddress;
use Capell\Core\Support\Slug\SlugGenerator;
use Illuminate\Database\Eloquent\Model;

final class PageTranslationCreatingListener
{
    public function __invoke(Translation $translation): void
    {
        if (! $translation->isPageable()) {
            return;
        }

        /** @var Pageable<Model>&Model $page */
        $page = $translation->translatable()->first();

        if (! $page instanceof Model || ! $page instanceof Pageable) {
            return;
        }

        $translation->setRelation('translatable', $page);

        if ($translation->title === null) {
            $translation->title = $page->name;
        }

        $meta = $translation->meta ?? [];
        $slug = $translation->slug;

        if ($slug === null) {
            $slug = $page instanceof Page && HomePageAddress::isFor($page, (int) $translation->language_id)
                ? HomePageAddress::SLUG
                : SlugGenerator::slug($translation->title);
        }

        $meta['slug'] = $slug !== '/' ? trim($slug, '/') : $slug;

        $translation->meta = $meta;
    }
}
