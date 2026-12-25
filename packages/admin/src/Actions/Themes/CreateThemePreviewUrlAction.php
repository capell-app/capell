<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Themes;

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\ThemeStudio\Preview\ThemePreviewSigner;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\URL;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The link is signed for the person who asks for it. Nobody else can open it, even another administrator.
 *
 * @method static string run(Theme $theme, Site $site, Page $page, ?string $presetKey = null, bool $pictureOnly = false)
 */
final class CreateThemePreviewUrlAction
{
    use AsFake;
    use AsObject;

    /** Who the link is for. */
    public const string VIEWER = 'viewer';

    /** The page alone, without the bar: the Themes screen shows it as a picture. */
    public const string PICTURE = 'picture';

    /** The signature is one of several checks, so it may last long enough to read a few pages. */
    private const int MINUTES = 60;

    public function handle(Theme $theme, Site $site, Page $page, ?string $presetKey = null, bool $pictureOnly = false): string
    {
        $parameters = [
            'theme' => $theme,
            'site' => $site,
            'page' => $page,
            self::VIEWER => Filament::auth()->id(),
        ];

        if ($pictureOnly) {
            $parameters[self::PICTURE] = 1;
        }

        if ($presetKey !== null && $presetKey !== '' && app()->bound(ThemePreviewSigner::class)) {
            $signer = resolve(ThemePreviewSigner::class);
            $parameters[$signer->tokenParam()] = $signer->generate($theme->key, $presetKey, self::MINUTES);
        }

        return URL::temporarySignedRoute('capell.admin.theme-preview', now()->addMinutes(self::MINUTES), $parameters);
    }
}
