<?php

declare(strict_types=1);

namespace Capell\Core\Support\Media;

use Capell\Core\Contracts\Media\MediaContract;
use Capell\Core\Enums\ImageSourceType;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Media;
use Closure;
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
 * An uploaded picture belongs to the record and is found as a MorphOne finds it. A chosen picture is named by the
 * record in `meta`, under the name of the place: with `_media_id` behind it when it is used straight from Media
 * ({@see PictureInMedia}), with `_id` behind it when it is in the library of a package that brings its own media model
 * (`meta.image_id`, `meta.logo_id`). The one from Media comes first, then the package's, then the upload, and only one
 * that a visitor may see. When none is left, the record has no picture.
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
     * The chosen pictures alone, for a reader that has loaded the uploads already. One query for all records and places
     * together in each library.
     *
     * @param  array<array-key, Model>  $records
     * @param  list<MediaCollectionEnum>  $places
     * @return array<array-key, array<string, Model>> the picture by the position of its record and the place's value
     */
    public static function fromLibrary(array $records, array $places): array
    {
        $pictures = self::fromPackage($records, $places);

        foreach (self::fromMedia($records, $places) as $position => $chosen) {
            $pictures[$position] = [...($pictures[$position] ?? []), ...$chosen];
        }

        return $pictures;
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
     * @param  array<array-key, Model>  $records
     * @param  list<MediaCollectionEnum>  $places
     * @return array<array-key, array<string, Model>>
     */
    private static function fromMedia(array $records, array $places): array
    {
        $chosen = self::chosen($records, $places, PictureInMedia::namedBy(...));

        if ($chosen === []) {
            return [];
        }

        $pictures = Media::query()->with('translations')->whereKey(self::numbersIn($chosen))->get()->keyBy('id');
        $shown = [];

        foreach ($chosen as $position => $numbers) {
            $siteId = PictureInMedia::siteOf($records[$position]);

            foreach ($numbers as $place => $number) {
                $picture = $pictures->get($number);

                if ($picture instanceof Media && PictureInMedia::mayBeShownOn($picture, $siteId)) {
                    $shown[$position][$place] = $picture;
                }
            }
        }

        return $shown;
    }

    /**
     * @param  array<array-key, Model>  $records
     * @param  list<MediaCollectionEnum>  $places
     * @return array<array-key, array<string, Model>>
     */
    private static function fromPackage(array $records, array $places): array
    {
        $library = MediaModel::class();

        // No package brings a library, and a number for one is not a number of Media.
        if (is_a($library, SpatieMedia::class, true) || ! is_a($library, MediaContract::class, true)) {
            return [];
        }

        $chosen = self::chosen($records, $places, self::packageKey(...));

        if ($chosen === []) {
            return [];
        }

        $pictures = MediaModel::query()
            ->whereKey(self::numbersIn($chosen))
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

    /**
     * @param  array<array-key, Model>  $records
     * @param  list<MediaCollectionEnum>  $places
     * @param  Closure(Model, MediaCollectionEnum): ?int  $numberFor
     * @return array<array-key, non-empty-array<string, int>> the number by the position of its record and the place's value
     */
    private static function chosen(array $records, array $places, Closure $numberFor): array
    {
        $chosen = [];

        foreach ($records as $position => $record) {
            foreach ($places as $place) {
                $number = self::usesMedia($record, $place) ? $numberFor($record, $place) : null;

                if ($number !== null) {
                    $chosen[$position][$place->value] = $number;
                }
            }
        }

        return $chosen;
    }

    /**
     * @param  non-empty-array<array-key, non-empty-array<string, int>>  $chosen
     * @return list<int>
     */
    private static function numbersIn(array $chosen): array
    {
        return array_values(array_unique(array_merge(...array_map(array_values(...), array_values($chosen)))));
    }

    /** The picture that was chosen before a link or a file took its place may still be named. */
    private static function usesMedia(Model $record, MediaCollectionEnum $place): bool
    {
        $meta = array_key_exists('meta', $record->getAttributes()) ? $record->getAttribute('meta') : null;
        $source = data_get($meta, $place->value . '_source.type');

        return ! is_string($source) || ImageSourceType::tryFrom($source)?->storesMediaRelation() !== false;
    }

    private static function packageKey(Model $record, MediaCollectionEnum $place): ?int
    {
        // A list may select a few columns only, and strict models throw when a missing one is read.
        $meta = array_key_exists('meta', $record->getAttributes()) ? $record->getAttribute('meta') : null;
        $key = data_get($meta, $place->value . '_id');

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
