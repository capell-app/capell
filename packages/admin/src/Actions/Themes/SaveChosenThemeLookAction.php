<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Themes;

use Capell\Admin\Actions\PersistMissingSettingsDefaultsAction;
use Capell\Admin\Support\Settings\SettingsSaves;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\ThemeStudio\Settings\ThemeStudioSettings;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Keeps the choices made in the theme form where the site reads them. The visual editor and guided setup keep theirs
 * there too, and those win over the theme record: without this, a colour from guided setup could not be changed here.
 *
 * @method static void run(Theme $theme, list<string> $offered, array<string, string> $chosen)
 */
final class SaveChosenThemeLookAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  list<string>  $offered  The values the form showed. Others stay as they are.
     * @param  array<string, string>  $chosen  Those of them that somebody chose.
     */
    public function handle(Theme $theme, array $offered, array $chosen): void
    {
        PersistMissingSettingsDefaultsAction::run(ThemeStudioSettings::class);

        $settings = resolve(ThemeStudioSettings::class);
        $overrides = $settings->themeOverrides;
        $before = is_array($overrides[$theme->key] ?? null) ? $overrides[$theme->key] : [];
        $after = [...array_diff_key($before, array_flip($offered)), ...$chosen];

        if ($after === $before) {
            return;
        }

        SettingsSaves::chosen($settings, static fn (): mixed => $settings
            ->fill(['themeOverrides' => array_filter([...$overrides, $theme->key => $after])])
            ->save());

        event(new FrontendSurrogateKeysInvalidated($this->allSiteSurrogateKeys()));
    }

    /** @return list<string> */
    private function allSiteSurrogateKeys(): array
    {
        return array_values(Site::query()
            ->pluck('id')
            ->map(fn (int $siteId): string => 'site-' . $siteId)
            ->all());
    }
}
