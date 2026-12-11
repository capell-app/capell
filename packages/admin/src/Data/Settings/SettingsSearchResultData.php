<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Settings;

use Capell\Admin\Data\Search\AdminSearchEntryData;
use Spatie\LaravelData\Data;

/**
 * One setting found by the search box on the Settings screen: a field on one of its
 * tabs, or a package settings screen the Settings screen links to.
 */
final class SettingsSearchResultData extends Data
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly ?string $help,
        public readonly string $location,
        public readonly string $url,
        public readonly bool $advanced = false,
    ) {}

    public function entry(): AdminSearchEntryData
    {
        return new AdminSearchEntryData(
            label: $this->label,
            url: $this->url,
            description: $this->help,
            keywords: [$this->location],
        );
    }
}
