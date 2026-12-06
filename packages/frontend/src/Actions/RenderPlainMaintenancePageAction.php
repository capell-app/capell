<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\HttpFoundation\Response;

/**
 * Renders the static page visitors see during maintenance: the site logo, then the
 * title and message set on the site's maintenance page. It never uses the theme, so
 * it stays plain and works while the application is down.
 *
 * @method static string run(Site $site, Page $page, Language $language)
 */
class RenderPlainMaintenancePageAction
{
    use AsFake;
    use AsObject;

    public function handle(Site $site, Page $page, Language $language): string
    {
        $pageTranslation = $page->translations()->where('language_id', $language->id)->first() ?? $page->translation;
        $siteTranslation = $site->translations->first(
            fn (Translation $translation): bool => $translation->language_id === $language->id,
        ) ?? $site->translation;

        $logoUrl = $site->logo?->getUrl();
        $title = trim((string) ($pageTranslation?->title ?? ''));
        $siteName = trim((string) ($siteTranslation?->title ?? '')) ?: (string) $site->name;

        // A plain page: the site logo, then the title and message editors set on the maintenance page.
        $html = view('capell::maintenance.plain', [
            'lang' => str_replace('_', '-', (string) ($language->locale ?: $language->code ?: 'en')),
            'title' => $title !== '' ? $title : (string) __('capell-frontend::errors.maintenance_headline'),
            'message' => RenderHtmlContentAction::run((string) ($pageTranslation?->content ?? ''))->toHtml(),
            'logoUrl' => is_string($logoUrl) && $logoUrl !== '' ? $logoUrl : null,
            'siteName' => $siteName,
        ])->render();

        AssertPublicRenderContractAction::run(new Response($html, Response::HTTP_OK, ['Content-Type' => 'text/html']));

        return $html;
    }
}
