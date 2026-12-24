<?php

declare(strict_types=1);

namespace Capell\Admin\Notifications\Concerns;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\HtmlString;

/**
 * An email about someone's account that is signed by the site they work on. Laravel's own
 * template puts the app's name in the header, sign-off and footer instead, which on
 * many installations is still "Laravel".
 */
trait NamesTheSite
{
    /**
     * @param  string  $url  The address the button opens.
     * @param  string|null  $siteUrl  The site's own address, where the header leads; without one, the start of the button's.
     */
    private function mailFromSite(string $siteName, string $url, ?string $siteUrl = null): MailMessage
    {
        $parts = parse_url((string) $url);
        $host = is_array($parts) ? ($parts['host'] ?? null) : null;

        return (new MailMessage)->markdown('capell-admin::mail.account-email', [
            'siteName' => $siteName,
            'signOff' => new HtmlString($this->plainText($siteName)),
            'siteUrl' => $siteUrl ?? ($host === null ? $url : ($parts['scheme'] ?? 'https') . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '')),
        ]);
    }

    /**
     * A line of the email with people's and sites' names in it.
     *
     * @param  array<string, string>  $names
     */
    private function lineNaming(string $key, array $names): HtmlString
    {
        return new HtmlString((string) __($key, array_map($this->plainText(...), $names)));
    }

    /**
     * The mail body is Markdown and HTML: a name must not become a link, emphasis or a heading.
     * Written as character codes, its punctuation reads the same in the HTML and plain-text versions.
     */
    private function plainText(string $name): string
    {
        $name = (string) preg_replace('/\s+/u', ' ', trim((string) $name));

        return (string) preg_replace_callback('/[^\pL\pM\pN ]/u', static fn (array $character): string => '&#' . mb_ord($character[0]) . ';', (string) $name);
    }
}
