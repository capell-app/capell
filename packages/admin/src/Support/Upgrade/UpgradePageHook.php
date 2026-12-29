<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Upgrade;

/** Places on the Upgrade page that others fill. Apart from the page, so that naming one does not load the page. */
final class UpgradePageHook
{
    public const string UPDATE_EVERYTHING = 'capell-admin::upgrade.update-everything';
}
