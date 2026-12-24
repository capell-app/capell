<?php

declare(strict_types=1);

namespace Capell\Admin\Http\Controllers;

use Capell\Admin\Actions\Pages\ApplyPagePreviewDraftAction;
use Capell\Admin\Actions\Pages\ResolveContentLockRecordAction;
use Capell\Admin\Actions\Pages\ResolvePageJourneyLanguageAction;
use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\Admin\Support\Filament\FilamentPanels;
use Capell\Admin\Support\PanelAdmission;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\Themes\PreviewsPageLikeRecords;
use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Publishing\ReviewableRecords;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class PagePreviewController extends BaseController
{
    public function __invoke(Page $page): SymfonyResponse
    {
        return $this->preview($page);
    }

    public function record(string $type, string $record): SymfonyResponse
    {
        $page = ResolveContentLockRecordAction::run($type, $record);

        abort_unless(ReviewableRecords::includes($page), SymfonyResponse::HTTP_NOT_FOUND);

        return $this->preview($page);
    }

    /** @param  Model&Pageable<covariant Model>  $page */
    private function preview(Model&Pageable $page): SymfonyResponse
    {
        $actor = $this->ensureAdmin();
        if ($actor instanceof SymfonyResponse) {
            return $actor;
        }

        $page->loadMissing(['site.theme', 'site.language', 'layout', 'translations.language']);

        $site = $page->site;
        abort_unless($site instanceof Site, SymfonyResponse::HTTP_NOT_FOUND);

        $this->abortUnlessActorCanPreviewSite($actor, $site);
        // A preview is for people who edit the page, and a signed link can outlive that permission.
        abort_unless(Gate::forUser($actor)->allows('update', $page), SymfonyResponse::HTTP_FORBIDDEN);

        if (request()->boolean('draft')) {
            ApplyPagePreviewDraftAction::run($page, $actor);
        }

        $theme = $site->theme;
        abort_unless($theme instanceof Theme, SymfonyResponse::HTTP_NOT_FOUND);
        abort_unless(app()->bound(ThemePreviewRendererInterface::class), SymfonyResponse::HTTP_NOT_FOUND);

        $requestedLanguage = request()->query('language_id');
        $language = ResolvePageJourneyLanguageAction::make()->forSite($site, $requestedLanguage);
        if ($requestedLanguage !== null) {
            abort_unless($language !== null && $page->translations->contains('language_id', $language->id), 422, (string) __('capell-admin::page_journey.missing_translation'));
        }

        // The renderer keeps a supplied copy that is not in the database, and loads the stored words otherwise.
        $draft = $page->translations->first(fn (Translation $translation): bool => ! $translation->exists
            && $translation->language_id === ($language ?? $site->language)?->getKey());
        if ($draft instanceof Translation) {
            $page->setRelation('translation', $draft);
        }

        $siteDomain = $language === null ? null : $site->siteDomains()->enabled()->where('language_id', $language->id)->orderByDesc('default')->first();

        $renderer = resolve(ThemePreviewRendererInterface::class);

        if ($page instanceof Page) {
            $response = $renderer->render($theme, $site, $page, $language, $siteDomain);
        } else {
            abort_unless($renderer instanceof PreviewsPageLikeRecords, SymfonyResponse::HTTP_NOT_FOUND);

            $response = $renderer->renderRecord($theme, $site, $page, $language, $siteDomain);
        }

        $response->headers->set('Cache-Control', 'private, no-cache, no-store, must-revalidate');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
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
}
