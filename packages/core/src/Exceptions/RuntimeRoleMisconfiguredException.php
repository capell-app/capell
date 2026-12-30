<?php

declare(strict_types=1);

namespace Capell\Core\Exceptions;

use Capell\Core\Enums\RuntimeRole;
use RuntimeException;

/**
 * A node was told to run as a split runtime role but would not actually enforce it.
 *
 * Raised before the translator exists (during bootstrap and provider registration), so
 * the messages are plain English operator text rather than translation keys.
 */
final class RuntimeRoleMisconfiguredException extends RuntimeException
{
    public static function bootstrapMissing(RuntimeRole $role): self
    {
        return new self(sprintf(
            'CAPELL_RUNTIME_ROLE is [%1$s] but this application never called RuntimeRoleBootstrap::configure($app), so it would boot the full provider graph as if it were combined. '
            . 'Add "use Capell\Core\Support\Runtime\RuntimeRoleBootstrap;" and "RuntimeRoleBootstrap::configure($app);" to bootstrap/app.php after ->create() and before "return $app;", '
            . 'or set CAPELL_RUNTIME_ROLE=combined. Run "php artisan capell:doctor" to inspect the node.',
            $role->value,
        ));
    }

    public static function cachePathOverridden(RuntimeRole $role, string $variable, string $actual, string $expected): self
    {
        return new self(sprintf(
            '%1$s is already defined in the process environment as [%2$s], so the [%3$s] runtime role cannot isolate its cache and would read a cache built for another role. '
            . 'Unset %1$s for this process, or set it to the role path [%4$s].',
            $variable,
            $actual,
            $role->value,
            $expected,
        ));
    }

    public static function roleMigrationNeedsAdmin(string $migration): self
    {
        return new self(sprintf(
            'The migration [%s] changes what roles may do, and a server with CAPELL_RUNTIME_ROLE=public does not start the admin it needs. It has not run and is not recorded. '
            . 'Run "CAPELL_RUNTIME_ROLE=combined php artisan capell:upgrade --force --no-interaction", or run capell:upgrade on the authoring server. The migrations before it are done and do not run again.',
            $migration,
        ));
    }

    public static function invalidCacheStaging(string $build): self
    {
        return new self(sprintf(
            'The cache staging build name [%s] is not valid. Use 1 to 64 letters, digits and hyphens, starting with a letter or digit.',
            $build,
        ));
    }
}
