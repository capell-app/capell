<?php

declare(strict_types=1);

namespace Capell\Core\Support\Media;

use Capell\Core\Contracts\Media\MediaContract;
use Capell\Core\Enums\ImageSourceType;
use Capell\Core\Enums\MediaCollectionEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Override;
use Spatie\MediaLibrary\MediaCollections\Models\Media as SpatieMedia;

/**
 * Which picture a page has. Everything that shows a page's picture reads the `image` relation, so this is the one
 * place that answers it.
 *
 * An uploaded picture belongs to the page and is found as a MorphOne finds it. A picture chosen from the library of a
 * package that brings its own media model belongs to no page: the page names it in `meta.image_id`. It comes before an
 * upload, and only when a visitor may see it. When it is gone, the page has its uploaded picture, or none.
 *
 * Queries on the relation, such as whereHas() and exists(), see uploaded pictures only: use the relation's value to
 * ask whether a page has a picture.
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends MorphOne<TRelatedModel, TDeclaringModel>
 */
final class PagePicture extends MorphOne
{
    /**
     * @template TRelated of Model
     * @template TPage of Model
     *
     * @param  class-string<TRelated>  $uploadModel
     * @param  TPage  $page
     * @return self<TRelated, TPage>
     */
    public static function of(Model $page, string $uploadModel): self
    {
        $upload = new $uploadModel;
        $upload->setConnection($upload->getConnectionName() ?? $page->getConnectionName());

        /** @var Builder<TRelated> $query */
        $query = $upload->newQuery();

        $relation = new self(
            $query,
            $page,
            $upload->qualifyColumn('model_type'),
            $upload->qualifyColumn('model_id'),
            $page->getKeyName(),
        );
        $relation->where('collection_name', MediaCollectionEnum::Image->value);

        return $relation;
    }

    #[Override]
    public function getResults(): mixed
    {
        /** @var TRelatedModel|null $picture */
        $picture = $this->chosenFromLibrary([$this->parent])[0] ?? parent::getResults();

        return $picture;
    }

    /**
     * @param  array<int, TDeclaringModel>  $models
     * @param  EloquentCollection<int, TRelatedModel>  $results
     * @param  string  $relation
     * @return array<int, TDeclaringModel>
     */
    #[Override]
    public function match(array $models, EloquentCollection $results, $relation): array
    {
        $models = parent::match($models, $results, $relation);

        foreach ($this->chosenFromLibrary($models) as $position => $picture) {
            $models[$position]->setRelation($relation, $picture);
        }

        return $models;
    }

    /**
     * One query for all pages together.
     *
     * @param  array<int, Model>  $pages
     * @return array<int, Model> the picture by the position of its page
     */
    private function chosenFromLibrary(array $pages): array
    {
        $library = MediaModel::class();

        // Core's own media rows belong to the record they were uploaded for, so there is nothing to choose from.
        if (is_a($library, SpatieMedia::class, true) || ! is_a($library, MediaContract::class, true)) {
            return [];
        }

        $keys = array_filter(array_map($this->chosenKey(...), $pages));

        if ($keys === []) {
            return [];
        }

        $pictures = MediaModel::query()
            ->whereKey(array_values(array_unique($keys)))
            ->get()
            ->filter(static fn (Model $picture): bool => $picture instanceof MediaContract
                && str_starts_with($picture->getMimeType(), 'image/')
                && VisitorMedia::mayBeShown($picture))
            // Its words are on its own row. Readers that load a picture's translations find that there are none.
            ->each(static fn (Model $picture): Model => $picture->relationLoaded('translations') || $picture->isRelation('translations')
                ? $picture
                : $picture->setRelation('translations', new EloquentCollection))
            ->keyBy(static fn (Model $picture): string => (string) $picture->getKey());

        return array_filter(array_map(static fn (int $key): ?Model => $pictures->get((string) $key), $keys));
    }

    private function chosenKey(Model $page): ?int
    {
        // A list may select a few columns only, and strict models throw when a missing one is read.
        $meta = array_key_exists('meta', $page->getAttributes()) ? $page->getAttribute('meta') : null;
        $key = data_get($meta, 'image_id');
        $source = data_get($meta, 'image_source.type');

        // The picture that was chosen before a link or a file took its place stays named.
        if (is_string($source) && ImageSourceType::tryFrom($source)?->storesMediaRelation() === false) {
            return null;
        }

        return is_numeric($key) && (int) $key > 0 ? (int) $key : null;
    }
}
