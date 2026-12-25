<?php

declare(strict_types=1);

namespace Capell\Admin\Http\Controllers\Themes;

use Capell\Admin\Actions\Themes\CreateThemePreviewUrlAction;
use Capell\Admin\Actions\Themes\DressThemePreviewAction;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Resources\Themes\ThemeResource;
use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Filament\FilamentPanels;
use Capell\Admin\Support\PanelAdmission;
use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\ThemeStudio\Exceptions\ThemeViewNotFoundException;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class ThemePreviewController extends BaseController
{
    public function __invoke(Theme $theme, Site $site, Page $page): SymfonyResponse
    {
        $actor = $this->ensureAdmin();
        if ($actor instanceof SymfonyResponse) {
            return $actor;
        }

        $this->abortUnlessLinkIsFor($actor);
        // Checked on every page: a link can outlive the right to change themes.
        abort_unless(Gate::forUser($actor)->allows('update', $theme), SymfonyResponse::HTTP_FORBIDDEN);
        $this->abortUnlessActorCanPreviewSite($actor, $site);
        $this->abortUnlessPageBelongsToSite($page, $site);
        // A signed link can outlive the viewer's permission to read this draft.
        abort_unless(Gate::forUser($actor)->allows('view', $page), SymfonyResponse::HTTP_FORBIDDEN);

        abort_unless(app()->bound(ThemePreviewRendererInterface::class), SymfonyResponse::HTTP_NOT_FOUND);

        $pictureOnly = request()->boolean(CreateThemePreviewUrlAction::PICTURE);
        // Written first, in the language of the admin: the page may set its own.
        $bar = $pictureOnly ? '' : $this->bar($theme, $site);

        try {
            $response = resolve(ThemePreviewRendererInterface::class)->render($theme, $site, $page);
            DressThemePreviewAction::run($response, $theme, $site, $bar);
        } catch (ThemeViewNotFoundException) {
            $response = $this->cannotShow($theme, $site, $page);
        }

        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');

        return $response;
    }

    private function bar(Theme $theme, Site $site): string
    {
        /** @var class-string<ThemeResource> $resource */
        $resource = AdminSurfaceLookup::resource(ResourceEnum::Theme);
        $current = Theme::query()->find($site->theme_id);
        $inUse = $current?->is($theme) === true;

        return view('capell-admin::filament.resources.themes.preview-bar', [
            'theme' => $theme->name,
            'current' => $inUse ? null : $current?->name,
            'site' => $site->name,
            'inUse' => $inUse,
            'backUrl' => $resource::getUrl(parameters: ['site' => $site->getKey()]),
            // Opens the question on the Themes screen. The link itself changes nothing.
            'useUrl' => $inUse ? null : $resource::getUrl(parameters: [
                'site' => $site->getKey(),
                'action' => 'useTheme',
                'actionArguments' => ['theme' => $theme->getKey(), 'site' => $site->getKey()],
            ]),
        ])->render();
    }

    private function cannotShow(Theme $theme, Site $site, Page $page): SymfonyResponse
    {
        /** @var class-string<ThemeResource> $resource */
        $resource = AdminSurfaceLookup::resource(ResourceEnum::Theme);

        return response()->view('capell-admin::filament.resources.themes.preview-unavailable', [
            'theme' => $theme->name,
            'layout' => $page->layout->name ?? '',
            'backUrl' => $resource::getUrl(parameters: ['site' => $site->getKey()]),
        ], SymfonyResponse::HTTP_NOT_FOUND);
    }

    private function abortUnlessLinkIsFor(Authenticatable $actor): void
    {
        $viewer = request()->query(CreateThemePreviewUrlAction::VIEWER);

        abort_unless(is_string($viewer) && $viewer === (string) $actor->getAuthIdentifier(), SymfonyResponse::HTTP_FORBIDDEN);
    }

    private function ensureAdmin(): Authenticatable|SymfonyResponse
    {
        $actor = Filament::auth()->user();

        if (! $actor instanceof Authenticatable) {
            return redirect()->guest(Filament::getLoginUrl() ?? '/admin/login');
        }

        abort_unless(
            PanelAdmission::admits($actor, FilamentPanels::get(AdminPanelEntrypoint::panel())),
            SymfonyResponse::HTTP_FORBIDDEN,
        );

        return $actor;
    }

    private function abortUnlessActorCanPreviewSite(Authenticatable $actor, Site $site): void
    {
        abort_unless(SiteAccess::forActor($actor, acrossAssignedSites: true)->can($site), SymfonyResponse::HTTP_FORBIDDEN);
    }

    private function abortUnlessPageBelongsToSite(Page $page, Site $site): void
    {
        abort_unless($page->site_id === $site->getKey(), SymfonyResponse::HTTP_NOT_FOUND);
    }
}
