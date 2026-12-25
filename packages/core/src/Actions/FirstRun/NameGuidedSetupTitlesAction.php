<?php

declare(strict_types=1);

namespace Capell\Core\Actions\FirstRun;

use Capell\Core\Models\Site;
use Capell\Core\Support\Install\InstallSiteName;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Setup used to leave the installer's stand-in name in the browser tab and search results.
 * A title that says anything else was written by somebody and stays.
 *
 * @method static void run(Site $site)
 */
final class NameGuidedSetupTitlesAction
{
    use AsFake;
    use AsObject;

    public function handle(Site $site): void
    {
        foreach ($site->translations()->where('title', InstallSiteName::STAND_IN)->get() as $translation) {
            $translation->update(['title' => $site->name]);
        }
    }
}
