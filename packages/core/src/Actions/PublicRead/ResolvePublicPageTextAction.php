<?php

declare(strict_types=1);

namespace Capell\Core\Actions\PublicRead;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\PublicRead\PublicPageTextData;
use Capell\Core\Models\Translation;
use Capell\Core\Support\PublicRead\PublicPageTextRegistry;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Returns the page text that may be published outside the rendered page.
 *
 * Read a page's body, summary and description through this action before
 * publishing them. A summary or description somebody typed is kept when the
 * body is hidden; one that would be made from the body is not. The models are
 * never changed, so hidden text cannot be lost by a later save.
 *
 * For a list, ask PublicPageTextRegistry::areHidden() once and pass each answer.
 *
 * @experimental
 *
 * @method static PublicPageTextData run(Pageable<Model> $page, ?Translation $translation, ?bool $hidden = null)
 */
final class ResolvePublicPageTextAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly PublicPageTextRegistry $registry) {}

    /** @param  Pageable<Model>  $page */
    public function handle(Pageable $page, ?Translation $translation, ?bool $hidden = null): PublicPageTextData
    {
        if (! $translation instanceof Translation) {
            return new PublicPageTextData;
        }

        if ($hidden ?? $this->registry->isHidden($page)) {
            return new PublicPageTextData(
                summary: $this->typed($translation, 'summary'),
                description: $this->typed($translation, 'description'),
            );
        }

        return new PublicPageTextData(
            content: $translation->content,
            summary: $translation->summary,
            description: $translation->meta_description,
        );
    }

    private function typed(Translation $translation, string $key): ?string
    {
        $value = $translation->meta[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
