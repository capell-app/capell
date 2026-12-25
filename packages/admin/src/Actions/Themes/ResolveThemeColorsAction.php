<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Themes;

use Capell\Core\Models\Theme;
use Capell\Core\ThemeStudio\Data\BrandProfileData;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Data\ThemePresetData;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The three colours that say most about a theme: its button, its page and its words.
 *
 * @method static array{string, string, string} run(?ThemeDefinitionData $definition, array<string, ThemeDefinitionData> $definitions, ?Theme $theme = null)
 */
final class ResolveThemeColorsAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, ThemeDefinitionData>  $definitions
     * @return array{string, string, string}
     */
    public function handle(?ThemeDefinitionData $definition, array $definitions, ?Theme $theme = null): array
    {
        $activePreset = data_get($theme?->meta, 'editor.preset.active');
        $values = [
            ...$this->presetValues($definition, $definitions, is_string($activePreset) ? $activePreset : null),
            ...$this->colors(data_get($theme?->meta, 'editor.brand')),
            ...$this->colors(data_get($theme?->meta, 'editor.surface')),
        ];

        $brand = new BrandProfileData;

        return [
            $values['primaryColor'] ?? $this->storedPrimary($theme) ?? $brand->primaryColor,
            $values['surfaceColor'] ?? $brand->surfaceColor,
            $values['foregroundColor'] ?? $brand->foregroundColor,
        ];
    }

    /**
     * A theme that builds on another starts with the colours of that one.
     *
     * @param  array<string, ThemeDefinitionData>  $definitions
     * @return array<string, string>
     */
    private function presetValues(?ThemeDefinitionData $definition, array $definitions, ?string $activePreset): array
    {
        $chain = [];

        while ($definition instanceof ThemeDefinitionData && ! isset($chain[$definition->key])) {
            $chain[$definition->key] = $definition;
            $definition = $definition->extends === null ? null : ($definitions[$definition->extends] ?? null);
        }

        $values = [];

        foreach (array_reverse($chain) as $layer) {
            $preset = ($activePreset === null ? null : $layer->preset($activePreset)) ?? array_values($layer->presets)[0] ?? null;

            if ($preset instanceof ThemePresetData) {
                $values = [...$values, ...$this->colors($preset->resolvedValues())];
            }
        }

        return $values;
    }

    /**
     * Only plain hex colours pass: the values end up in a style attribute.
     *
     * @return array<string, string>
     */
    private function colors(mixed $values): array
    {
        return array_filter(
            is_array($values) ? $values : [],
            static fn (mixed $value): bool => is_string($value) && preg_match('/\A#(?:[0-9a-f]{3}|[0-9a-f]{6})\z/i', $value) === 1,
        );
    }

    /** Older themes keep their main colour as three numbers, such as "12, 34, 56". */
    private function storedPrimary(?Theme $theme): ?string
    {
        $primary = data_get($theme?->meta, 'colors.primary');

        return is_string($primary) && preg_match('/\A\d{1,3}(?:\s*,\s*\d{1,3}){2}\z/', $primary) === 1
            ? sprintf('rgb(%s)', $primary)
            : null;
    }
}
