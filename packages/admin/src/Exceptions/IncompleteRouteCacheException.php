<?php

declare(strict_types=1);

namespace Capell\Admin\Exceptions;

use RuntimeException;

final class IncompleteRouteCacheException extends RuntimeException
{
    /** @param  non-empty-list<string>  $routes */
    public static function missing(array $routes): self
    {
        return new self(sprintf(
            'The routes were not saved, because %d of them would have been missing and would have answered "not found": %s. The site works without saved routes, only a little slower. An installed package probably replaces a part of the admin while the application starts. Until that is solved, set CAPELL_ADMIN_PANEL_IN_EVERY_COMMAND=true, run php artisan config:clear, and save the routes again.',
            count($routes),
            implode(', ', array_slice($routes, 0, 5)) . (count($routes) > 5 ? ' and ' . (count($routes) - 5) . ' more' : ''),
        ));
    }
}
