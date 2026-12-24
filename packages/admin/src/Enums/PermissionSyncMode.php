<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

enum PermissionSyncMode
{
    case Install;
    case Upgrade;
    /** After an extension is installed: create the permission records and grant the super admin. No other role changes. */
    case Extension;
}
