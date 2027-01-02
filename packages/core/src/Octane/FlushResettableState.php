<?php

declare(strict_types=1);

namespace Capell\Core\Octane;

use Illuminate\Contracts\Foundation\Application;
use Spatie\Permission\PermissionRegistrar;

final readonly class FlushResettableState
{
    public function __construct(
        private Application $application,
    ) {}

    public function handle(?Application $application = null): void
    {
        $application ??= $this->application;

        foreach ($application->tagged(Resettable::TAG) as $service) {
            if (! $service instanceof Resettable) {
                continue;
            }

            $service->flushOctaneState();
        }

        // A worker keeps what each role may do in memory for as long as it runs. Another process may have changed that
        // since and emptied the shared cache, which this one would not read again.
        if ($application->resolved(PermissionRegistrar::class)) {
            $application->make(PermissionRegistrar::class)->clearPermissionsCollection();
        }
    }
}
