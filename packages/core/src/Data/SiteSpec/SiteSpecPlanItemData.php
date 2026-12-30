<?php

declare(strict_types=1);

namespace Capell\Core\Data\SiteSpec;

use Capell\Core\Enums\SiteSpecPlanAction;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/** One thing applying a SiteSpec would do: create, update or leave a page or the theme. */
final class SiteSpecPlanItemData extends Data
{
    public const string NOTE_LIVE_PAGE_HELD = 'live_page_held';

    /** A first install's placeholder home page: kept as it is until the person publishes, without holding anything else back. */
    public const string NOTE_PLACEHOLDER_HOME_KEPT = 'placeholder_home_kept';

    /** Everything the spec would change was changed or made on the site, so all of it stays. */
    public const string NOTE_EDITED_HERE_KEPT = 'edited_here_kept';

    /**
     * @param  string  $kind  What the item is: `page` or `theme`.
     * @param  string  $key  The page slug, or the theme key.
     * @param  list<string>  $changes  The fields an update would change.
     * @param  string|null  $note  Why an item is left alone when the spec differs from it; one of the `NOTE_*` constants.
     * @param  list<SiteSpecPlanChangeData>  $differences  Each changed field with its current and new value, for showing the change before it is applied.
     * @param  list<string>  $kept  The fields that differ from the spec and stay, because the site no longer holds what a spec left there.
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $key,
        public readonly SiteSpecPlanAction $action,
        public readonly array $changes = [],
        public readonly ?string $note = null,
        #[DataCollectionOf(SiteSpecPlanChangeData::class)]
        public readonly array $differences = [],
        public readonly array $kept = [],
    ) {}
}
