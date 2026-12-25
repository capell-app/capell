<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Themes;

use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds what a theme preview needs to the page it shows: a mark that the page arrived, the bar that says
 * nobody else sees it, and links that stay in the preview. It works on this one answer and stores nothing.
 *
 * @method static void run(Response $response, Theme $theme, Site $site, string $bar)
 */
final class DressThemePreviewAction
{
    use AsFake;
    use AsObject;

    /** The Themes screen shows its picture only when it finds this mark, so an error page never appears there. */
    public const string MARK = 'capell-theme-preview';

    private const string LINK = '/<a\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*?\shref=(["\'])(.*?)\1(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/is';

    /** @param  string  $bar  The bar's HTML; empty for the picture on the Themes screen */
    public function handle(Response $response, Theme $theme, Site $site, string $bar): void
    {
        $html = $response->getContent();

        if (! is_string($html) || ! $response->isSuccessful()) {
            return;
        }

        $html = $this->insertAfter($html, 'head', '<meta name="' . self::MARK . '" content="ready">');

        if ($bar !== '') {
            $html = $this->keepLinksInPreview($html, $theme, $site);
            $html = $this->insertAfter($html, 'body', $bar);
        }

        $response->setContent($html);
    }

    private function insertAfter(string $html, string $tag, string $addition): string
    {
        return preg_replace_callback(
            '/<' . $tag . '\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i',
            static fn (array $match): string => $match[0] . $addition,
            $html,
            1,
        ) ?? $html;
    }

    /**
     * A link to another page of the site opens that page in the same preview. Any other link leaves the
     * preview, so it opens beside it: otherwise the site would seem to change its look by itself.
     */
    private function keepLinksInPreview(string $html, Theme $theme, Site $site): string
    {
        if (preg_match_all(self::LINK, $html, $matches) === false) {
            return $html;
        }

        $previews = $this->previewUrls(array_map($this->address(...), array_unique($matches[2])), $theme, $site);

        return preg_replace_callback(self::LINK, function (array $match) use ($previews): string {
            $href = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5);

            if (preg_match('~\A(?:https?:)?/~i', $href) !== 1) {
                return $match[0];
            }

            $preview = $previews[$this->address($match[2])] ?? null;

            if ($preview === null) {
                return preg_match('/\starget=/i', $match[0]) === 1
                    ? $match[0]
                    : substr($match[0], 0, 2) . ' target="_blank" rel="noopener"' . substr($match[0], 2);
            }

            $fragment = parse_url($href, PHP_URL_FRAGMENT);
            $target = $preview . (is_string($fragment) ? '#' . $fragment : '');

            return str_replace($match[1] . $match[2] . $match[1], '"' . e($target) . '"', $match[0]);
        }, $html) ?? $html;
    }

    /**
     * @param  array<int, string>  $addresses
     * @return array<string, string> The preview link for each address, with and without its domain
     */
    private function previewUrls(array $addresses, Theme $theme, Site $site): array
    {
        $paths = array_map(static fn (string $address): string => Str::start((string) parse_url($address, PHP_URL_PATH), '/'), $addresses);

        // A domain can carry a path of its own, such as /de, which is not part of the page's address.
        foreach ($site->siteDomains as $domain) {
            $prefix = $domain instanceof SiteDomain ? trim((string) $domain->path, '/') : '';

            foreach ($prefix === '' ? [] : $paths as $path) {
                if (Str::startsWith($path . '/', '/' . $prefix . '/')) {
                    $paths[] = Str::start(Str::after($path, '/' . $prefix), '/');
                }
            }
        }

        $pageUrls = SiteAccess::current()->query(PageUrl::class)
            ->with('siteDomain')
            ->where('site_id', $site->getKey())
            ->where('language_id', $site->language_id)
            ->where('pageable_type', (new Page)->getMorphClass())
            ->whereNull('type')
            ->enabled()
            ->whereIn('url', array_values(array_unique($paths)))
            ->get();

        $pages = SiteAccess::current()->query(Page::class)
            ->with(['blueprint.roleRestrictions', 'site'])
            ->whereKey($pageUrls->pluck('pageable_id')->all())
            ->get()
            ->filter(static fn (Page $page): bool => Gate::allows('view', $page))
            ->keyBy('id');

        $previews = [];

        foreach ($pageUrls as $pageUrl) {
            $page = $pages->get($pageUrl->pageable_id);
            if (! $page instanceof Page) {
                continue;
            }

            if (! $pageUrl->siteDomain instanceof SiteDomain) {
                continue;
            }

            $preview = CreateThemePreviewUrlAction::run($theme, $site, $page);
            $address = $this->address($pageUrl->full_url);
            $previews[$address] = $preview;
            $previews[Str::start((string) parse_url($address, PHP_URL_PATH), '/')] = $preview;
        }

        return $previews;
    }

    /** The address as it is compared: without a query, a fragment or a slash at the end. */
    private function address(string $href): string
    {
        $address = preg_replace('/[?#].*\z/s', '', html_entity_decode($href, ENT_QUOTES | ENT_HTML5)) ?? '';

        return rtrim($address, '/') === '' ? '/' : rtrim($address, '/');
    }
}
