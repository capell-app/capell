<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Media;

use Capell\Admin\Data\Media\MediaHealthRepairResultData;
use Capell\Admin\Enums\MediaHealthRepairEnum;
use Capell\Core\Models\Media;
use Capell\Core\Support\Media\MediaLinkedInText;
use Capell\Core\Support\Media\MediaUse;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class RepairMediaHealthAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  Collection<int, Media>  $selectedMedia
     */
    public function handle(
        Collection $selectedMedia,
        Authenticatable $actor,
        MediaHealthRepairEnum $repair,
    ): MediaHealthRepairResultData {
        $selectedIds = $selectedMedia->modelKeys();

        /** @var Collection<int, Media> $media */
        $media = SiteAccess::current()->scopeMedia(
            SiteAccess::current()->query(Media::class)->with('translations.language'),
        )
            ->whereKey($selectedIds)
            ->get()
            ->keyBy(fn (Media $record): int => (int) $record->getKey());

        $unknownOwners = $this->loadOwners($media);
        $unreadableTable = null;
        $kept = $repair === MediaHealthRepairEnum::DeleteUnused ? [...$unknownOwners, ...MediaLinkedInText::keysAmong($media->except($unknownOwners), $unreadableTable)] : [];
        $repaired = 0;
        $skipped = [];

        foreach ($selectedIds as $selectedId) {
            $record = $media->get((int) $selectedId);

            if (! $record instanceof Media) {
                $skipped[] = ['id' => (int) $selectedId, 'reason' => 'inaccessible'];

                continue;
            }

            $permission = $repair === MediaHealthRepairEnum::DeleteUnused ? 'delete' : 'update';

            if (! Gate::forUser($actor)->allows($permission, $record)) {
                $skipped[] = ['id' => (int) $selectedId, 'reason' => Gate::forUser($actor)->allows('awaitsPublisher', $record) ? 'needs_review' : 'unauthorized'];

                continue;
            }

            $result = match ($repair) {
                MediaHealthRepairEnum::MarkDecorative => $this->markDecorative($record),
                MediaHealthRepairEnum::DeleteUnused => $this->deleteUnused($record, $kept),
            };

            if ($result === null) {
                $repaired++;

                continue;
            }

            $skipped[] = ['id' => (int) $selectedId, 'reason' => $result];
        }

        return new MediaHealthRepairResultData(
            repaired: $repaired,
            skipped: $skipped,
            unreadableTable: $unreadableTable,
        );
    }

    /**
     * The record a file belongs to may come from a package that is no longer installed. Such a file is left alone, and
     * the others still go ahead.
     *
     * @param  Collection<int, Media>  $media
     * @return list<int> the keys of the files whose record cannot be loaded
     */
    private function loadOwners(Collection $media): array
    {
        $unknown = $media->filter(
            static fn (Media $file): bool => $file->model_type !== null && ! MediaUse::canReadOwners($file->model_type),
        );
        $media->diff($unknown)->load('model');
        $unknown->each(static fn (Media $file): Media => $file->setRelation('model', null));

        return array_values(array_map(static fn (Media $file): int => (int) $file->getKey(), $unknown->all()));
    }

    private function markDecorative(Media $media): ?string
    {
        $state = BuildMediaHealthStateAction::run($media);

        if (! $state->missingAlt) {
            return 'not_missing_alt';
        }

        if (! $media->isImage()) {
            return 'not_an_image';
        }

        $metadata = $media->localizedMetadata();

        if ($metadata->languageId === null) {
            return 'missing_language';
        }

        $translation = $media->translations->firstWhere('language_id', $metadata->languageId);

        if ($translation === null) {
            return 'missing_translation';
        }

        $meta = is_array($translation->meta) ? $translation->meta : [];
        unset($meta['alt']);
        $meta['decorative'] = true;

        $translation->forceFill(['meta' => $meta])->save();

        return null;
    }

    /**
     * Checked again for each file, on every site and not only the ones this person can open.
     *
     * @param  list<int>  $kept  files linked from text, and files whose use cannot be worked out
     */
    private function deleteUnused(Media $media, array $kept): ?string
    {
        if (in_array($media->getKey(), $kept, true) || MediaUse::isUsed($media)) {
            return 'in_use';
        }

        return $media->delete() ? null : 'delete_failed';
    }
}
