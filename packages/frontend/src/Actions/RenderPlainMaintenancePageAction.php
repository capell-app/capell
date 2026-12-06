<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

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
        // Fall back to the site's own language, never to an arbitrary translation.
        $pageTranslation = $page->translations()->where('language_id', $language->id)->first()
            ?? $page->translations()->where('language_id', $site->language_id)->first();
        $siteTranslation = $site->translations->first(
            fn (Translation $translation): bool => $translation->language_id === $language->id,
        ) ?? $site->translation;

        $logoUrl = $site->logo?->getUrl();
        $title = trim((string) ($pageTranslation?->title ?? ''));
        $siteName = trim((string) ($siteTranslation?->title ?? '')) ?: (string) $site->name;

        // A plain page: the site logo, then the title and message editors set on the maintenance page.
        return view('capell::maintenance.plain', [
            'lang' => str_replace('_', '-', (string) ($language->locale ?: $language->code ?: 'en')),
            'title' => $title !== '' ? $title : (string) __('capell-frontend::errors.maintenance_headline'),
            'message' => $this->message($pageTranslation?->content),
            'logoUrl' => is_string($logoUrl) && $logoUrl !== '' ? $logoUrl : null,
            'siteName' => $siteName,
        ])->render();
    }

    /**
     * The message is the page's rich text. A page converted to content blocks has no
     * single text body, so it falls back to the standard maintenance description.
     */
    private function message(mixed $content): string
    {
        $isRichText = is_string($content) && ! is_array(json_decode($content, true));
        $html = $isRichText ? RenderHtmlContentAction::run($content)->toHtml() : '';

        return trim(strip_tags($html)) !== ''
            ? $html
            : '<p>' . e(__('capell-frontend::errors.maintenance_description')) . '</p>';
    }
}
