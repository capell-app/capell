<?php

declare(strict_types=1);

namespace Capell\Admin\Console\Commands;

use Capell\Admin\Actions\Reports\BuildAccessibilityReadinessReportAction;
use Capell\Admin\Actions\Reports\BuildPublishingReadinessReportAction;
use Capell\Core\Contracts\Permissions\UserAccess;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Rebuilds the reports that fill the shared findings store, so the Needs attention tile stays fresh without anyone
 * opening each report. The reports cover the sites the acting person may see, so this acts as a global administrator
 * and covers every site; the tile still shows each person only their own sites.
 */
final class RefreshReportFindingsCommand extends Command
{
    protected $description = 'Rebuild the readiness reports that feed the dashboard Needs attention tile';

    protected $hidden = true;

    protected $signature = 'capell:refresh-report-findings';

    public function handle(UserAccess $access): int
    {
        $actor = $this->globalAdministrator($access);

        if (! $actor instanceof Authenticatable) {
            $this->components->error('No global administrator exists to run the reports as.');

            return self::FAILURE;
        }

        Auth::setUser($actor);

        BuildPublishingReadinessReportAction::run();
        BuildAccessibilityReadinessReportAction::run();

        $this->components->info('Report findings refreshed.');

        return self::SUCCESS;
    }

    private function globalAdministrator(UserAccess $access): ?Authenticatable
    {
        $model = config('auth.providers.users.model');

        if (! is_string($model) || ! is_a($model, Model::class, true)) {
            return null;
        }

        $found = null;

        $model::query()->orderBy((new $model)->getKeyName())->each(function (Model $user) use ($access, &$found): bool {
            if ($user instanceof Authenticatable && $access->isGlobalAdministrator($user)) {
                $found = $user;

                return false;
            }

            return true;
        });

        return $found;
    }
}
