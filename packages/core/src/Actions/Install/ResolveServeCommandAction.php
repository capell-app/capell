<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Install;

use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The `php artisan serve` command for a site addressed on this machine when nothing answers there yet.
 * Null for any other address: Herd, Valet and real hosts serve the site themselves.
 */
final class ResolveServeCommandAction
{
    use AsFake;
    use AsObject;

    public function handle(?string $siteUrl): ?string
    {
        $parts = $siteUrl === null ? false : parse_url($siteUrl);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'http') {
            return null;
        }

        $host = strtolower($parts['host'] ?? '');
        if (! in_array($host, ['localhost', '127.0.0.1'], true)) {
            return null;
        }

        $port = $parts['port'] ?? 80;
        $connection = @fsockopen($host, $port, $errorCode, $errorMessage, 0.5);
        if (is_resource($connection)) {
            fclose($connection);

            return null;
        }

        return $port === 8000 ? 'php artisan serve' : 'php artisan serve --port=' . $port;
    }
}
