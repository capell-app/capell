<?php

declare(strict_types=1);

namespace Capell\Core\Actions\FirstRun;

use Capell\Core\Models\Site;
use Capell\Core\Support\FirstRun\GuidedSetupStateMemo;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Closes guided setup's last step, whether the person finished it or chose to skip it for now.
 * Only the step closes: the dashboard checklist keeps reading the page's history, so a skipped
 * restore stays on the list until it is done.
 */
final class CloseGuidedSetupTryItAction
{
    use AsFake;
    use AsObject;

    public function handle(Site $site): void
    {
        DB::transaction(function () use ($site): void {
            $fresh = Site::query()->lockForUpdate()->whereKey($site->getKey())->firstOrFail();
            $meta = is_array($fresh->meta) ? $fresh->meta : [];

            if (filled(data_get($meta, 'guided_setup.try_it_closed_at'))) {
                return;
            }

            data_set($meta, 'guided_setup.try_it_closed_at', now()->toIso8601String());
            $fresh->forceFill(['meta' => $meta])->save();
            $site->setRawAttributes($fresh->getAttributes(), true);
        });

        resolve(GuidedSetupStateMemo::class)->flush();
    }
}
