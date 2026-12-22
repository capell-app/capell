<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Extensions;

use Capell\Core\Support\Migration\MigrateParameters;
use Illuminate\Contracts\Console\Kernel;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Runs `php artisan migrate` from the admin panel. Only allowed when the site
 * has opted in to server-side tooling, the same switch that lets the panel
 * install and remove extensions. On an embedded install it leaves out copies of
 * the migrations that change the host's own permission tables.
 *
 * @method static string|null run()
 */
final class RunPendingMigrationsAction
{
    use AsFake;
    use AsObject;

    public const string COMMAND = 'php artisan migrate';

    public function __construct(private readonly Kernel $artisan) {}

    public static function isAllowed(): bool
    {
        return config('capell.server_side_tooling', false) === true;
    }

    /** Returns null on success, or the reason it failed. */
    public function handle(): ?string
    {
        if (! self::isAllowed()) {
            return __('capell-admin::message.extension_migrations_not_allowed');
        }

        try {
            $parameters = MigrateParameters::for();
            $exitCode = $parameters === null ? 0 : $this->artisan->call('migrate', $parameters);
        } catch (Throwable $throwable) {
            return $throwable->getMessage();
        }

        return $exitCode === 0 ? null : trim($this->artisan->output());
    }
}
