<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Extensions;

use Illuminate\Contracts\Console\Kernel;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Runs `php artisan migrate` from the admin panel. Only allowed when the site
 * has opted in to server-side tooling, the same switch that lets the panel
 * install and remove extensions.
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
            $exitCode = $this->artisan->call('migrate', ['--force' => true]);
        } catch (Throwable $throwable) {
            return $throwable->getMessage();
        }

        return $exitCode === 0 ? null : trim($this->artisan->output());
    }
}
