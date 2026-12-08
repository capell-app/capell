<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Media;

use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Gives every item of one upload the same title, alt text and rights credit
 * in the default language. Blank values are skipped, so an item keeps what it
 * already had; alt text is only written to images.
 */
final class ApplyMediaBatchMetadataAction
{
    use AsFake;
    use AsObject;

    /** @param list<int> $mediaIds */
    public function handle(array $mediaIds, ?string $title, ?string $alt, ?string $credit): int
    {
        $title = $this->clean($title);
        $alt = $this->clean($alt);
        $credit = $this->clean($credit);

        if ($mediaIds === [] || ($title === null && $alt === null && $credit === null)) {
            return 0;
        }

        $languageId = Language::query()->orderByDesc('default')->ordered()->value('id');

        if ($languageId === null) {
            return 0;
        }

        $updated = 0;

        foreach (SiteAccess::current()->scopeMedia(SiteAccess::current()->query(Media::class))->whereKey($mediaIds)->get() as $media) {
            if (! $media instanceof Media) {
                continue;
            }

            if (! Gate::allows('update', $media)) {
                continue;
            }

            $translation = Translation::query()->firstOrNew([
                'language_id' => $languageId,
                'translatable_type' => $media->getMorphClass(),
                'translatable_id' => $media->getKey(),
            ]);
            $meta = is_array($translation->meta) ? $translation->meta : [];

            if ($alt !== null && $media->isImage()) {
                $meta['alt'] = $alt;
            }

            if ($credit !== null) {
                $meta['credit'] = $credit;
            }

            if ($title !== null) {
                $translation->title = $title;
            }

            $translation->meta = $meta;
            $translation->save();
            $updated++;
        }

        return $updated;
    }

    private function clean(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 255);
    }
}
