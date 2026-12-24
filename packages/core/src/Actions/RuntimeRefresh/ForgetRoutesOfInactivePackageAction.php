<?php

declare(strict_types=1);

namespace Capell\Core\Actions\RuntimeRefresh;

use Illuminate\Foundation\Application;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * Routes saved by `route:cache` answer whether or not the package they came from is on. Clearing them makes the next
 * request work the routes out again, without the package that was just turned off. The next deployment saves them anew.
 *
 * @method static void run()
 */
final class ForgetRoutesOfInactivePackageAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly Application $app) {}

    /** @throws RuntimeException when the saved routes are still there */
    public function handle(): void
    {
        $stage = RefreshRouteCacheAction::run(rebuild: false);
        clearstatcache();

        if (! $stage->passed || is_file($this->app->getCachedRoutesPath())) {
            throw new RuntimeException(trim(__('capell-core::runtime-refresh.routes_still_saved') . ' ' . ($stage->passed ? '' : $stage->message)));
        }
    }
}
