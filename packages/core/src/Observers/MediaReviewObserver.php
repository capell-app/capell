<?php

declare(strict_types=1);

namespace Capell\Core\Observers;

use Capell\Core\Models\Media;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\MediaReviewGuard;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Keeps a file on something visitors see, and its words, to people who may publish there, whichever screen, import or
 * tool makes the change. {@see MediaReviewGuard} holds the rule.
 */
final class MediaReviewObserver
{
    /** Written by the server as it makes smaller copies; the picture itself does not change. */
    private const array DERIVED = ['generated_conversions', 'responsive_images', 'updated_at'];

    /** What the file's own address answers with. A link pasted into text shows it too. */
    private const array SERVED = ['file_name', 'disk', 'conversions_disk', 'custom_properties', 'manipulations', 'model_type', 'model_id', 'collection_name', 'uuid'];

    public static function guardTranslation(Translation $translation): void
    {
        // Words held for review with a copy. Live words stay guarded, also when they would be turned into held ones.
        if (PageReviewGuard::isStagedCopy($translation) && (int) $translation->getRawOriginal('workspace_id', 1) > 0) {
            return;
        }

        $type = $translation->getAttribute('translatable_type');

        if (! is_string($type) || ! is_a(Relation::getMorphedModel($type) ?? $type, Media::class, true)) {
            return;
        }

        $media = Media::query()->withoutGlobalScopes()->find($translation->getAttribute('translatable_id'));

        if ($media instanceof Media) {
            MediaReviewGuard::refuseUnreviewedChange($media);
        }
    }

    public function creating(Media $media): void
    {
        MediaReviewGuard::refuseUnreviewedChange($media);
    }

    public function updating(Media $media): void
    {
        $changed = array_diff(array_keys($media->getDirty()), self::DERIVED);

        if ($changed === []) {
            return;
        }

        $before = (clone $media)->setRawAttributes($media->getRawOriginal(), true);
        MediaReviewGuard::refuseUnreviewedChange($before, includingPastedLinks: array_intersect($changed, self::SERVED) !== []);

        // Moved to another record, or from a held copy to the live page: the review there counts as well.
        if ($media->isDirty(['model_type', 'model_id', 'collection_name', 'workspace_id'])) {
            MediaReviewGuard::refuseUnreviewedChange($media);
        }
    }

    public function deleting(Media $media): void
    {
        MediaReviewGuard::refuseUnreviewedChange($media, includingPastedLinks: true);
    }

    public function restoring(Media $media): void
    {
        MediaReviewGuard::refuseUnreviewedChange($media, includingPastedLinks: true);
    }
}
