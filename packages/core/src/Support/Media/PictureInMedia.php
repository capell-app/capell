<?php

declare(strict_types=1);

namespace Capell\Core\Support\Media;

use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A picture that a page, or a site for its logo, uses straight from Media, without a copy. It names it in its settings, under the name of
 * the place with `_media_id` behind it (`meta.image_media_id`): always a number of Core's own media table.
 *
 * `meta.image_id` is another thing: a number in the library of a package that brings its own media model. Both
 * libraries count from 1, so a number is never looked up in the other one.
 *
 * Only a picture that the page's own site keeps in Media may be named. One that was uploaded for another page goes
 * when that page changes it, and another site's picture is not this site's to show.
 */
final class PictureInMedia
{
    /** The collection of a site's files in Media. */
    public const string COLLECTION = 'uploads';

    /** @var list<MediaCollectionEnum> The pictures a site has of its own. */
    public const array PLACES_OF_A_SITE = [MediaCollectionEnum::Image, MediaCollectionEnum::Logo, MediaCollectionEnum::LogoInverted];

    private const string KEY_ENDING = '_media_id';

    public static function keyFor(MediaCollectionEnum $place): string
    {
        return $place->value . self::KEY_ENDING;
    }

    /** The number a record names for the place, whether or not the picture is there and may be shown. */
    public static function namedBy(Model $record, MediaCollectionEnum $place = MediaCollectionEnum::Image): ?int
    {
        // A list may select a few columns only, and strict models throw when a missing one is read.
        $meta = array_key_exists('meta', $record->getAttributes()) ? $record->getAttribute('meta') : null;

        return self::number(data_get($meta, self::keyFor($place)));
    }

    /** The site whose pictures a record may use, if it belongs to one. */
    public static function siteOf(Model $record): ?int
    {
        return self::number($record instanceof Site ? $record->getKey() : $record->getAttributes()['site_id'] ?? null);
    }

    public static function belongsTo(Media $picture, ?int $siteId): bool
    {
        return $siteId !== null
            && $picture->getAttribute('model_type') === (new Site)->getMorphClass()
            && self::number($picture->getAttribute('model_id')) === $siteId
            && $picture->collection_name === self::COLLECTION;
    }

    public static function mayBeShownOn(Media $picture, ?int $siteId): bool
    {
        return self::belongsTo($picture, $siteId) && $picture->isImage() && VisitorMedia::mayBeShown($picture);
    }

    /** Whether every page of its site can show the file, because the site itself names it, such as for its logo. */
    public static function isNamedByItsSite(Media $picture): bool
    {
        $siteId = self::number($picture->getAttribute('model_id'));

        if (! self::belongsTo($picture, $siteId)) {
            return false;
        }

        $site = Site::query()->withoutGlobalScopes()->find($siteId, ['id', 'meta']);

        return $site instanceof Site && array_any(
            self::PLACES_OF_A_SITE,
            static fn (MediaCollectionEnum $place): bool => self::namedBy($site, $place) === (int) $picture->getKey(),
        );
    }

    /**
     * The pictures an editor of the site can choose from.
     *
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public static function offeredTo(Builder $query, int $siteId): Builder
    {
        $publicDisks = VisitorMedia::publicDisks();

        return $query
            ->where($query->qualifyColumn('model_type'), (new Site)->getMorphClass())
            ->where($query->qualifyColumn('model_id'), $siteId)
            ->where($query->qualifyColumn('collection_name'), self::COLLECTION)
            ->whereLike($query->qualifyColumn('mime_type'), 'image/%')
            ->whereIn($query->qualifyColumn('disk'), $publicDisks)
            ->where(static fn (Builder $conversions): Builder => $conversions
                ->whereNull($query->qualifyColumn('conversions_disk'))
                ->orWhereIn($query->qualifyColumn('conversions_disk'), ['', ...$publicDisks]));
    }

    /**
     * The numbers that stored settings name, such as the settings of a page, of a draft or of a copy held for review.
     *
     * @return list<int>
     */
    public static function namedIn(string $text): array
    {
        // JSON inside JSON has a backslash before each quote.
        if (! str_contains($text, self::KEY_ENDING)
            || preg_match_all('~(?:image|logo|logo_inverted)' . self::KEY_ENDING . '\\\\*"\s*:\s*\\\\*"?(\d{1,18})\b~', $text, $named) < 1) {
            return [];
        }

        return array_values(array_unique(array_map(intval(...), $named[1])));
    }

    private static function number(mixed $value): ?int
    {
        return (is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value > 0 ? (int) $value : null;
    }
}
