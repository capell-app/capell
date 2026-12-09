<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Upgrade;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Support\Extensions\InstalledExtensionRepository;
use Capell\Core\Support\TableName;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Extension records keep the version written at install time. Without this, every
 * package updated through Composer is reported as no longer matching its record.
 */
final class RefreshRecordedExtensionVersionsAction
{
    use AsFake;
    use AsObject;

    public function handle(): void
    {
        if (! Schema::hasTable(TableName::resolve('capell_extensions'))) {
            return;
        }

        $repository = resolve(InstalledExtensionRepository::class);

        foreach (CapellExtension::query()->get() as $extension) {
            $version = $repository->version($extension->composer_name);

            if ($version !== null && $version !== $extension->version) {
                $extension->update(['version' => $version]);
            }
        }

        CapellCore::clearExtensionCache();
    }
}
