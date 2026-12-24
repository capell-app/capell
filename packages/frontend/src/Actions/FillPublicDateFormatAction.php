<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Support\Dates\DisplayDate;

/**
 * Public pages write dates as the rest of Capell does, unless the application set a format for them.
 *
 * Packages and themes read `capell-frontend.date_format` themselves, so it must always hold a format.
 */
final class FillPublicDateFormatAction
{
    public function __invoke(): void
    {
        if (blank(config('capell-frontend.date_format'))) {
            config()->set('capell-frontend.date_format', DisplayDate::dateFormat());
        }
    }
}
