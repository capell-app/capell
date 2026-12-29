<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Media;

use Capell\Core\Data\Media\StandardVideoData;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Records the standard videos of a site as files in use, so the library shows where they are
 * used, a clean-up keeps them and a change to one follows the site's review rules.
 */
final class SyncStandardVideoUsageAction
{
    use AsFake;
    use AsObject;

    /** @param array<array-key, mixed>|null $metaBefore what the site had chosen before, so only its own records go */
    public function handle(Site $site, ?array $metaBefore = null): void
    {
        $type = (new Media)->getMorphClass();
        $chosen = array_map(strval(...), StandardVideoData::fromMeta($site->meta)->mediaIds());
        $before = array_map(strval(...), StandardVideoData::fromMeta($metaBefore)->mediaIds());

        if ($chosen === $before) {
            return;
        }

        $recorded = AssetAttachment::query()
            ->where('related_type', $site->getMorphClass())
            ->where('related_id', (string) $site->getKey())
            ->where('asset_type', $type);

        (clone $recorded)->whereIn('asset_id', array_diff($before, $chosen))->delete();

        foreach (array_diff($chosen, (clone $recorded)->pluck('asset_id')->map(strval(...))->all()) as $mediaId) {
            AssetAttachment::query()->create([
                'related_type' => $site->getMorphClass(),
                'related_id' => (string) $site->getKey(),
                'asset_type' => $type,
                'asset_id' => $mediaId,
                'order' => 0,
            ]);
        }
    }
}
