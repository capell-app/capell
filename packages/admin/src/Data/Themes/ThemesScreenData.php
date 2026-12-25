<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Themes;

use Spatie\LaravelData\Data;

final class ThemesScreenData extends Data
{
    /**
     * @param  array<int, string>  $sites  The websites the person may look at, by id
     * @param  int|null  $siteId  The website the screen shows
     * @param  ThemeLibraryCardData|null  $current  The theme its visitors see
     * @param  list<ThemeLibraryCardData>  $others  The other themes the person can put to use
     * @param  string|null  $homePictureUrl  Its home page in that theme, for this person only
     * @param  bool  $canSwitch  Whether there is a website whose theme the person may change
     * @param  list<ThemeChangeNoteData>  $notes  What stays different on the website's pages in this theme
     */
    public function __construct(
        public array $sites,
        public ?int $siteId,
        public ?ThemeLibraryCardData $current,
        public array $others,
        public ?string $homePictureUrl,
        public bool $canSwitch,
        public array $notes = [],
    ) {}
}
