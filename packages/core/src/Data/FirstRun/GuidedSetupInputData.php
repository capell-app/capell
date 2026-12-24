<?php

declare(strict_types=1);

namespace Capell\Core\Data\FirstRun;

use Capell\Core\Enums\FirstRun\GuidedSetupTrack;
use Spatie\LaravelData\Data;

/** What a person tells guided setup about their site. It is turned into a SiteSpec; it never writes anything itself. */
final class GuidedSetupInputData extends Data
{
    /**
     * @param  list<string>  $pageSlugs  Slugs of the preset's pages to create. The home page is always created.
     * @param  string|null  $contactEmail  Where the preset's contact form sends its messages, when the Form Builder extension creates one.
     * @param  GuidedSetupTrack  $track  The developer track ignores the preset and creates one sample page from Core's developer sample.
     * @param  string|null  $publicContact  An email address or phone number visitors may read on the home page. Nothing is shown without one.
     */
    public function __construct(
        public readonly string $presetKey,
        public readonly string $siteName,
        public readonly string $tagline = '',
        public readonly ?string $themeKey = null,
        public readonly ?string $primaryColour = null,
        public readonly array $pageSlugs = [],
        public readonly ?string $contactEmail = null,
        public readonly GuidedSetupTrack $track = GuidedSetupTrack::Business,
        public readonly ?string $typePairing = null,
        public readonly ?string $lookPreset = null,
        public readonly ?string $publicContact = null,
    ) {}
}
