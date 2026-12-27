<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Themes;

use Capell\Admin\Data\Themes\ThemeEditorStateData;
use Capell\Core\Models\Theme;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Settings\ThemeStudioSettings;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * @method static ThemeEditorStateData run(Theme $theme)
 */
final class ResolveThemeEditorStateAction
{
    use AsFake;
    use AsObject;

    public function handle(Theme $theme): ThemeEditorStateData
    {
        $definitions = ResolveThemeDefinitionsAction::run();
        $definition = $definitions[$theme->key] ?? null;
        $state = ThemeEditorStateData::forTheme($theme, $definition);

        if ($definition instanceof ThemeDefinitionData) {
            $state->preset['active'] = $this->presetInUse($theme, $definition) ?? $state->preset['active'];
        }

        $preset = $state->preset['active'];
        $own = ResolveThemeOwnLookAction::run($definition, is_string($preset) ? $preset : null, $definitions);
        $chosen = ResolveChosenThemeLookAction::run($theme);

        foreach (ResolveChosenThemeLookAction::PARTS as $key => $part) {
            // A colour is filled in with the theme's own; a list names the theme's own as its empty choice.
            $value = $chosen[$key] ?? (isset(ResolveChosenThemeLookAction::COLOURS[$key]) ? ($own[$key] ?? null) : null);

            if ($part === 'brand') {
                $state->brand[$key] = $value;
            } else {
                $state->surface[$key] = $value;
            }
        }

        return $state;
    }

    /**
     * The preset visitors see. The site falls back to a theme's first preset when the theme does not have the stored one,
     * and to the one from the shared settings when none is stored. A preset the theme lacks could not be saved again.
     */
    private function presetInUse(Theme $theme, ThemeDefinitionData $definition): ?string
    {
        $preset = data_get($theme->meta, 'editor.preset.active');

        if (! is_string($preset) || $preset === '') {
            $preset = $this->sharedPreset();
        }

        return ($definition->preset($preset) ?? $definition->presets[0] ?? null)?->key;
    }

    private function sharedPreset(): string
    {
        try {
            return resolve(ThemeStudioSettings::class)->activePreset();
        } catch (Throwable) {
            return '';
        }
    }
}
