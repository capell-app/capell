<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Locale;

/**
 * The language of the admin for somebody who chose none. Laravel writes the language of the person at work over
 * `app.locale`, so this keeps what the application started with.
 */
final readonly class SiteOwnLocale
{
    public function __construct(public string $locale) {}
}
