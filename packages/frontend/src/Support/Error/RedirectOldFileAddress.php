<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Error;

use Capell\Frontend\Actions\ResolvePublicPageRequestAction;
use Capell\Frontend\Data\PublicPageResolutionInputData;
use Capell\Frontend\Support\Loader\SiteLoader;
use Capell\Frontend\Support\Loader\SiteResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * An address such as /shop/item.php or /leaflet.pdf looks like a file, so it never reaches the page route. Before it
 * ends as "not found", a redirect that the owner made for it is looked up. Nothing else is: no page, and no file that
 * belongs to how a site looks.
 */
final class RedirectOldFileAddress
{
    private const string LOOKS_LIKE_A_FILE = '~\.(?!(?:css|js|mjs|map|png|jpe?g|gif|svg|webp|avif|ico|woff2?|ttf|otf|eot)$)[a-z0-9]{2,5}$~i';

    public function __invoke(NotFoundHttpException $exception, Request $request): ?RedirectResponse
    {
        if (! $request->isMethodSafe() || preg_match(self::LOOKS_LIKE_A_FILE, $request->getPathInfo()) !== 1) {
            return null;
        }

        try {
            [$site, $language, , $url] = SiteResolver::resolve($request->fullUrl(), SiteLoader::getSites());
            ErrorPageLanguage::remember($request, $language);

            return resolve(ResolvePublicPageRequestAction::class)->redirectOnly(new PublicPageResolutionInputData(
                site: $site,
                language: $language,
                url: $url,
                request: $request,
            ));
        } catch (Throwable) {
            // The visitor is already being told that nothing is here.
            return null;
        }
    }
}
