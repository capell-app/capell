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
 * Which picture a page has, or another record that keeps its settings in `meta`, such as a site with its logo.
 * Everything that shows such a picture reads its relation (`image`, `logo`), so this is the one place that answers it.
 *
 * An uploaded picture belongs to the record and is found as a MorphOne finds it. A picture chosen from the library of a
 * package that brings its own media model belongs to no record: the record names it in `meta`, under the name of the
 * place with `_id` behind it (`meta.image_id`, `meta.logo_id`). It comes before an upload, and only when a visitor may
 * see it. When it is gone, the record has its uploaded picture, or none.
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
    private MediaCollectionEnum $place = MediaCollectionEnum::Image;

    /**
     * @template TRelated of Model
     * @template TPage of Model
     *
     * @param  class-string<TRelated>  $uploadModel
     * @param  TPage  $page
     * @return self<TRelated, TPage>
     */
    public static function of(Model $page, string $uploadModel, MediaCollectionEnum $place = MediaCollectionEnum::Image): self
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
        $relation->place = $place;
        $relation->where('collection_name', $place->value);

        return $relation;
    }

    /**
     * The pictures from the library alone, for a reader that has loaded the uploads already. One query for all records
     * and places together.
     *
     * @param  array<array-key, Model>  $records
     * @param  list<MediaCollectionEnum>  $places
     * @return array<array-key, array<string, Model>> the picture by the position of its record and the place's value
     */
    public static function fromLibrary(array $records, array $places): array
    {
        $library = MediaModel::class();

        // Core's own media rows belong to the record they were uploaded for, so there is nothing to choose from.
        if (is_a($library, SpatieMedia::class, true) || ! is_a($library, MediaContract::class, true)) {
            return [];
        }

        $chosen = [];

        foreach ($records as $position => $record) {
            foreach ($places as $place) {
                $key = self::chosenKey($record, $place);

                if ($key !== null) {
                    $chosen[$position][$place->value] = $key;
                }
            }
        }

        if ($chosen === []) {
            return [];
        }

        $pictures = MediaModel::query()
            ->whereKey(array_values(array_unique(array_merge(...array_map(array_values(...), array_values($chosen))))))
            ->get()
            ->filter(static fn (Model $picture): bool => $picture instanceof MediaContract
                && str_starts_with($picture->getMimeType(), 'image/')
                && VisitorMedia::mayBeShown($picture))
            // Its words are on its own row. Readers that load a picture's translations find that there are none.
            ->each(static fn (Model $picture): Model => $picture->relationLoaded('translations') || $picture->isRelation('translations')
                ? $picture
                : $picture->setRelation('translations', new EloquentCollection))
            ->keyBy(static fn (Model $picture): string => (string) $picture->getKey());

        return array_filter(array_map(
            static fn (array $keys): array => array_filter(array_map(static fn (int $key): ?Model => $pictures->get((string) $key), $keys)),
            $chosen,
        ));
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

    private static function chosenKey(Model $record, MediaCollectionEnum $place): ?int
    {
        // A list may select a few columns only, and strict models throw when a missing one is read.
        $meta = array_key_exists('meta', $record->getAttributes()) ? $record->getAttribute('meta') : null;
        $key = data_get($meta, $place->value . '_id');
        $source = data_get($meta, $place->value . '_source.type');

        // The picture that was chosen before a link or a file took its place stays named.
        if (is_string($source) && ImageSourceType::tryFrom($source)?->storesMediaRelation() === false) {
            return null;
        }

        return is_numeric($key) && (int) $key > 0 ? (int) $key : null;
    }

    /**
     * @param  array<int, Model>  $records
     * @return array<int, Model> the picture by the position of its record
     */
    private function chosenFromLibrary(array $records): array
    {
        return array_map(fn (array $pictures): Model => $pictures[$this->place->value], self::fromLibrary($records, [$this->place]));
    }
}
