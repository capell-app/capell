<?php

declare(strict_types=1);

namespace Capell\Core\Contracts;

interface AdminPermissionSynchronizer
{
    public function hasBootedPanel(): bool;

    public function syncForInstall(): void;

    /**
     * After an extension is installed: create the permission records for every enabled admin resource, page and widget
     * and grant them to the super admin role only. No other role gains anything.
     */
    public function syncForExtension(): void;
}
