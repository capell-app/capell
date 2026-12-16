<?php

declare(strict_types=1);

namespace Capell\Core\ThemeStudio\Theme;

use Capell\Core\Support\Registries\AbstractKeyedRegistry;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Data\ThemePresetData;
use Capell\Core\ThemeStudio\Exceptions\ThemeNotFoundException;

/** @extends AbstractKeyedRegistry<ThemeDefinitionData> */
class ThemeRegistry extends AbstractKeyedRegistry
{
    /** The theme that offers a site's own JSON presets. */
    private const string JSON_PRESET_THEME = 'default';

    public function __construct(private readonly ?string $presetDirectory = null) {}

    public function register(ThemeDefinitionData $definition): void
    {
        $this->setItem($definition->key, $definition);
    }

    /**
     * @return array<string, ThemeDefinitionData>
     */
    public function definitions(): array
    {
        $definitions = array_map($this->withJsonPresets(...), $this->allItems());
        ksort($definitions);

        return $definitions;
    }

    public function definition(string $themeKey): ThemeDefinitionData
    {
        return $this->withJsonPresets($this->getItem($themeKey) ?? throw ThemeNotFoundException::forKey($themeKey));
    }

    public function has(string $themeKey): bool
    {
        return $this->hasItem($themeKey);
    }

    public function reset(): void
    {
        $this->clearItems();
    }

    private function withJsonPresets(ThemeDefinitionData $definition): ThemeDefinitionData
    {
        if ($definition->key !== self::JSON_PRESET_THEME) {
            return $definition;
        }

        $added = array_values(array_filter(
            (new JsonPresetLoader)->load($this->presetDirectory ?? resource_path('capell/presets')),
            static fn (ThemePresetData $preset): bool => ! $definition->preset($preset->key) instanceof ThemePresetData,
        ));

        if ($added === []) {
            return $definition;
        }

        $extended = clone $definition;
        $extended->presets = [...$definition->presets, ...$added];

        return $extended;
    }
}
