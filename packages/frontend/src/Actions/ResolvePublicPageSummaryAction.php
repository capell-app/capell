<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Actions\PublicRead\ResolvePublicPageTextAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Translation;
use Capell\Core\Support\PublicRead\PublicPageTextRegistry;
use Capell\Frontend\Support\View\PublicPageRelations;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Returns the summary a listed page may show on its card or link.
 *
 * Cards are built while a page renders, when no query may run, so only what is
 * already loaded is read. Without its layout nobody can say whether a page's
 * text is hidden, and only a summary somebody typed is shown.
 *
 * For a list, ask areTextsHidden() once and pass each answer.
 *
 * @method static string|null run(?object $item, ?bool $hidden = null)
 */
final class ResolvePublicPageSummaryAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly PublicPageTextRegistry $registry) {}

    public function handle(?object $item, ?bool $hidden = null): ?string
    {
        $translation = PublicPageRelations::loaded($item, 'translation');

        if (! $item instanceof Pageable || ! $translation instanceof Translation) {
            return $translation->summary ?? null;
        }

        return ResolvePublicPageTextAction::run($item, $translation, $hidden ?? $this->areTextsHidden([$item])[0])->summary;
    }

    /**
     * @param  iterable<mixed, object|null>  $items
     * @return list<bool> one answer per item, in order
     */
    public function areTextsHidden(iterable $items): array
    {
        $hidden = [];
        $answerable = [];

        foreach ($items as $item) {
            $position = count($hidden);
            // Withheld until answered, unless nothing can hide a page's text.
            $hidden[] = $item instanceof Pageable && ! $this->registry->isEmpty();

            if ($item instanceof Pageable && $this->hasLayout($item)) {
                $answerable[$position] = $item;
            }
        }

        $answers = $this->registry->areHidden(array_values($answerable));

        foreach (array_keys($answerable) as $index => $position) {
            $hidden[$position] = $answers[$index];
        }

        return array_values($hidden);
    }

    /** @param  Pageable<Model>  $page */
    private function hasLayout(Pageable $page): bool
    {
        return ! $page instanceof Model || ! $page->exists || $page->relationLoaded('layout');
    }
}
