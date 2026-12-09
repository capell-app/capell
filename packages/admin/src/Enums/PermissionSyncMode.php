<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

enum PermissionSyncMode
{
    case Install;
    case Upgrade;
    /** After one extension is installed: create its permission records and grant the super admin only. */
    case Extension;
}
