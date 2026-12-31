<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Media;

use Spatie\LaravelData\Data;

/** Where a file is used, as far as this person may know it, and whether that is the whole answer. */
final class MediaUseData extends Data
{
    /**
     * @param  list<MediaUsePlaceData>  $places
     * @param  int  $hidden  places that use the file and may only be counted
     * @param  bool  $certain  false when some content could not be read
     */
    public function __construct(
        public readonly array $places = [],
        public readonly int $hidden = 0,
        public readonly bool $certain = true,
        public readonly bool $onlyPages = true,
    ) {}

    public function total(): int
    {
        return count($this->places) + $this->hidden;
    }

    public function preventsDeletion(): bool
    {
        return ! $this->certain || $this->total() > 0;
    }

    /** "Used on 3 pages". */
    public function summary(): string
    {
        $count = ['count' => $this->total()];

        return $this->onlyPages
            ? trans_choice('capell-admin::media_usage.used_on_pages', $this->total(), $count)
            : trans_choice('capell-admin::media_usage.used_in_places', $this->total(), $count);
    }

    /** Whether some use is in an earlier version, which cannot be taken off by hand. */
    public function hasHistory(): bool
    {
        return array_any($this->places, static fn (MediaUsePlaceData $place): bool => $place->inHistory);
    }

    /** Why the file cannot be deleted, and what to do instead. */
    public function reason(bool $replaceable): ?string
    {
        if (! $this->preventsDeletion()) {
            return null;
        }

        if (! $this->certain) {
            return (string) __('capell-admin::media_usage.cannot_tell');
        }

        $used = ['used' => $this->summary()];

        $onlyHistory = $this->hidden === 0 && array_all($this->places, static fn (MediaUsePlaceData $place): bool => $place->inHistory);

        return match (true) {
            // Nothing to take it off: an earlier version cannot be edited.
            $onlyHistory && $replaceable => trans_choice('capell-admin::media_usage.history_replace', $this->total(), $used),
            $onlyHistory => trans_choice('capell-admin::media_usage.history_only', $this->total(), $used),
            $replaceable && $this->onlyPages => trans_choice('capell-admin::media_usage.replace_or_remove_pages', $this->total(), $used),
            $replaceable => trans_choice('capell-admin::media_usage.replace_or_remove_places', $this->total(), $used),
            $this->onlyPages => trans_choice('capell-admin::media_usage.remove_pages', $this->total(), $used),
            default => trans_choice('capell-admin::media_usage.remove_places', $this->total(), $used),
        };
    }
}
