<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Error;

use Capell\Core\Models\Language;
use Capell\Frontend\Support\Locale\FrontendLocaleScope;
use Illuminate\Http\Request;

/**
 * The one language in which the plain error page is drawn.
 *
 * Laravel draws an error where it was thrown: often before a site was looked up, or after the page's middleware has put
 * the application's own language back. The headline came from the site's stored words even then, and the rest of the page
 * was in the language of the application.
 *
 * The answer is kept on the request and never in the application, so it cannot reach another request in the same worker.
 */
final class ErrorPageLanguage
{
    private const string ATTRIBUTE = '_capell_error_page_locale';

    public static function remember(Request $request, Language $language): void
    {
        $request->attributes->set(self::ATTRIBUTE, self::localeOf($language));
    }

    public static function localeOf(Language $language): string
    {
        return filled($language->locale) ? (string) $language->locale : (string) $language->code;
    }

    /** Asks no database, because the database may be what failed, and reads the stored list once for a request. */
    public static function locale(): string
    {
        $request = request();
        $locale = $request->attributes->get(self::ATTRIBUTE);

        if (! is_string($locale)) {
            // Without a Host header the port is the server's own, and that is text.
            $port = $request->getPort();
            $locale = ErrorPageFallbackManifest::locale($request->getHost(), $request->getScheme(), $port === null ? null : (int) $port, $request->getPathInfo()) ?? '';
            $request->attributes->set(self::ATTRIBUTE, $locale);
        }

        return FrontendLocaleScope::isSafeLocale($locale) ? $locale : app()->getLocale();
    }

    public static function htmlLanguage(): string
    {
        return str_replace('_', '-', self::locale());
    }
}
