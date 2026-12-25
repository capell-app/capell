<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Themes;

use Capell\Core\Models\Theme;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Spatie\LaravelData\Data;

final class ThemeLibraryCardData extends Data
{
    /**
     * @param  list<string>  $tags
     * @param  list<string>  $bestFit
     * @param  list<string>  $includedSections
     * @param  list<string>  $presetNames
     * @param  list<string>  $colors  CSS colours for the button, the page and its words
     * @param  string|null  $pictureUrl  A real picture of the theme; never the generated blocks of colour
     */
    public function __construct(
        public string $section,
        public string $title,
        public string $themeKey,
        public string $description,
        public ?string $imageUrl,
        public ?int $themeId,
        public bool $installed,
        public bool $active,
        public bool $defaultForNewSites,
        public bool $enabled,
        public int $siteCount,
        public string $package,
        public array $tags,
        public array $bestFit,
        public array $includedSections,
        public array $presetNames,
        public bool $demoReady,
        public ThemeDiagnosticsData $diagnostics,
        public array $colors = [],
        public ?string $pictureUrl = null,
    ) {}

    /** @param  list<string>  $colors */
    public static function forInstalledTheme(
        Theme $theme,
        ?ThemeDefinitionData $definition,
        ThemeDiagnosticsData $diagnostics,
        ?string $imageUrl,
        array $colors = [],
        ?string $pictureUrl = null,
    ): self {
        $admin = is_array($theme->admin) ? $theme->admin : [];
        $description = self::stringValue(
            data_get($admin, 'editor.description'),
            $definition?->description ?: (string) __('capell-admin::table.theme_no_description'),
        );

        $siteCount = $theme->sites_count ?? SiteAccess::current()->scope($theme->sites()->getQuery(), TableName::resolve('sites') . '.id')->count();

        return new self(
            section: 'installed',
            title: $theme->name,
            themeKey: $theme->key,
            description: $description,
            imageUrl: $imageUrl,
            themeId: (int) $theme->getKey(),
            installed: true,
            // Every site names its own theme, so the default flag alone changes no public page.
            active: $siteCount > 0,
            defaultForNewSites: $theme->isDefault(),
            enabled: $theme->status,
            siteCount: $siteCount,
            package: self::stringValue($admin['package'] ?? null, $definition?->package ?: $theme->key),
            tags: array_values($definition?->tags ?: self::stringList($admin['tags'] ?? [])),
            bestFit: array_values($definition?->bestFit ?: self::stringList($admin['bestFit'] ?? $admin['best_fit'] ?? [])),
            includedSections: array_values($definition?->includedSections ?: self::stringList($admin['includedSections'] ?? $admin['included_sections'] ?? [])),
            presetNames: $definition instanceof ThemeDefinitionData ? array_values($definition->presetOptions()) : [],
            demoReady: (bool) ($admin['demoReady'] ?? $admin['demo_ready'] ?? false),
            diagnostics: $diagnostics,
            colors: $colors,
            pictureUrl: $pictureUrl,
        );
    }

    /** @param  list<string>  $colors */
    public static function forAvailableDefinition(ThemeDefinitionData $definition, ThemeDiagnosticsData $diagnostics, array $colors = []): self
    {
        return new self(
            section: 'available',
            title: $definition->name,
            themeKey: $definition->key,
            description: $definition->description,
            imageUrl: $definition->previewImage,
            themeId: null,
            installed: false,
            active: false,
            defaultForNewSites: false,
            enabled: false,
            siteCount: 0,
            package: $definition->package,
            tags: array_values($definition->tags),
            bestFit: array_values($definition->bestFit),
            includedSections: array_values($definition->includedSections),
            presetNames: array_values($definition->presetOptions()),
            demoReady: false,
            diagnostics: $diagnostics,
            colors: $colors,
            pictureUrl: trim($definition->previewImage) !== '' ? $definition->previewImage : null,
        );
    }

    /** Switched on and without a fault that would stop it from being used. */
    public function usable(): bool
    {
        return $this->diagnostics->isValid() && ($this->enabled || ! $this->installed);
    }

    /** The first sentence of the description: whom the theme is for, in one line. */
    public function summary(): string
    {
        return preg_match('/^.+?[.!?](?=\s+\p{Lu})/su', $this->description, $firstSentence) === 1
            ? $firstSentence[0]
            : $this->description;
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(collect($value)
            ->filter(fn (mixed $item): bool => is_string($item) && trim($item) !== '')
            ->map(fn (string $item): string => trim($item))
            ->values()
            ->all());
    }

    private static function stringValue(mixed $value, string $fallback): string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : $fallback;
    }
}
