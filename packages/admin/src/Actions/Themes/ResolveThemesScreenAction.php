<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Themes;

use Capell\Admin\Data\Themes\ThemeChangeNoteData;
use Capell\Admin\Data\Themes\ThemeLibraryCardData;
use Capell\Admin\Data\Themes\ThemesScreenData;
use Capell\Admin\Filament\Resources\Themes\Tables\ThemesTable;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * What the owner's part of the Themes screen shows for one website.
 *
 * @method static ThemesScreenData run(array{installed: list<ThemeLibraryCardData>, available: list<ThemeLibraryCardData>, ...} $library, ?int $siteId = null)
 */
final class ResolveThemesScreenAction
{
    use AsFake;
    use AsObject;

    private const int SITES_TO_CHOOSE_FROM = 200;

    /**
     * @param  array{installed: list<ThemeLibraryCardData>, available: list<ThemeLibraryCardData>, ...}  $library
     */
    public function handle(array $library, ?int $siteId = null): ThemesScreenData
    {
        $site = ThemesTable::findScopedSite($siteId ?? 0) ?? ThemesTable::defaultPreviewSite();
        $sites = ThemesTable::siteOptions(limit: self::SITES_TO_CHOOSE_FROM);

        if ($site instanceof Site) {
            $sites += [(int) $site->getKey() => $site->name];
        }

        $installed = collect($library['installed']);
        $current = $installed->first(static fn (ThemeLibraryCardData $card): bool => $site instanceof Site && $card->themeId === $site->theme_id);
        $canSwitch = ThemesTable::switchableSites(limit: 1) !== [];

        $others = $installed
            ->reject(static fn (ThemeLibraryCardData $card): bool => $card === $current)
            // Only somebody who may add a theme can put one to use that the site has not set up yet.
            ->concat(Gate::allows('create', Theme::class) ? $library['available'] : [])
            ->filter(static fn (ThemeLibraryCardData $card): bool => $card->usable())
            ->values()
            ->all();

        return new ThemesScreenData(
            sites: $sites,
            siteId: $site instanceof Site ? (int) $site->getKey() : null,
            current: $current,
            others: array_values($others),
            homePictureUrl: $this->homePictureUrl($site, $current),
            canSwitch: $canSwitch,
            notes: $site instanceof Site && $current instanceof ThemeLibraryCardData
                ? array_values(array_filter(
                    ResolveThemeChangeNotesAction::run($current->themeKey, [(int) $site->getKey()]),
                    static fn (ThemeChangeNoteData $note): bool => $note->remains,
                ))
                : [],
        );
    }

    private function homePictureUrl(?Site $site, ?ThemeLibraryCardData $current): ?string
    {
        if (! $site instanceof Site || ! $current instanceof ThemeLibraryCardData) {
            return null;
        }

        $theme = Theme::query()->find($current->themeId);
        $page = ThemesTable::defaultPreviewPage($site);

        return $theme instanceof Theme && $page instanceof Page
            ? CreateThemePreviewUrlAction::run($theme, $site, $page, pictureOnly: true)
            : null;
    }
}
