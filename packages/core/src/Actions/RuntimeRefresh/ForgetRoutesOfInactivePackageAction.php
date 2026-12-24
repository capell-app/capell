<?php

declare(strict_types=1);

namespace Capell\Core\Actions\RuntimeRefresh;

use Capell\Core\Enums\RuntimeRole;
use Capell\Core\Support\Runtime\RuntimeRoleCachePaths;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * Clears the routes saved by `route:cache`, for the role this process runs in and for every other runtime role on this
 * server. The next request works the routes out again, without the package that was just turned off, and the next
 * deployment saves them anew.
 *
 * @method static void run()
 */
final class ForgetRoutesOfInactivePackageAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly Application $app, private readonly Filesystem $files) {}

    /** @throws RuntimeException naming the saved routes that are still there */
    public function handle(): void
    {
        $stage = RefreshRouteCacheAction::run(rebuild: false);
        $own = $this->app->getCachedRoutesPath();
        $paths = new RuntimeRoleCachePaths($this->app);
        $others = array_values(array_diff(array_map($paths->routes(...), RuntimeRole::cases()), [$own]));
        $this->files->delete($others);
        clearstatcache();

        $left = array_values(array_filter([$own, ...$others], is_file(...)));

        if ($left !== [] || ! $stage->passed) {
            $message = __('capell-core::runtime-refresh.routes_still_saved', ['paths' => implode(', ', $left === [] ? [$own] : $left)]);

            throw new RuntimeException(trim($message . ' ' . ($stage->passed ? '' : $stage->message)));
        }
    }
}
