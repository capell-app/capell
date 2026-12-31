<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Media;

use Capell\Admin\Data\Media\MediaHealthStateData;
use Capell\Admin\Support\Media\MediaDuplicateIndex;
use Capell\Admin\Support\Media\MediaOwnerUsage;
use Capell\Admin\Support\Media\MediaUseFinder;
use Capell\Core\Models\Media;
use Capell\Core\Support\Media\MediaUse;
use Capell\Core\Support\Permissions\SiteAccess;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildMediaHealthStateAction
{
    use AsFake;
    use AsObject;

    public function handle(Media $media): MediaHealthStateData
    {
        $metadata = $media->localizedMetadata();
        $usageCount = $this->usageCount($media);

        return new MediaHealthStateData(
            usageCount: $usageCount,
            missingAlt: $media->isImage() && ! $metadata->decorative && blank($metadata->alt),
            missingRights: blank($metadata->credit),
            duplicate: resolve(MediaDuplicateIndex::class)->contains($media),
            unused: $usageCount === 0 && ! $this->isUsedOutOfSight($media),
        );
    }

    /** The count covers what this person can open; a file another site uses is still in use. */
    private function isUsedOutOfSight(Media $media): bool
    {
        return (bool) ($media->getAttributes()['is_used'] ?? MediaUse::isUsed($media))
            || in_array((int) $media->getKey(), resolve(MediaUseFinder::class)->linkedKeys(), true);
    }

    private function usageCount(Media $media): int
    {
        $attributes = $media->getAttributes();
        $projectedCount = $attributes['tracked_usage_count'] ?? null;

        return is_numeric($projectedCount)
            ? (int) $projectedCount
            : SiteAccess::current()->trackedUsageCount($media) + MediaOwnerUsage::count($media);
    }
}
