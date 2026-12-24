<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

enum PermissionSyncMode
{
    case Install;
    case Upgrade;
    /** After one extension is installed: create its permission records, grant the super admin, and give the default roles what it declares for them, once. */
    case Extension;
}
