<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Themes;

use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Data\ThemePresetData;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The colours, fonts and corners a theme has by itself, before anybody chooses others. A theme that builds on another
 * starts with those of that one. What the theme does not name is left out.
 *
 * @method static array<string, mixed> run(?ThemeDefinitionData $definition, ?string $activePreset = null, ?array<string, ThemeDefinitionData> $definitions = null)
 */
final class ResolveThemeOwnLookAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, ThemeDefinitionData>|null  $definitions
     * @return array<string, mixed>
     */
    public function handle(?ThemeDefinitionData $definition, ?string $activePreset = null, ?array $definitions = null): array
    {
        if (! $definition instanceof ThemeDefinitionData) {
            return [];
        }

        $definitions ??= ResolveThemeDefinitionsAction::run();
        $chain = [];

        while ($definition instanceof ThemeDefinitionData && ! isset($chain[$definition->key])) {
            $chain[$definition->key] = $definition;
            $definition = $definition->extends === null ? null : ($definitions[$definition->extends] ?? null);
        }

        $values = [];

        foreach (array_reverse($chain) as $layer) {
            $preset = ($activePreset === null ? null : $layer->preset($activePreset)) ?? array_values($layer->presets)[0] ?? null;

            if ($preset instanceof ThemePresetData) {
                $values = [...$values, ...$preset->resolvedValues()];
            }
        }

        // A colour in another notation cannot be shown in a colour field.
        return array_filter(
            $values,
            static fn (mixed $value, string $key): bool => ! isset(ResolveChosenThemeLookAction::COLOURS[$key])
                || (is_string($value) && preg_match(ResolveChosenThemeLookAction::COLOUR_PATTERN, $value) === 1),
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
