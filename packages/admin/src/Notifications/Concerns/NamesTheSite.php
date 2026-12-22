<?php

declare(strict_types=1);

namespace Capell\Admin\Notifications\Concerns;

use Illuminate\Notifications\Messages\MailMessage;

/**
 * An email about someone's account that is signed by the site they work on. Laravel's own
 * template puts the app's name in the title, header, sign-off and footer instead, which on
 * many installations is still "Laravel".
 */
trait NamesTheSite
{
    /** @param  string  $url  The address the button opens, which is also where the header leads. */
    private function mailFromSite(string $siteName, string $url): MailMessage
    {
        $parts = parse_url((string) $url);
        $host = is_array($parts) ? ($parts['host'] ?? null) : null;

        return (new MailMessage)->markdown('capell-admin::mail.account-email', [
            'siteName' => $siteName,
            'signOff' => $this->markdownText($siteName),
            'siteUrl' => $host === null ? $url : ($parts['scheme'] ?? 'https') . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : ''),
        ]);
    }

    /** The mail body is Markdown: a name must not become a link, emphasis or a heading. */
    private function markdownText(string $text): string
    {
        $text = (string) preg_replace('/\s+/u', ' ', trim((string) $text));
        // HTML is already escaped by the mail template; these are the inline Markdown characters.
        $text = (string) preg_replace('/[\\\\`*_\[\]]/', '\\\\$0', (string) $text);

        // Block markers only matter at the start of a line, and a name can start one.
        return (string) preg_replace(['/^([#+\-=|~])/', '/^(\d+)([.)])/'], ['\\\\$1', '$1\\\\$2'], (string) $text);
    }
}
